<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Usage;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Days and months in the site time zone, so limits reset at local midnight.
 */
final class SiteClock {

  public function __construct(
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Today as Y-m-d.
   */
  public function today(): string {
    return $this->now()->format('Y-m-d');
  }

  /**
   * The first day of the current month as Y-m-d.
   */
  public function monthStart(): string {
    return $this->now()->format('Y-m-01');
  }

  /**
   * The current request time in the site time zone.
   */
  public function now(): \DateTimeImmutable {
    $timezone = (string) $this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC';
    return (new \DateTimeImmutable('@' . $this->time->getCurrentTime()))
      ->setTimezone(new \DateTimeZone($timezone));
  }

}
