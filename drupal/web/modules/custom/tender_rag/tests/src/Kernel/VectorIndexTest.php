<?php

declare(strict_types=1);

namespace Drupal\Tests\tender_rag\Kernel;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\OperationType\Embeddings\EmbeddingsOutput;
use Drupal\Core\Config\FileStorage;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\tender_core\TenderFields;
use Drupal\tender_rag\Index\IndexRunner;
use Drupal\tender_rag\Search\SemanticSearch;
use Drupal\Tests\tender_core\Kernel\TenderKernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Indexing, search and similar tenders on real MariaDB vectors.
 *
 * Uses the exported index config with a 3-dimension test server. Embeddings
 * are forced by an event listener: "drupal" texts point one way, "java"
 * texts another, so rankings are predictable. Skipped on SQLite.
 */
#[CoversClass(IndexRunner::class)]
#[CoversClass(SemanticSearch::class)]
#[Group('tender_rag')]
#[RunTestsInSeparateProcesses]
final class VectorIndexTest extends TenderKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'key', 'ai', 'ai_test', 'search_api', 'ai_search', 'ai_vdb_provider_mariadb', 'tender_rag',
  ];

  /**
   * The random collection table of this test.
   */
  private string $table;

  /**
   * Texts sent to the embeddings provider.
   *
   * @var list<string>
   */
  private array $embedded = [];

  /**
   * Department term IDs by name.
   *
   * @var array<string, int>
   */
  private array $departments = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if ($this->container->get('database')->driver() !== 'mysql') {
      $this->markTestSkipped('Needs MariaDB 11.7+ vectors: run with SIMPLETEST_DB on MariaDB (make test).');
    }
    $this->installEntitySchema('search_api_task');
    $this->installSchema('search_api', ['search_api_item']);
    // AI Search adds its chunk-tracking columns to search_api_item on install.
    $this->container->get('module_handler')->loadInclude('ai_search', 'install');
    ai_search_install();
    $this->installSchema('tender_rag', ['tender_rag_usage']);
    $this->installConfig(['search_api', 'tender_rag']);
    $this->config('tender_rag.settings')->set('rate_per_minute.embeddings', 0)->save();

    // The real server, index and AI Search options from config/sync, with a
    // 3-dimension test engine and a random table. Records are created the way
    // a config import does, not through Server::create().
    $this->table = 'test_tender_vectors_' . bin2hex(random_bytes(6));
    $sync = new FileStorage(DRUPAL_ROOT . '/../config/sync');
    $server = $sync->read('search_api.server.tender_vectors');
    $server['backend_config']['database_settings']['collection'] = $this->table;
    $server['backend_config']['embeddings_engine'] = 'echoai__test';
    $server['backend_config']['embeddings_engine_configuration'] = ['set_dimensions' => TRUE, 'dimensions' => 3];
    $entity_type_manager = $this->container->get('entity_type.manager');
    $entity_type_manager->getStorage('search_api_server')->createFromStorageRecord($server)->save();

    $this->config('ai_search.index.tenders_semantic')->setData($sync->read('ai_search.index.tenders_semantic'))->save();
    $record = $sync->read('search_api.index.tenders_semantic');
    $entity_type_manager->getStorage('search_api_index')->createFromStorageRecord($record)->save();

    $this->container->get('event_dispatcher')->addListener(PreGenerateResponseEvent::EVENT_NAME, function (PreGenerateResponseEvent $event): void {
      $input = $event->getInput();
      $text = mb_strtolower(is_string($input) ? $input : (string) $input->toString());
      $this->embedded[] = $text;
      $vector = match (TRUE) {
        str_contains($text, 'drupal') => [1.0, 0.1, 0.0],
        str_contains($text, 'java') => [0.0, 1.0, 0.1],
        default => [0.1, 0.0, 1.0],
      };
      $event->setForcedOutputObject(new EmbeddingsOutput($vector, NULL, []));
    });

    foreach (['Rhône (69)', 'Paris (75)'] as $name) {
      $term = Term::create(['vid' => TenderFields::VOCABULARY_DEPARTMENT, 'name' => $name]);
      $term->save();
      $this->departments[$name] = (int) $term->id();
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->table)) {
      // The relation table references the collection table: drop it first.
      $this->container->get('database')->query("DROP TABLE IF EXISTS `{$this->table}__department`");
      $this->container->get('database')->query("DROP TABLE IF EXISTS `{$this->table}`");
    }
    parent::tearDown();
  }

  /**
   * Chunks hold whitelisted text only; unchanged tenders are not re-embedded.
   */
  public function testIndexingEmbedsWhitelistedTextOnce(): void {
    $tender = $this->tender('26-100001', 'Refonte du portail Drupal', 'Migration vers Drupal 11 et accessibilité.', 'Rhône (69)', '+10 days');
    $this->assertSame(['indexed' => 1, 'failed' => 0, 'remaining' => 0, 'stopped' => NULL], $this->runner()->run());

    $chunk = (string) $this->container->get('database')->query("SELECT content FROM `{$this->table}`")->fetchField();
    $this->assertStringContainsString('Migration vers Drupal 11', $chunk);
    $this->assertStringContainsString('Ville de Test', $chunk, 'The buyer is context on every chunk.');
    foreach (['26-100001', 'boamp.fr', '987654'] as $never) {
      $this->assertStringNotContainsString($never, implode("\n", $this->embedded), "$never is not whitelisted and never sent.");
    }

    $calls = count($this->embedded);
    $this->assertSame(['indexed' => 0, 'failed' => 0, 'remaining' => 0, 'stopped' => NULL], $this->runner()->run());
    $this->assertCount($calls, $this->embedded, 'A second run on unchanged tenders makes 0 calls (FR-09).');

    $tender->set(TenderFields::DESCRIPTION, 'Nouvelle description Drupal.')->save();
    $report = $this->runner()->run();
    $this->assertSame(1, $report['indexed'], 'A changed tender is embedded again: ' . print_r($report, TRUE) . print_r($this->container->get('database')->query('SELECT item_id, status FROM {search_api_item}')->fetchAll(), TRUE));
  }

  /**
   * A reached limit stops indexing and leaves the rest queued, not empty.
   */
  public function testLimitStopsIndexing(): void {
    $this->tender('26-100001', 'Portail Drupal', '', 'Rhône (69)', '+10 days');
    $this->tender('26-100002', 'TMA Java', '', 'Paris (75)', '+10 days');
    $this->config('tender_rag.settings')->set('limits.embeddings.daily', 1)->save();

    $report = $this->runner()->run();
    $this->assertSame(1, $report['indexed']);
    $this->assertSame(1, $report['remaining']);
    $this->assertSame('limit', $report['stopped']);
    $this->assertSame(1, (int) $this->container->get('database')->query("SELECT COUNT(*) FROM `{$this->table}`")->fetchField());
  }

  /**
   * Search ranks by meaning and applies the status and department filters.
   */
  public function testSearchAndFilters(): void {
    $drupal = $this->tender('26-100001', 'Refonte du portail Drupal', 'Site Drupal de la métropole.', 'Rhône (69)', '+10 days');
    $java = $this->tender('26-100002', 'Tierce maintenance Java', 'Applications Java.', 'Paris (75)', '+10 days');
    $closed = $this->tender('26-100003', 'Ancien site Drupal', 'Site Drupal 7.', 'Paris (75)', '-10 days');
    $this->runner()->run();
    $search = $this->container->get('tender_rag.semantic_search');

    $hits = $search->search('Drupal');
    $this->assertSame([(int) $drupal->id(), (int) $java->id()], array_map(static fn ($hit) => $hit->nid, $hits), 'Open tenders only, closest first.');
    $this->assertSame('Site Drupal de la métropole.', $hits[0]->passage);

    $all = array_map(static fn ($hit) => $hit->nid, $search->search('drupal', ['status' => SemanticSearch::STATUS_ALL]));
    $this->assertContains((int) $closed->id(), $all);
    $closed_only = array_map(static fn ($hit) => $hit->nid, $search->search('drupal', ['status' => SemanticSearch::STATUS_CLOSED]));
    $this->assertSame([(int) $closed->id()], $closed_only);
    $paris = array_map(static fn ($hit) => $hit->nid, $search->search('drupal', ['department' => $this->departments['Paris (75)']]));
    $this->assertSame([(int) $java->id()], $paris);

    $calls = count($this->embedded);
    $search->search('  DRUPAL ');
    $this->assertCount($calls, $this->embedded, 'A repeated query is answered from the vector cache.');
  }

  /**
   * Similar tenders come from stored vectors, without any API call.
   */
  public function testSimilarMakesNoCall(): void {
    $drupal = $this->tender('26-100001', 'Refonte du portail Drupal', '', 'Rhône (69)', '+10 days');
    $other = $this->tender('26-100002', 'Évolution du site Drupal', '', 'Paris (75)', '+5 days');
    $java = $this->tender('26-100003', 'Tierce maintenance Java', '', 'Paris (75)', '+5 days');
    $this->runner()->run();
    $calls = count($this->embedded);

    $similar = array_map(static fn ($hit) => $hit->nid, $this->container->get('tender_rag.semantic_search')->similar((int) $drupal->id()));
    $this->assertSame([(int) $other->id(), (int) $java->id()], $similar, 'The tender itself is excluded; closest first.');
    $this->assertCount($calls, $this->embedded, 'No embeddings call.');
  }

  /**
   * Creates and saves a published tender.
   */
  private function tender(string $notice_id, string $title, string $description, string $department, string $deadline): NodeInterface {
    $node = $this->createTender($notice_id);
    $node->set('title', $title);
    $node->set(TenderFields::DESCRIPTION, $description);
    $node->set(TenderFields::BUYER_ORG, 'Ville de Test');
    $node->set(TenderFields::ESTIMATED_VALUE, '987654');
    $node->set(TenderFields::DEPARTMENT, $this->departments[$department]);
    $node->set(TenderFields::DEADLINE, gmdate('Y-m-d\TH:i:s', (int) strtotime($deadline)));
    $node->save();
    return $node;
  }

  /**
   * The index runner, without real waits.
   */
  private function runner(): IndexRunner {
    $runner = $this->container->get('tender_rag.index_runner');
    $runner->setSleep(static function (float $seconds): void {});
    return $runner;
  }

}
