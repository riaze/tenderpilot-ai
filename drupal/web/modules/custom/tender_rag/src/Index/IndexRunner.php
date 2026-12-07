<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Index;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\tender_rag\Usage\UsageGuard;
use Psr\Log\LoggerInterface;

/**
 * Indexes tenders into the vector index one at a time, under the cost guard.
 *
 * AI Search logs and skips a chunk whose embedding call fails, then marks
 * the item indexed anyway. This runner checks that every indexed item has
 * vectors, puts it back in the queue when it has none, and stops when the
 * guard refuses calls, so a reached limit never leaves tenders unsearchable.
 * Unchanged tenders are never re-embedded: Search API only re-queues an item
 * when its node is saved, and the importer saves a node only when its
 * content hash changes (FR-09).
 */
final class IndexRunner {

  /**
   * Consecutive failed items after which a run stops.
   */
  private const MAX_CONSECUTIVE_FAILURES = 3;

  /**
   * Times of the embedding calls made by this run, for rate pacing.
   *
   * @var list<float>
   */
  private array $callTimes = [];

  /**
   * Waits for $seconds; replaced in tests.
   *
   * @var \Closure(float): void
   */
  private \Closure $sleep;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly VectorStore $vectors,
    private readonly UsageGuard $guard,
    private readonly LoggerInterface $logger,
  ) {
    $this->sleep = static function (float $seconds): void {
      usleep((int) ($seconds * 1_000_000));
    };
  }

  /**
   * Replaces the wait function, so tests do not sleep.
   *
   * @param \Closure(float): void $sleep
   *   Receives the seconds to wait.
   */
  public function setSleep(\Closure $sleep): void {
    $this->sleep = $sleep;
  }

  /**
   * Indexes up to $limit queued tenders.
   *
   * @return array{indexed: int, failed: int, remaining: int, stopped: string|null}
   *   What happened. "stopped" is NULL when the queue or the limit ran out,
   *   "limit" when the guard refused calls, "errors" after repeated failures.
   */
  public function run(?int $limit = NULL): array {
    $index = $this->vectors->index();
    $tracker = $index->getTrackerInstance();
    $report = ['indexed' => 0, 'failed' => 0, 'remaining' => 0, 'stopped' => NULL];
    $failures = 0;

    while ($limit === NULL || $report['indexed'] + $report['failed'] < $limit) {
      if ($this->guard->isExhausted('embeddings')) {
        $report['stopped'] = 'limit';
        break;
      }
      $ids = $tracker->getRemainingItems(1);
      if ($ids === []) {
        break;
      }
      $itemId = reset($ids);
      $items = $index->loadItemsMultiple([$itemId]);
      if ($items === []) {
        // The node is gone; Search API drops it from the tracker.
        $tracker->trackItemsDeleted([$itemId]);
        continue;
      }
      $this->pace();
      $before = $this->guard->countedInProcess('embeddings');
      $index->indexSpecificItems($items);
      $now = microtime(TRUE);
      for ($i = $this->guard->countedInProcess('embeddings') - $before; $i > 0; $i--) {
        $this->callTimes[] = $now;
      }

      if ($this->vectors->hasVectors($itemId)) {
        $report['indexed']++;
        $failures = 0;
        continue;
      }
      // No vector was stored: queue the item again for the next run.
      [$datasourceId, $rawId] = explode('/', $itemId, 2);
      $index->trackItemsUpdated($datasourceId, [$rawId]);
      if ($this->guard->isExhausted('embeddings')) {
        $report['stopped'] = 'limit';
        break;
      }
      $report['failed']++;
      if (++$failures >= self::MAX_CONSECUTIVE_FAILURES) {
        $report['stopped'] = 'errors';
        $this->logger->error('Vector indexing stopped after @count consecutive failures; see the ai_search log.', ['@count' => $failures]);
        break;
      }
    }

    $report['remaining'] = $tracker->getRemainingItemsCount();
    if ($report['stopped'] === 'limit') {
      $this->logger->warning('Vector indexing paused by the cost guard; @count tenders wait for the next period.', ['@count' => $report['remaining']]);
    }
    return $report;
  }

  /**
   * Waits until one more item fits in the provider's per-minute rate.
   *
   * Free tiers cap requests per minute (Gemini: 100 embeddings). An item may
   * need several calls (one per chunk), so a margin of 5 calls is kept.
   */
  private function pace(): void {
    $perMinute = (int) $this->configFactory->get('tender_rag.settings')->get('rate_per_minute.embeddings');
    if ($perMinute <= 0) {
      return;
    }
    $now = microtime(TRUE);
    $this->callTimes = array_values(array_filter($this->callTimes, static fn (float $time): bool => $time > $now - 60));
    $allowed = max(1, $perMinute - 5);
    if (count($this->callTimes) >= $allowed) {
      ($this->sleep)($this->callTimes[count($this->callTimes) - $allowed] + 60 - $now);
    }
  }

  /**
   * Tenders indexed per cron run.
   */
  public function cronBatch(): int {
    return max(0, (int) $this->configFactory->get('tender_rag.settings')->get('cron_batch'));
  }

}
