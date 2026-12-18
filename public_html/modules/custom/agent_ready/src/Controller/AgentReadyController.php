<?php

declare(strict_types=1);

namespace Drupal\agent_ready\Controller;

use Drupal\agent_ready\LlmsTxtBuilder;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Serves the machine-readable resources for AI agents.
 */
final class AgentReadyController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * Browser and proxy cache lifetime of the resources, in seconds.
   */
  private const MAX_AGE = 3600;

  /**
   * Constructs an AgentReadyController object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\agent_ready\LlmsTxtBuilder $llmsTxtBuilder
   *   The llms.txt builder.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LlmsTxtBuilder $llmsTxtBuilder,
  ) {}

  /**
   * Serves /llms.txt.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Drupal\Core\Cache\CacheableResponse
   *   The llms.txt document.
   */
  public function llmsTxt(Request $request): CacheableResponse {
    $cacheability = (new CacheableMetadata())->addCacheContexts(['url.site']);
    $content = $this->llmsTxtBuilder->build($this->getBaseUrl($request), $cacheability);
    $response = new CacheableResponse($content, 200, [
      'Content-Type' => 'text/plain; charset=utf-8',
    ]);
    return $this->finalize($response, $cacheability);
  }

  /**
   * Serves the MCP Server Card at /.well-known/mcp/server-card.json.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   The MCP Server Card.
   *
   * @see https://github.com/modelcontextprotocol/experimental-ext-server-card
   */
  public function serverCard(Request $request): CacheableJsonResponse {
    $config = $this->configFactory->get('agent_ready.settings');
    $site = $this->configFactory->get('system.site');
    $cacheability = (new CacheableMetadata())
      ->addCacheContexts(['url.site'])
      ->addCacheableDependency($config)
      ->addCacheableDependency($site);
    $base_url = $this->getBaseUrl($request);

    $card = [
      '$schema' => 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json',
      'name' => $config->get('mcp_server_name'),
      'version' => $config->get('mcp_server_version'),
      'title' => $config->get('organization_name') ?: $site->get('name'),
      'description' => 'Read and manage Taranto-Viva.com content (places, images, events, reports).',
      'websiteUrl' => $base_url . '/',
      'icons' => [
        [
          'src' => $base_url . '/' . ltrim((string) $config->get('logo_path'), '/'),
          'mimeType' => 'image/svg+xml',
        ],
      ],
      'remotes' => [
        [
          'type' => 'streamable-http',
          'url' => $base_url . $config->get('mcp_endpoint_path'),
          'headers' => [
            [
              'name' => 'Authorization',
              'description' => 'HTTP Basic credentials of a site account with the "use mcp server" permission.',
              'isRequired' => TRUE,
              'isSecret' => TRUE,
            ],
          ],
          'supportedProtocolVersions' => array_values((array) $config->get('mcp_protocol_versions')),
        ],
      ],
      // Not part of the v1 card schema, which leaves capabilities to runtime
      // negotiation, but expected by several discovery tools.
      'capabilities' => [
        'tools' => ['listChanged' => FALSE],
      ],
    ];

    $response = new CacheableJsonResponse($card);
    $response->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $this->finalize($response, $cacheability);
  }

  /**
   * Serves the AI Catalog at /.well-known/ai-catalog.json.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   The AI Catalog pointing at the MCP Server Card.
   */
  public function aiCatalog(Request $request): CacheableJsonResponse {
    $base_url = $this->getBaseUrl($request);
    $host = $request->getHost();
    $name = substr((string) strrchr((string) $this->configFactory->get('agent_ready.settings')->get('mcp_server_name'), '/'), 1) ?: 'drupal';
    $catalog = [
      'specVersion' => '1.0',
      'entries' => [
        [
          'identifier' => sprintf('urn:air:%s:mcp:%s', preg_replace('/^www\./', '', $host), $name),
          'type' => 'application/mcp-server-card+json',
          'url' => $base_url . '/.well-known/mcp/server-card.json',
        ],
      ],
    ];
    $cacheability = (new CacheableMetadata())
      ->addCacheContexts(['url.site'])
      ->addCacheableDependency($this->configFactory->get('agent_ready.settings'));
    $response = new CacheableJsonResponse($catalog, 200, ['Content-Type' => 'application/ai-catalog+json']);
    $response->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return $this->finalize($response, $cacheability);
  }

  /**
   * Adds cacheability and public, CORS-friendly cache headers.
   *
   * @param \Drupal\Core\Cache\CacheableResponse|\Drupal\Core\Cache\CacheableJsonResponse $response
   *   The response.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   The cacheability metadata.
   *
   * @return \Drupal\Core\Cache\CacheableResponse|\Drupal\Core\Cache\CacheableJsonResponse
   *   The response.
   */
  private function finalize(CacheableResponse|CacheableJsonResponse $response, CacheableMetadata $cacheability): CacheableResponse|CacheableJsonResponse {
    $response->addCacheableDependency($cacheability);
    $response->setPublic();
    $response->setMaxAge(self::MAX_AGE);
    $response->headers->set('Access-Control-Allow-Origin', '*');
    $response->headers->set('X-Robots-Tag', 'noindex');
    return $response;
  }

  /**
   * Gets the absolute base URL of the site, without trailing slash.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return string
   *   The base URL.
   */
  private function getBaseUrl(Request $request): string {
    return $request->getSchemeAndHttpHost() . $request->getBasePath();
  }

}
