<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Drush\Commands;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\tender_core\TenderFields;
use Drupal\tender_rag\Eval\KeywordBaseline;
use Drupal\tender_rag\Eval\RetrievalMetrics;
use Drupal\tender_rag\Index\IndexRunner;
use Drupal\tender_rag\Index\VectorStore;
use Drupal\tender_rag\Search\SemanticSearch;
use Drupal\tender_rag\Usage\SiteClock;
use Drupal\tender_rag\Usage\UsageGuard;
use Drupal\tender_rag\Usage\UsageRepository;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Drush commands for the vector index, its usage and its evaluation.
 */
final class TenderRagCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Ranks compared by the evaluation.
   */
  private const EVAL_DEPTH = 10;

  public function __construct(
    #[Autowire(service: 'tender_rag.index_runner')]
    private readonly IndexRunner $runner,
    #[Autowire(service: 'tender_rag.vector_store')]
    private readonly VectorStore $vectors,
    #[Autowire(service: 'tender_rag.usage')]
    private readonly UsageRepository $usage,
    #[Autowire(service: 'tender_rag.guard')]
    private readonly UsageGuard $guard,
    #[Autowire(service: 'tender_rag.clock')]
    private readonly SiteClock $clock,
    #[Autowire(service: 'tender_rag.semantic_search')]
    private readonly SemanticSearch $search,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
  ) {
    parent::__construct();
  }

  /**
   * Embeds queued tenders into the vector index, under the cost guard.
   *
   * @param array{limit: int|string|null} $options
   *   Command options.
   */
  #[CLI\Command(name: 'tender:rag-index', aliases: ['trag'])]
  #[CLI\Option(name: 'limit', description: 'Maximum tenders to index (default: all queued).')]
  #[CLI\Usage(name: 'drush tender:rag-index --limit=50', description: 'Index 50 queued tenders.')]
  public function index(array $options = ['limit' => NULL]): int {
    $limit = $options['limit'] === NULL ? NULL : (int) $options['limit'];
    $report = $this->runner->run($limit);
    $this->io()->definitionList(
      ['Indexed' => $report['indexed']],
      ['Failed (queued again)' => $report['failed']],
      ['Still queued' => $report['remaining']],
      ['Chunks stored' => $this->vectors->chunkCount()],
      ['Embedding calls left today' => $this->guard->remaining('embeddings')],
    );
    return match ($report['stopped']) {
      'limit' => $this->warn('Stopped by the cost guard: the limit is reached. The rest waits for the next period.'),
      'errors' => $this->fail('Stopped after repeated failures; see "drush watchdog:show --type=ai_search".'),
      default => self::EXIT_SUCCESS,
    };
  }

  /**
   * Shows AI calls, estimated tokens and estimated cost.
   */
  #[CLI\Command(name: 'tender:rag-usage')]
  public function usage(): int {
    $rows = [];
    foreach (array_keys((array) $this->configFactory->get('tender_rag.settings')->get('limits')) as $operation) {
      foreach (['Today' => $this->clock->today(), 'This month' => $this->clock->monthStart(), 'Total' => NULL] as $label => $from) {
        $totals = $this->usage->totals($operation, $from);
        // About four characters per token for French text.
        $tokens = (int) ceil($totals['input_chars'] / 4);
        $price = (float) $this->configFactory->get('tender_rag.settings')->get('price_per_million_tokens.' . $operation);
        $rows[] = [$operation, $label, $totals['calls'], $tokens, sprintf('$%.4f', $tokens / 1_000_000 * $price)];
      }
    }
    $this->io()->table(['Operation', 'Period', 'Calls', 'Tokens (est.)', 'Cost (est.)'], $rows);
    $this->io()->text(sprintf('Embedding calls left today: %d', $this->guard->remaining('embeddings')));
    return self::EXIT_SUCCESS;
  }

  /**
   * Evaluates retrieval on the judged French queries, against keywords.
   *
   * @param array{markdown: bool} $options
   *   Command options.
   */
  #[CLI\Command(name: 'tender:rag-eval')]
  #[CLI\Option(name: 'markdown', description: 'Print the full Markdown report instead of the summary table.')]
  #[CLI\Usage(name: 'ddev drush tender:rag-eval --markdown > ../docs/phases/phase-3-eval.md', description: 'Write the report from the repository\'s drupal/ directory.')]
  public function evaluate(array $options = ['markdown' => FALSE]): int {
    $set = Yaml::decode((string) file_get_contents(dirname(__DIR__, 3) . '/eval/retrieval.yml'));
    $baseline = new KeywordBaseline($this->entityTypeManager);
    $scores = ['semantic' => [], 'keyword' => []];
    $lines = [];

    foreach ($set['queries'] as $case) {
      $relevant = array_map('strval', $case['relevant']);
      $semantic = $this->noticeIds($this->search->search($case['query'], ['status' => SemanticSearch::STATUS_ALL], self::EVAL_DEPTH));
      $keyword = $baseline->search($case['query'], self::EVAL_DEPTH);
      foreach (['semantic' => $semantic, 'keyword' => $keyword] as $system => $ranked) {
        $scores[$system]['hit5'][] = RetrievalMetrics::hitAtK($ranked, $relevant, 5);
        $scores[$system]['recall10'][] = RetrievalMetrics::recallAtK($ranked, $relevant, 10);
        $scores[$system]['rr'][] = RetrievalMetrics::reciprocalRank($ranked, $relevant);
      }
      $lines[] = sprintf('| %s | %d | %s | %s |', $case['query'], count($relevant),
        RetrievalMetrics::hitAtK($semantic, $relevant, 5) ? 'yes' : 'no',
        RetrievalMetrics::hitAtK($keyword, $relevant, 5) ? 'yes' : 'no');
    }

    $summary = [];
    foreach ($scores as $system => $metric) {
      $summary[] = [
        $system,
        sprintf('%.0f%%', 100 * RetrievalMetrics::mean($metric['hit5'])),
        sprintf('%.0f%%', 100 * RetrievalMetrics::mean($metric['recall10'])),
        sprintf('%.2f', RetrievalMetrics::mean($metric['rr'])),
      ];
    }
    if ($options['markdown']) {
      $this->output()->write($this->report($set, $summary, $lines));
    }
    else {
      $this->io()->table(['System', 'hit@5', 'recall@10', 'MRR'], $summary);
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Notice IDs of hits, in rank order.
   *
   * @param \Drupal\tender_rag\Search\SearchHit[] $hits
   *   The hits.
   *
   * @return list<string>
   *   Notice IDs.
   */
  private function noticeIds(array $hits): array {
    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple(array_map(static fn ($hit) => $hit->nid, $hits));
    $ids = [];
    foreach ($hits as $hit) {
      if (isset($nodes[$hit->nid])) {
        $ids[] = (string) $nodes[$hit->nid]->get(TenderFields::NOTICE_ID)->value;
      }
    }
    return $ids;
  }

  /**
   * Builds the Markdown evaluation report.
   *
   * @param array<string, mixed> $set
   *   The evaluation set.
   * @param list<list<string>> $summary
   *   Summary rows.
   * @param list<string> $lines
   *   Per-query table rows.
   */
  private function report(array $set, array $summary, array $lines): string {
    $server = $this->vectors->index()->getServerInstance()?->getBackendConfig() ?? [];
    $strategy = $server['embedding_strategy_configuration'] ?? [];
    $out = [
      '# Phase 3 retrieval evaluation',
      '',
      sprintf('Generated by `drush tender:rag-eval --markdown` on %s. Set version %s, %d queries, judged by %s.', $this->clock->now()->format('Y-m-d H:i T'), $set['version'], count($set['queries']), $set['judged_by']),
      '',
      sprintf('- Embeddings: `%s`, %d dimensions, cosine similarity, MariaDB native vectors', $server['embeddings_engine'] ?? '?', $server['embeddings_engine_configuration']['dimensions'] ?? 0),
      sprintf('- Chunking: `%s`, %s tokens, %s overlap, contextual fields on every chunk', $server['embedding_strategy'] ?? '?', $strategy['chunk_size'] ?? '?', $strategy['chunk_min_overlap'] ?? '?'),
      sprintf('- Indexed chunks: %d. Both systems search all tenders (open and closed).', $this->vectors->chunkCount()),
      '- Keyword baseline: the listing\'s "mots" filter (all words in the title, sorted by deadline).',
      '',
      'Caveats: the judgements come from a pool that includes the semantic results (see eval/retrieval.yml), which favours semantic search. The keyword baseline scores low mostly because a sentence rarely appears word for word in a title. recall@10 cannot reach 100% for queries with more than 10 relevant tenders.',
      '',
      '| System | hit@5 | recall@10 | MRR |',
      '| --- | --- | --- | --- |',
    ];
    foreach ($summary as $row) {
      $out[] = '| ' . implode(' | ', $row) . ' |';
    }
    $out = array_merge($out, ['', '| Query | Relevant | Semantic hit@5 | Keyword hit@5 |', '| --- | --- | --- | --- |'], $lines, ['']);
    return implode("\n", $out);
  }

  /**
   * Prints a warning and returns a failure exit code.
   */
  private function warn(string $message): int {
    $this->io()->warning($message);
    return self::EXIT_FAILURE;
  }

  /**
   * Prints an error and returns a failure exit code.
   */
  private function fail(string $message): int {
    $this->io()->error($message);
    return self::EXIT_FAILURE;
  }

}
