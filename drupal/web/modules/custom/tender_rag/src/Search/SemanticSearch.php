<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Search;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\search_api\IndexInterface;
use Drupal\tender_rag\Index\VectorStore;

/**
 * Searches tenders by meaning in the vector index.
 *
 * The query text is embedded once and its vector cached, so a repeated query
 * costs no API call (FR-09). Similar tenders reuse a stored vector and never
 * call the API.
 */
final class SemanticSearch {

  /**
   * Status filter values, shared with the listing's "statut" filter.
   */
  public const STATUS_OPEN = 'open';
  public const STATUS_CLOSED = 'closed';
  public const STATUS_ALL = 'all';

  /**
   * Longest query text embedded, in characters.
   */
  public const MAX_QUERY_LENGTH = 300;

  public function __construct(
    private readonly Embedder $embedder,
    private readonly CacheBackendInterface $cache,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TimeInterface $time,
    private readonly VectorStore $vectors,
  ) {}

  /**
   * Normalises query text: trimmed, single spaces, lower case, capped.
   */
  public static function normalize(string $text): string {
    $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    return mb_substr($text, 0, self::MAX_QUERY_LENGTH);
  }

  /**
   * Whether the vector of $text is cached, so searching costs no API call.
   */
  public function isCached(string $text): bool {
    return $this->cache->get($this->cacheId(self::normalize($text))) !== FALSE;
  }

  /**
   * Finds tenders matching $text by meaning.
   *
   * @param string $text
   *   The visitor's query in French.
   * @param array{status?: string, department?: int|null, notice_type?: int|null} $filters
   *   Optional filters. Status defaults to open tenders.
   * @param int|null $limit
   *   Maximum tenders, default from config.
   *
   * @return \Drupal\tender_rag\Search\SearchHit[]
   *   Hits, best first.
   *
   * @throws \Drupal\tender_rag\Usage\LimitReachedException
   *   When the cost guard refuses the embedding call.
   */
  public function search(string $text, array $filters = [], ?int $limit = NULL): array {
    $text = self::normalize($text);
    if ($text === '') {
      return [];
    }
    return $this->searchByVector($this->queryVector($text), $filters, $limit);
  }

  /**
   * Open tenders closest to a tender, from its stored vector, with no API call.
   *
   * @return \Drupal\tender_rag\Search\SearchHit[]
   *   Hits, best first, without the tender itself.
   */
  public function similar(int $nid, ?int $limit = NULL): array {
    $vector = $this->vectors->vectorForNode($nid);
    if ($vector === NULL) {
      return [];
    }
    $limit ??= (int) $this->settings()->get('similar_count');
    return $this->searchByVector($vector, ['status' => self::STATUS_OPEN, 'exclude' => $nid], $limit);
  }

  /**
   * Runs a vector query with filters and maps results to hits.
   *
   * @param float[] $vector
   *   The query vector.
   * @param array{status?: string, department?: int|null, notice_type?: int|null, exclude?: int} $filters
   *   Filters.
   * @param int|null $limit
   *   Maximum tenders.
   *
   * @return \Drupal\tender_rag\Search\SearchHit[]
   *   Hits, best first.
   */
  public function searchByVector(array $vector, array $filters = [], ?int $limit = NULL): array {
    $limit ??= (int) $this->settings()->get('top_k');
    $query = $this->vectors->index()->query();
    // Only published tenders are indexed and shown; node access is checked
    // when the cards render.
    $query->setOption('search_api_bypass_access', TRUE);
    $query->setOption('vector_input', $vector);
    $query->addCondition('status', 1);

    $now = $this->time->getRequestTime();
    match ($filters['status'] ?? self::STATUS_OPEN) {
      self::STATUS_OPEN => $query->addCondition('deadline', $now, '>='),
      self::STATUS_CLOSED => $query->addCondition('deadline', $now, '<'),
      default => NULL,
    };
    if (!empty($filters['department'])) {
      $query->addCondition('department', (int) $filters['department']);
    }
    if (!empty($filters['notice_type'])) {
      $query->addCondition('notice_type', (int) $filters['notice_type']);
    }
    if (!empty($filters['exclude'])) {
      $query->addCondition('nid', (int) $filters['exclude'], '<>');
    }
    $query->range(0, $limit);

    $hits = [];
    foreach ($query->execute()->getResultItems() as $id => $item) {
      if (!preg_match('#^entity:node/(\d+):#', (string) $id, $match)) {
        continue;
      }
      $nid = (int) $match[1];
      $hits[$nid] ??= new SearchHit($nid, (float) $item->getScore(), Passage::fromChunk((string) $item->getExtraData('content', '')));
    }
    return array_values($hits);
  }

  /**
   * The embedding of normalised query text, from cache or the API.
   *
   * @return float[]
   *   The vector.
   */
  private function queryVector(string $text): array {
    $cid = $this->cacheId($text);
    $cached = $this->cache->get($cid);
    if ($cached !== FALSE && is_array($cached->data)) {
      return $cached->data;
    }
    [$providerId, $modelId] = $this->engine($this->vectors->index());
    $vector = $this->embedder->embed($text, $providerId, $modelId, ['tender_rag', 'tender_rag_query']);
    $this->cache->set($cid, $vector, CacheBackendInterface::CACHE_PERMANENT, ['config:search_api.server.' . $this->vectors->index()->getServerId()]);
    return $vector;
  }

  /**
   * Cache ID of a query vector: model and normalised text.
   */
  private function cacheId(string $normalized): string {
    [, $modelId] = $this->engine($this->vectors->index());
    return 'tender_rag:query_vector:' . hash('sha256', $modelId . "\n" . $normalized);
  }

  /**
   * The embeddings provider and model of the index's server.
   *
   * @return array{0: string, 1: string}
   *   Provider ID and model ID.
   */
  private function engine(IndexInterface $index): array {
    $engine = (string) ($index->getServerInstance()?->getBackendConfig()['embeddings_engine'] ?? '');
    $parts = explode('__', $engine, 2);
    if (count($parts) !== 2) {
      throw new \RuntimeException('The vector server has no embeddings engine.');
    }
    return [$parts[0], $parts[1]];
  }

  /**
   * The module settings.
   */
  private function settings(): ImmutableConfig {
    return $this->configFactory->get('tender_rag.settings');
  }

}
