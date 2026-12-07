<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Usage;

use Drupal\Core\Database\Connection;

/**
 * Counts AI calls per day and operation type (table tender_rag_usage).
 *
 * Only counts and sizes are stored, never the text sent (LEG-02).
 */
final class UsageRepository {

  public const TABLE = 'tender_rag_usage';

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Adds one call of $characters input characters to $day.
   */
  public function record(string $day, string $operation, int $characters): void {
    $this->database->merge(self::TABLE)
      ->keys(['day' => $day, 'operation' => $operation])
      ->fields(['calls' => 1, 'input_chars' => $characters])
      ->expression('calls', '[calls] + 1')
      ->expression('input_chars', '[input_chars] + :chars', [':chars' => $characters])
      ->execute();
  }

  /**
   * Calls of $operation from $fromDay (inclusive) to today.
   */
  public function callsSince(string $operation, string $fromDay): int {
    return $this->totals($operation, $fromDay)['calls'];
  }

  /**
   * Totals of $operation from $fromDay, or of all time when NULL.
   *
   * @return array{calls: int, input_chars: int}
   *   Calls and input characters.
   */
  public function totals(string $operation, ?string $fromDay = NULL): array {
    $query = $this->database->select(self::TABLE, 'u')
      ->condition('operation', $operation);
    if ($fromDay !== NULL) {
      $query->condition('day', $fromDay, '>=');
    }
    $query->addExpression('COALESCE(SUM([calls]), 0)', 'calls');
    $query->addExpression('COALESCE(SUM([input_chars]), 0)', 'input_chars');
    $row = $query->execute()->fetchAssoc() ?: [];
    return ['calls' => (int) ($row['calls'] ?? 0), 'input_chars' => (int) ($row['input_chars'] ?? 0)];
  }

}
