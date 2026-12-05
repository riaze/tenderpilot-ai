<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Url;
use Drupal\tender_core\Deadline;
use Drupal\tender_rag\Search\SemanticSearch;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The "search by meaning" page (FR-11).
 *
 * When the cost guard, the visitor rate limit or the provider stops a query,
 * the page says so and links to the keyword listing instead (FR-10).
 */
final class SemanticSearchController extends ControllerBase {

  private const FLOOD_EVENT = 'tender_rag.query';

  public function __construct(
    private readonly SemanticSearch $search,
    private readonly FloodInterface $flood,
    private readonly LoggerInterface $logger,
    private readonly KillSwitch $pageCacheKillSwitch,
    ConfigFactoryInterface $configFactory,
  ) {
    $this->configFactory = $configFactory;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('tender_rag.semantic_search'),
      $container->get('flood'),
      $container->get('logger.channel.tender_rag'),
      $container->get('page_cache_kill_switch'),
      $container->get('config.factory'),
    );
  }

  /**
   * Builds the page.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function page(Request $request): array {
    $status = (string) $request->query->get('statut', SemanticSearch::STATUS_OPEN);
    if (!in_array($status, [SemanticSearch::STATUS_OPEN, SemanticSearch::STATUS_CLOSED, SemanticSearch::STATUS_ALL], TRUE)) {
      $status = SemanticSearch::STATUS_OPEN;
    }
    $values = [
      'q' => mb_substr(trim((string) $request->query->get('q', '')), 0, SemanticSearch::MAX_QUERY_LENGTH),
      'statut' => $status,
      'departement' => ((int) $request->query->get('departement')) ?: NULL,
      'type' => ((int) $request->query->get('type')) ?: NULL,
    ];

    $build = [
      '#cache' => [
        'contexts' => ['url.query_args'],
        'tags' => [
          'node_list:tender',
          'search_api_list:' . $this->config('tender_rag.settings')->get('index_id'),
          Deadline::CACHE_TAG,
        ],
      ],
      'intro' => [
        '#markup' => '<p class="tender-rag__intro">' . $this->t('Describe a mission in your own words: tenders are ranked by meaning, not by exact keywords.') . '</p>',
      ],
      'form' => $this->formBuilder()->getForm('Drupal\tender_rag\Form\SemanticSearchForm', $values),
    ];
    if ($values['q'] === '') {
      return $build;
    }

    $hits = NULL;
    $problem = NULL;
    $limit = (int) $this->config('tender_rag.settings')->get('query_rate_limit');
    if (!$this->search->isCached($values['q']) && !$this->flood->isAllowed(self::FLOOD_EVENT, $limit, 3600)) {
      $problem = $this->t('You have made many searches in a short time.');
    }
    else {
      try {
        if (!$this->search->isCached($values['q'])) {
          $this->flood->register(self::FLOOD_EVENT, 3600);
        }
        $hits = $this->search->search($values['q'], [
          'status' => $values['statut'],
          'department' => $values['departement'],
          'notice_type' => $values['type'],
        ]);
      }
      catch (\Throwable $e) {
        $this->logger->warning('Semantic search unavailable: @message', ['@message' => $e->getMessage()]);
        $problem = $this->t('Search by meaning is unavailable right now.');
      }
    }

    if ($hits === NULL) {
      // Do not cache a temporary failure, in the render cache or in the
      // internal page cache (which ignores max-age).
      $build['#cache']['max-age'] = 0;
      $this->pageCacheKillSwitch->trigger();
      $keyword_url = Url::fromRoute('view.tenders.page_1', [], ['query' => ['mots' => $values['q']]])->toString();
      $build['fallback'] = [
        '#markup' => '<p class="messages messages--warning">' . $problem . ' ' . $this->t('<a href=":url">Search the same words in the listing</a> instead.', [':url' => $keyword_url]) . '</p>',
      ];
      return $build;
    }

    $nodes = $this->entityTypeManager()->getStorage('node')->loadMultiple(array_map(static fn ($hit) => $hit->nid, $hits));
    $view_builder = $this->entityTypeManager()->getViewBuilder('node');
    $items = [];
    foreach ($hits as $hit) {
      $node = $nodes[$hit->nid] ?? NULL;
      if ($node === NULL || !$node->access('view')) {
        continue;
      }
      $items[] = [
        'card' => $view_builder->view($node, 'teaser'),
        'passage' => $hit->passage,
      ];
    }
    $build['results'] = [
      '#theme' => 'tender_rag_results',
      '#items' => $items,
      '#count' => count($items),
    ];
    return $build;
  }

}
