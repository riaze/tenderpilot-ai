<?php

declare(strict_types=1);

namespace Drupal\Tests\tender_rag\Unit;

use Drupal\Component\Serialization\Yaml;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * LEG-02: the exported vector index embeds whitelisted fields only.
 *
 * Reads the real config/sync export, so adding a field to the index without
 * updating this whitelist fails the build.
 */
#[Group('tender_rag')]
final class IndexWhitelistTest extends TestCase {

  /**
   * Fields whose text may be embedded and sent to the embeddings provider.
   */
  private const EMBEDDED = [
    'title' => 'title',
    'buyer_org' => 'field_buyer_org',
    'notice_type_name' => 'field_notice_type:entity:name',
    'department_name' => 'field_department:entity:name',
    'cpv_name' => 'field_cpv:entity:name',
    'description' => 'field_description',
  ];

  /**
   * Filter attributes: stored as columns, never embedded or sent.
   */
  private const ATTRIBUTES = [
    'nid' => 'nid',
    'notice_type' => 'field_notice_type',
    'department' => 'field_department',
    'deadline' => 'field_deadline',
    'status' => 'status',
  ];

  /**
   * The index has exactly the whitelisted fields, with the right roles.
   */
  public function testIndexedFieldsAreWhitelisted(): void {
    $index = $this->read('search_api.index.tenders_semantic');
    $paths = array_map(static fn (array $field): string => $field['property_path'], $index['field_settings']);
    $expected = self::EMBEDDED + self::ATTRIBUTES;
    ksort($expected);
    ksort($paths);
    $this->assertSame($expected, $paths, 'Exactly the whitelisted fields are indexed, from the right properties.');
    $this->assertSame(['node' => ['bundles' => ['default' => FALSE, 'selected' => ['tender']]]], array_intersect_key(
      ['node' => array_intersect_key($index['datasource_settings']['entity:node'], ['bundles' => TRUE])],
      ['node' => TRUE],
    ), 'Only tenders are indexed.');

    $options = $this->read('ai_search.index.tenders_semantic')['indexing_options'];
    foreach (array_keys(self::EMBEDDED) as $field) {
      $this->assertContains($options[$field]['indexing_option'], ['main_content', 'contextual_content'], "$field is embedded.");
    }
    foreach (array_keys(self::ATTRIBUTES) as $field) {
      $this->assertSame('attributes', $options[$field]['indexing_option'], "$field is a filter only.");
    }
  }

  /**
   * The server uses MariaDB vectors and the index never indexes on its own.
   */
  public function testIndexingGoesThroughTheGuard(): void {
    $server = $this->read('search_api.server.tender_vectors');
    $this->assertSame('mariadb', $server['backend_config']['database']);
    $index = $this->read('search_api.index.tenders_semantic');
    $this->assertSame(0, $index['options']['cron_limit'], 'Search API cron indexing is off; IndexRunner indexes under the cost guard.');
    $this->assertFalse($index['options']['index_directly'], 'Saving a node never calls the embeddings API.');
    $this->assertSame(['ai_search_tracker'], array_keys($index['tracker_settings']), 'Only the AI Search tracker resets chunk progress when a tender changes.');
  }

  /**
   * Reads one exported config file.
   *
   * @return array<string, mixed>
   *   The config data.
   */
  private function read(string $name): array {
    $file = dirname(__DIR__, 7) . '/config/sync/' . $name . '.yml';
    $this->assertFileExists($file);
    return Yaml::decode((string) file_get_contents($file));
  }

}
