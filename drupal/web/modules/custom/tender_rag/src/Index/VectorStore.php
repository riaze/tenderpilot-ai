<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Index;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\search_api\IndexInterface;

/**
 * Read-only access to the vectors that AI Search stored in MariaDB.
 *
 * The MariaDB VDB provider keeps one row per chunk in the collection table
 * named in the server config. Reading a tender's stored vector lets the
 * similar-tenders block search without calling the embeddings API.
 */
final class VectorStore {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * The Search API index holding the tender vectors.
   */
  public function index(): IndexInterface {
    $id = (string) $this->configFactory->get('tender_rag.settings')->get('index_id');
    $index = $this->entityTypeManager->getStorage('search_api_index')->load($id);
    if (!$index instanceof IndexInterface) {
      throw new \RuntimeException(sprintf('Search API index "%s" does not exist.', $id));
    }
    return $index;
  }

  /**
   * The first stored chunk vector of a node, or NULL when it has none.
   *
   * @return float[]|null
   *   The vector.
   */
  public function vectorForNode(int $nid): ?array {
    $text = $this->fetchField('VEC_ToText(embedding)', "drupal_entity_id LIKE :id ORDER BY id LIMIT 1", [':id' => 'entity:node/' . $nid . ':%']);
    if (!is_string($text)) {
      return NULL;
    }
    $vector = json_decode($text, TRUE);
    return is_array($vector) && $vector !== [] ? array_map('floatval', $vector) : NULL;
  }

  /**
   * Whether a Search API item has at least one stored chunk.
   */
  public function hasVectors(string $itemId): bool {
    return (bool) $this->fetchField('1', 'drupal_entity_id = :id LIMIT 1', [':id' => $itemId]);
  }

  /**
   * Stored chunks of the index.
   */
  public function chunkCount(): int {
    return (int) $this->fetchField('COUNT(*)', '1 = 1');
  }

  /**
   * Selects one value from this index's rows of the collection table.
   *
   * @param string $expression
   *   The selected SQL expression.
   * @param string $where
   *   Extra WHERE SQL, with placeholders.
   * @param array<string, mixed> $args
   *   Placeholder values.
   *
   * @return mixed
   *   The first column of the first row, or FALSE when there is none.
   */
  private function fetchField(string $expression, string $where, array $args = []): mixed {
    $index = $this->index();
    $settings = $index->getServerInstance()?->getBackendConfig()['database_settings'] ?? [];
    $table = $this->database->escapeTable((string) ($settings['collection'] ?? ''));
    if ($table === '') {
      throw new \RuntimeException('The vector server has no collection table.');
    }
    // The provider creates the table without Drupal's prefix, so it is not
    // wrapped in braces.
    $sql = "SELECT $expression FROM `$table` WHERE index_id = :index AND server_id = :server AND $where";
    return $this->database->query($sql, $args + [':index' => $index->id(), ':server' => $index->getServerId()])->fetchField();
  }

}
