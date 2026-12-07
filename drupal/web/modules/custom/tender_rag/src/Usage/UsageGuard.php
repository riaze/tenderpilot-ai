<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Usage;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\Core\Config\ConfigFactoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Cost guard for every AI call made through the AI module (FR-10).
 *
 * It listens to the AI module's pre-generate event, so it also covers calls
 * made by contrib code such as AI Search indexing. A call of a limited
 * operation type is refused when the kill switch is off or the daily or
 * monthly limit is reached; otherwise it is counted before it is sent.
 * Counting attempts, not successes, errs on the side of spending less.
 */
final class UsageGuard implements EventSubscriberInterface {

  /**
   * Operation types whose limit was hit during this request.
   *
   * @var array<string, true>
   */
  private array $exhausted = [];

  /**
   * Calls counted in this process, per operation type.
   *
   * @var array<string, int>
   */
  private array $counted = [];

  public function __construct(
    private readonly UsageRepository $usage,
    private readonly SiteClock $clock,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Runs before other subscribers, so a refused call is never answered
    // from elsewhere and never counted.
    return [PreGenerateResponseEvent::EVENT_NAME => ['onPreGenerate', 1000]];
  }

  /**
   * Refuses or counts one AI call.
   *
   * @throws \Drupal\tender_rag\Usage\LimitReachedException
   */
  public function onPreGenerate(PreGenerateResponseEvent $event): void {
    $operation = $event->getOperationType();
    if (!$this->isLimited($operation)) {
      return;
    }
    $reason = $this->refusalReason($operation);
    if ($reason !== NULL) {
      if (!isset($this->exhausted[$operation])) {
        $this->logger->warning('AI call refused (@operation): @reason', [
          '@operation' => $operation,
          '@reason' => $reason,
        ]);
      }
      $this->exhausted[$operation] = TRUE;
      throw new LimitReachedException($reason);
    }
    $this->usage->record($this->clock->today(), $operation, self::inputLength($event->getInput()));
    $this->counted[$operation] = ($this->counted[$operation] ?? 0) + 1;
  }

  /**
   * Calls of $operation counted in this process, for rate pacing.
   */
  public function countedInProcess(string $operation): int {
    return $this->counted[$operation] ?? 0;
  }

  /**
   * Whether a call of $operation would be refused now.
   */
  public function isExhausted(string $operation): bool {
    return isset($this->exhausted[$operation]) || $this->refusalReason($operation) !== NULL;
  }

  /**
   * Calls of $operation still allowed today, within the monthly limit too.
   */
  public function remaining(string $operation): int {
    $limits = $this->limits($operation);
    if ($limits === NULL) {
      return PHP_INT_MAX;
    }
    if (!$this->enabled()) {
      return 0;
    }
    $today = $limits['daily'] - $this->usage->callsSince($operation, $this->clock->today());
    $month = $limits['monthly'] - $this->usage->callsSince($operation, $this->clock->monthStart());
    return max(0, min($today, $month));
  }

  /**
   * Why a call of $operation is refused now, or NULL when it is allowed.
   */
  private function refusalReason(string $operation): ?string {
    $limits = $this->limits($operation);
    if ($limits === NULL) {
      return NULL;
    }
    if (!$this->enabled()) {
      return 'AI calls are disabled (tender_rag.settings:enabled).';
    }
    if ($this->usage->callsSince($operation, $this->clock->today()) >= $limits['daily']) {
      return sprintf('daily limit of %d calls reached.', $limits['daily']);
    }
    if ($this->usage->callsSince($operation, $this->clock->monthStart()) >= $limits['monthly']) {
      return sprintf('monthly limit of %d calls reached.', $limits['monthly']);
    }
    return NULL;
  }

  /**
   * Whether $operation has limits in config.
   */
  private function isLimited(string $operation): bool {
    return $this->limits($operation) !== NULL;
  }

  /**
   * The daily and monthly limits of $operation, or NULL when it has none.
   *
   * @return array{daily: int, monthly: int}|null
   *   The limits.
   */
  private function limits(string $operation): ?array {
    $limits = $this->configFactory->get('tender_rag.settings')->get('limits.' . $operation);
    if (!is_array($limits)) {
      return NULL;
    }
    return ['daily' => (int) ($limits['daily'] ?? 0), 'monthly' => (int) ($limits['monthly'] ?? 0)];
  }

  /**
   * The kill switch.
   */
  private function enabled(): bool {
    return (bool) $this->configFactory->get('tender_rag.settings')->get('enabled');
  }

  /**
   * Characters of an AI input, for the token estimate.
   */
  private static function inputLength(mixed $input): int {
    if (is_string($input)) {
      return mb_strlen($input);
    }
    if (is_object($input) && method_exists($input, 'toString')) {
      return mb_strlen((string) $input->toString());
    }
    return 0;
  }

}
