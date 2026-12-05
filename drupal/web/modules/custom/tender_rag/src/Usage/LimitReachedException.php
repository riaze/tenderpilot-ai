<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Usage;

/**
 * Thrown before an AI call when a call limit is reached or AI is disabled.
 */
final class LimitReachedException extends \RuntimeException {}
