<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Hook;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\node\NodeInterface;
use Drupal\tender_core\Deadline;
use Drupal\tender_core\TenderFields;
use Drupal\tender_rag\Index\IndexRunner;
use Drupal\tender_rag\Search\SemanticSearch;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations for TenderPilot RAG.
 */
final class TenderRagHooks {

  use StringTranslationTrait;

  /**
   * Pseudo-field of the similar tenders block on the tender display.
   */
  public const SIMILAR_FIELD = 'tender_rag_similar';

  public function __construct(
    #[Autowire(service: 'tender_rag.semantic_search')]
    private readonly SemanticSearch $search,
    #[Autowire(service: 'tender_rag.index_runner')]
    private readonly IndexRunner $runner,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly DateFormatterInterface $dateFormatter,
    #[Autowire(service: 'logger.channel.tender_rag')]
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Implements hook_theme().
   *
   * @return array<string, array<string, mixed>>
   *   Theme hooks.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'tender_rag_results' => ['variables' => ['items' => [], 'count' => 0]],
      'tender_rag_similar' => ['variables' => ['items' => []]],
    ];
  }

  /**
   * Implements hook_entity_extra_field_info().
   *
   * @return array<string, mixed>
   *   Extra fields.
   */
  #[Hook('entity_extra_field_info')]
  public function entityExtraFieldInfo(): array {
    $extra['node'][TenderFields::BUNDLE]['display'][self::SIMILAR_FIELD] = [
      'label' => $this->t('Similar tenders (AI)'),
      'description' => $this->t('Open tenders closest in meaning, from stored vectors.'),
      'weight' => 100,
      'visible' => FALSE,
    ];
    return $extra;
  }

  /**
   * Implements hook_ENTITY_TYPE_view() for nodes.
   *
   * @param array<string, mixed> $build
   *   The render array.
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   * @param \Drupal\Core\Entity\Display\EntityViewDisplayInterface $display
   *   The display.
   * @param string $view_mode
   *   The view mode.
   */
  #[Hook('node_view')]
  public function nodeView(array &$build, NodeInterface $node, EntityViewDisplayInterface $display, string $view_mode): void {
    if ($node->bundle() !== TenderFields::BUNDLE || !$display->getComponent(self::SIMILAR_FIELD)) {
      return;
    }
    $build['#cache']['tags'][] = Deadline::CACHE_TAG;
    $build['#cache']['tags'][] = 'node_list:' . TenderFields::BUNDLE;
    try {
      $hits = $this->search->similar((int) $node->id());
    }
    catch (\Throwable $e) {
      $this->logger->warning('Similar tenders unavailable: @message', ['@message' => $e->getMessage()]);
      return;
    }
    if ($hits === []) {
      return;
    }
    $items = [];
    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple(array_map(static fn ($hit) => $hit->nid, $hits));
    foreach ($hits as $hit) {
      $similar = $nodes[$hit->nid] ?? NULL;
      if (!$similar instanceof NodeInterface || !$similar->access('view')) {
        continue;
      }
      $deadline = $similar->get(TenderFields::DEADLINE)->date ?? NULL;
      $items[] = [
        'title' => $similar->label(),
        'url' => $similar->toUrl()->toString(),
        'deadline' => $deadline ? $this->t('Deadline: @date', ['@date' => $this->dateFormatter->format($deadline->getTimestamp(), 'custom', 'd/m/Y')]) : '',
      ];
    }
    if ($items !== []) {
      $build[self::SIMILAR_FIELD] = ['#theme' => 'tender_rag_similar', '#items' => $items];
    }
  }

  /**
   * Implements hook_cron().
   *
   * Indexes a small batch of queued tenders under the cost guard. Search API's
   * own cron indexing is off for this index (cron_limit 0), so every
   * embedding call goes through IndexRunner.
   */
  #[Hook('cron')]
  public function cron(): void {
    $batch = $this->runner->cronBatch();
    if ($batch > 0) {
      $this->runner->run($batch);
    }
  }

}
