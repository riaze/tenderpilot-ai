<?php

declare(strict_types=1);

namespace Drupal\Tests\tender_rag\Unit;

use Drupal\tender_rag\Search\Passage;
use Drupal\tender_rag\Search\SemanticSearch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Passages shown under results, and query normalisation.
 */
#[CoversClass(Passage::class)]
#[CoversClass(SemanticSearch::class)]
#[Group('tender_rag')]
final class PassageTest extends TestCase {

  /**
   * The description part of a chunk is kept, the context lines are not.
   */
  public function testDescriptionIsKept(): void {
    $chunk = "Refonte du site internet de la ville sous Drupal 11.\n\n\n\nAcheteur: Ville de Lyon\n\nTitre: Refonte du site\n\n";
    $this->assertSame('Refonte du site internet de la ville sous Drupal 11.', Passage::fromChunk($chunk));
  }

  /**
   * A chunk made only of context lines (no description) gives no passage.
   */
  public function testContextOnlyChunk(): void {
    $chunk = "\n\n\n\nAcheteur: CANSSM\n\nCPV: 72267100\n\nTitre: Logiciel pour ophtalmologistes\n\n";
    $this->assertSame('', Passage::fromChunk($chunk));
  }

  /**
   * Long text is cut at a word boundary with an ellipsis.
   */
  public function testLongTextIsCut(): void {
    $passage = Passage::fromChunk(str_repeat('maintenance applicative ', 40), 50);
    $this->assertLessThanOrEqual(51, mb_strlen($passage));
    $this->assertStringEndsWith('…', $passage);
    $this->assertStringNotContainsString('  ', $passage);
  }

  /**
   * Queries are trimmed, lower-cased, single-spaced and capped.
   */
  public function testNormalize(): void {
    $this->assertSame('refonte site drupal', SemanticSearch::normalize("  Refonte   SITE\tDrupal "));
    $this->assertSame(SemanticSearch::MAX_QUERY_LENGTH, mb_strlen(SemanticSearch::normalize(str_repeat('é', 500))));
  }

}
