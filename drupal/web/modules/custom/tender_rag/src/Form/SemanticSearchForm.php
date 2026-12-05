<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\tender_core\TenderFields;
use Drupal\tender_rag\Search\SemanticSearch;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * GET form of the "search by meaning" page.
 *
 * It submits to the same URL with query parameters, like the listing's
 * exposed filters, so results are bookmarkable and page-cacheable.
 */
final class SemanticSearchForm extends FormBase {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'tender_rag_search';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array{q?: string, statut?: string, departement?: int|null, type?: int|null} $values
   *   The current query parameters.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, array $values = []): array {
    $values += [
      'q' => '',
      'statut' => SemanticSearch::STATUS_OPEN,
      'departement' => NULL,
      'type' => NULL,
    ];
    $form['#method'] = 'get';
    $form['#token'] = FALSE;
    $form['#after_build'][] = [self::class, 'removeFormIds'];
    $form['#attributes']['class'][] = 'views-exposed-form';

    $form['q'] = [
      '#type' => 'search',
      '#title' => $this->t('Describe the mission you are looking for'),
      '#default_value' => $values['q'],
      '#maxlength' => SemanticSearch::MAX_QUERY_LENGTH,
      '#placeholder' => $this->t('e.g. redesign of a local authority website in Drupal'),
      '#wrapper_attributes' => ['class' => ['form-item-mots']],
    ];
    $form['statut'] = [
      '#type' => 'select',
      '#title' => $this->t('Status', [], ['context' => 'Tender status filter']),
      '#options' => [
        // Context: plural filter labels must not change the "Closed" badge.
        SemanticSearch::STATUS_OPEN => $this->t('Open', [], ['context' => 'Tender status filter']),
        SemanticSearch::STATUS_CLOSED => $this->t('Closed', [], ['context' => 'Tender status filter']),
        SemanticSearch::STATUS_ALL => $this->t('All', [], ['context' => 'Tender status filter']),
      ],
      '#default_value' => $values['statut'],
    ];
    $form['departement'] = [
      '#type' => 'select',
      '#title' => $this->t('Department'),
      '#options' => $this->termOptions(TenderFields::VOCABULARY_DEPARTMENT),
      '#empty_option' => $this->t('- Any -', [], ['context' => 'Tender status filter']),
      '#default_value' => $values['departement'],
    ];
    $form['type'] = [
      '#type' => 'select',
      '#title' => $this->t('Notice type'),
      '#options' => $this->termOptions(TenderFields::VOCABULARY_NOTICE_TYPE),
      '#empty_option' => $this->t('- Any -', [], ['context' => 'Tender status filter']),
      '#default_value' => $values['type'],
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Search'),
      // No "op" parameter in the URL.
      '#name' => '',
    ];
    return $form;
  }

  /**
   * Drops form_id and form_build_id from the GET URL.
   *
   * @param array<string, mixed> $form
   *   The built form.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public static function removeFormIds(array $form): array {
    unset($form['form_id'], $form['form_build_id'], $form['form_token']);
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // GET form: the controller reads the query parameters.
  }

  /**
   * Term names of a vocabulary, keyed by term ID, sorted by name.
   *
   * @return array<int, string>
   *   The options.
   */
  private function termOptions(string $vocabulary): array {
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('vid', $vocabulary)
      ->sort('name')
      ->execute();
    $options = [];
    foreach ($storage->loadMultiple($ids) as $term) {
      $options[(int) $term->id()] = (string) $term->label();
    }
    return $options;
  }

}
