<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Eval;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\tender_core\TenderFields;

/**
 * The keyword search a visitor gets today, as the evaluation baseline.
 *
 * It mirrors the listing's "mots" filter: every word must appear in the
 * title, results sorted by deadline then publication date.
 */
final class KeywordBaseline {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Notice IDs of the first $limit tenders matching all words of $text.
   *
   * @return list<string>
   *   Notice IDs, in listing order.
   */
  public function search(string $text, int $limit): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', TenderFields::BUNDLE)
      ->condition('status', 1)
      ->sort(TenderFields::DEADLINE, 'ASC')
      ->sort(TenderFields::PUBLICATION_DATE, 'DESC')
      ->range(0, $limit);
    foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
      if ($word !== '') {
        $query->condition('title', $word, 'CONTAINS');
      }
    }
    $ids = [];
    foreach ($storage->loadMultiple($query->execute()) as $node) {
      $ids[] = (string) $node->get(TenderFields::NOTICE_ID)->value;
    }
    return $ids;
  }

}
