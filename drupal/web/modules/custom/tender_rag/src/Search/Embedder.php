<?php

declare(strict_types=1);

namespace Drupal\tender_rag\Search;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\Embeddings\EmbeddingsOutput;

/**
 * Typed access to embeddings through the AI module's provider proxy.
 *
 * The proxy fires the AI events (so the cost guard sees every call) and
 * forwards provider methods through __call(), which static analysis cannot
 * see. This class keeps that one dynamic call in a single typed place.
 */
final class Embedder {

  public function __construct(
    private readonly AiProviderPluginManager $aiProvider,
  ) {}

  /**
   * The embedding vector of $text.
   *
   * @param string $text
   *   The text to embed.
   * @param string $providerId
   *   The AI provider plugin ID.
   * @param string $modelId
   *   The embeddings model ID.
   * @param string[] $tags
   *   AI request tags.
   *
   * @return float[]
   *   The vector.
   */
  public function embed(string $text, string $providerId, string $modelId, array $tags = []): array {
    $output = $this->aiProvider->createInstance($providerId)->__call('embeddings', [$text, $modelId, $tags]);
    if (!$output instanceof EmbeddingsOutput) {
      throw new \UnexpectedValueException(sprintf('Provider "%s" returned no embeddings output.', $providerId));
    }
    return array_map('floatval', $output->getNormalized());
  }

}
