<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Eval;

/**
 * Standard retrieval metrics over ranked IDs and judged relevant IDs (FR-21).
 */
final class RetrievalMetrics {

  /**
   * Returns 1.0 when a relevant ID is in the top $k, else 0.0.
   *
   * @param list<string|int> $ranked
   *   Ranked IDs, best first.
   * @param list<string|int> $relevant
   *   IDs judged relevant.
   * @param int $k
   *   Ranks considered.
   */
  public static function hitAtK(array $ranked, array $relevant, int $k): float {
    return array_intersect(array_slice($ranked, 0, $k), $relevant) === [] ? 0.0 : 1.0;
  }

  /**
   * Share of the relevant IDs found in the top $k.
   *
   * @param list<string|int> $ranked
   *   Ranked IDs, best first.
   * @param list<string|int> $relevant
   *   IDs judged relevant.
   * @param int $k
   *   Ranks considered.
   */
  public static function recallAtK(array $ranked, array $relevant, int $k): float {
    $relevant = array_unique($relevant);
    if ($relevant === []) {
      return 0.0;
    }
    return count(array_intersect(array_unique(array_slice($ranked, 0, $k)), $relevant)) / count($relevant);
  }

  /**
   * Returns 1 / rank of the first relevant ID, or 0.0 when none is ranked.
   *
   * @param list<string|int> $ranked
   *   Ranked IDs, best first.
   * @param list<string|int> $relevant
   *   IDs judged relevant.
   */
  public static function reciprocalRank(array $ranked, array $relevant): float {
    foreach (array_values($ranked) as $position => $id) {
      if (in_array($id, $relevant, FALSE)) {
        return 1 / ($position + 1);
      }
    }
    return 0.0;
  }

  /**
   * Mean of a list of scores, 0.0 when empty.
   *
   * @param list<float> $scores
   *   The scores.
   */
  public static function mean(array $scores): float {
    return $scores === [] ? 0.0 : array_sum($scores) / count($scores);
  }

}
