<?php

declare(strict_types=1);

namespace Drupal\Tests\tender_rag\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\tender_rag\Usage\LimitReachedException;
use Drupal\tender_rag\Usage\UsageGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * FR-10: the cost guard counts AI calls and refuses them past the limits.
 */
#[CoversClass(UsageGuard::class)]
#[Group('tender_rag')]
#[RunTestsInSeparateProcesses]
final class UsageGuardTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'key', 'ai', 'ai_test', 'search_api', 'ai_search', 'tender_core', 'tender_rag',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('tender_rag', ['tender_rag_usage']);
    $this->installConfig(['tender_rag']);
  }

  /**
   * Calls are counted, then refused once the daily limit is reached.
   */
  public function testDailyLimit(): void {
    $this->config('tender_rag.settings')->set('limits.embeddings.daily', 2)->save();
    $this->embed('un');
    $this->embed('deux');
    $this->assertSame(0, $this->guard()->remaining('embeddings'));

    try {
      $this->embed('trois');
      $this->fail('The third call must be refused.');
    }
    catch (LimitReachedException $e) {
      $this->assertStringContainsString('daily limit of 2', $e->getMessage());
    }
    $totals = $this->container->get('tender_rag.usage')->totals('embeddings');
    $this->assertSame(['calls' => 2, 'input_chars' => 6], $totals, 'Refused calls are not counted; only lengths are stored.');
  }

  /**
   * The monthly limit includes earlier days of the month.
   */
  public function testMonthlyLimit(): void {
    $clock = $this->container->get('tender_rag.clock');
    $this->config('tender_rag.settings')->set('limits.embeddings.monthly', 5)->save();
    if ($clock->monthStart() === $clock->today()) {
      $this->markTestSkipped('Needs an earlier day in the current month.');
    }
    $this->container->get('tender_rag.usage')->record($clock->monthStart(), 'embeddings', 10);
    $this->container->get('database')->update('tender_rag_usage')->fields(['calls' => 5])->execute();
    $this->expectException(LimitReachedException::class);
    $this->expectExceptionMessage('monthly limit of 5');
    $this->embed('texte');
  }

  /**
   * The kill switch refuses every limited call.
   */
  public function testKillSwitch(): void {
    $this->config('tender_rag.settings')->set('enabled', FALSE)->save();
    $this->assertTrue($this->guard()->isExhausted('embeddings'));
    $this->expectException(LimitReachedException::class);
    $this->embed('texte');
  }

  /**
   * Operation types without limits in config pass through uncounted.
   */
  public function testUnlimitedOperationIsIgnored(): void {
    $this->config('tender_rag.settings')->set('enabled', FALSE)->save();
    $this->container->get('ai.provider')->createInstance('echoai')->__call('chat', ['Bonjour', 'gpt-test']);
    $this->assertSame(0, $this->container->get('tender_rag.usage')->totals('chat')['calls']);
  }

  /**
   * Embeds $text with the echo test provider.
   */
  private function embed(string $text): void {
    $this->container->get('tender_rag.embedder')->embed($text, 'echoai', 'test');
  }

  /**
   * The guard service.
   */
  private function guard(): UsageGuard {
    return $this->container->get('tender_rag.guard');
  }

}
