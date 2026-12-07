<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Search;

/**
 * Turns a stored chunk into a short passage to show under a result.
 *
 * AI Search stores each chunk as the description text, a blank block, then
 * the contextual lines ("Acheteur: ...", "Titre: ..."). The card already
 * shows that context, so only the description part is kept.
 */
final class Passage {

  /**
   * The description part of $chunk, cut to about $length characters.
   */
  public static function fromChunk(string $chunk, int $length = 280): string {
    $chunk = str_replace(["\r\n", '\n'], "\n", $chunk);
    $parts = preg_split('/\n{3,}/', trim($chunk), 2) ?: [''];
    $text = trim($parts[0]);
    // A chunk without description starts directly with a context line.
    if (preg_match('/^[\p{L} \'’]{2,30}: /u', $text) && count($parts) === 1) {
      return '';
    }
    $text = (string) preg_replace('/\s+/u', ' ', $text);
    if (mb_strlen($text) <= $length) {
      return $text;
    }
    $cut = mb_substr($text, 0, $length);
    $space = mb_strrpos($cut, ' ');
    return rtrim(mb_substr($cut, 0, $space ?: $length), ' ,;:.') . '…';
  }

}
