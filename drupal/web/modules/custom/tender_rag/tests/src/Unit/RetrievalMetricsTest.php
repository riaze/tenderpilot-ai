<?php

declare(strict_types=1);

namespace Drupal\Tests\tender_rag\Unit;

use Drupal\tender_rag\Eval\RetrievalMetrics;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Retrieval metrics on hand-computed cases.
 */
#[CoversClass(RetrievalMetrics::class)]
#[Group('tender_rag')]
final class RetrievalMetricsTest extends TestCase {

  /**
   * Hit@k, recall@k and reciprocal rank.
   */
  public function testMetrics(): void {
    $ranked = ['a', 'b', 'c', 'd', 'e', 'f'];

    $this->assertSame(1.0, RetrievalMetrics::hitAtK($ranked, ['e'], 5));
    $this->assertSame(0.0, RetrievalMetrics::hitAtK($ranked, ['f'], 5), 'Rank 6 is outside the top 5.');
    $this->assertSame(0.0, RetrievalMetrics::hitAtK([], ['a'], 5));

    $this->assertSame(0.5, RetrievalMetrics::recallAtK($ranked, ['b', 'z'], 10));
    $this->assertSame(1.0, RetrievalMetrics::recallAtK($ranked, ['a', 'a', 'c'], 3), 'Duplicates in the judgements count once.');
    $this->assertSame(0.0, RetrievalMetrics::recallAtK($ranked, [], 10));

    $this->assertSame(1 / 3, RetrievalMetrics::reciprocalRank($ranked, ['c', 'e']));
    $this->assertSame(0.0, RetrievalMetrics::reciprocalRank($ranked, ['z']));

    $this->assertSame(0.5, RetrievalMetrics::mean([1.0, 0.0]));
    $this->assertSame(0.0, RetrievalMetrics::mean([]));
  }

}
