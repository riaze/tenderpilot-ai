<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Search;

/**
 * One tender found by meaning: its node ID, score and best passage.
 */
final class SearchHit {

  public function __construct(
    public readonly int $nid,
    public readonly float $score,
    public readonly string $passage,
  ) {}

}
