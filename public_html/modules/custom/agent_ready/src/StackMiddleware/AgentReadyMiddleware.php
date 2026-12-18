<?php

declare(strict_types=1);

namespace Drupal\agent_ready\StackMiddleware;

use Drupal\agent_ready\LlmsTxtBuilder;
use Drupal\agent_ready\MarkdownConverter;
use Drupal\Core\Config\ConfigFactoryInterface;
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Serves Markdown to agents and advertises agent resources via Link headers.
 *
 * This middleware wraps the page cache, so the page cache keeps storing the
 * HTML variant only and the Markdown variant is derived from it on the way
 * out. Responses of both variants carry "Vary: Accept" so that reverse
 * proxies and CDNs keep them apart.
 */
final class AgentReadyMiddleware implements HttpKernelInterface {

  /**
   * The Markdown media type.
   */
  public const MARKDOWN_MIME = 'text/markdown';

  /**
   * Constructs an AgentReadyMiddleware object.
   *
   * @param \Symfony\Component\HttpKernel\HttpKernelInterface $httpKernel
   *   The decorated kernel.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\agent_ready\MarkdownConverter $markdownConverter
   *   The Markdown converter.
   * @param \Drupal\agent_ready\LlmsTxtBuilder $llmsTxtBuilder
   *   The llms.txt builder.
   */
  public function __construct(
    private readonly HttpKernelInterface $httpKernel,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly MarkdownConverter $markdownConverter,
    private readonly LlmsTxtBuilder $llmsTxtBuilder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
    $response = $this->httpKernel->handle($request, $type, $catch);

    if ($type !== self::MAIN_REQUEST || !$request->isMethodCacheable() || !$this->isHtml($response)) {
      return $response;
    }

    $config = $this->configFactory->get('agent_ready.settings');
    $markdown_enabled = (bool) $config->get('markdown_enabled');
    $base_url = $request->getSchemeAndHttpHost() . $request->getBasePath();

    if ($markdown_enabled) {
      $response->setVary('Accept', FALSE);
      if ($response->getStatusCode() === Response::HTTP_OK && static::wantsMarkdown($request)) {
        return $this->toMarkdownResponse($request, $response, $base_url);
      }
    }

    if ($config->get('link_header_enabled')) {
      $page_url = $request->getSchemeAndHttpHost() . $request->getBaseUrl() . $request->getPathInfo();
      $links = [
        sprintf('<%s/llms.txt>; rel="describedby"; type="text/plain"; title="llms.txt"', $base_url),
        sprintf('<%s/.well-known/mcp/server-card.json>; rel="service-desc"; type="application/json"; title="MCP Server Card"', $base_url),
        sprintf('<%s/sitemap.xml>; rel="sitemap"; type="application/xml"', $base_url),
      ];
      if ($markdown_enabled) {
        array_unshift($links, sprintf('<%s>; rel="alternate"; type="%s"', $page_url, self::MARKDOWN_MIME));
      }
      $response->headers->set('Link', $links, FALSE);
    }

    return $response;
  }

  /**
   * Checks whether the client prefers Markdown over HTML.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return bool
   *   TRUE if text/markdown is accepted with a quality not lower than
   *   text/html.
   */
  public static function wantsMarkdown(Request $request): bool {
    $header = (string) $request->headers->get('Accept', '');
    if (!str_contains($header, 'markdown')) {
      return FALSE;
    }
    $accept = AcceptHeader::fromString($header);
    $markdown = $accept->get(self::MARKDOWN_MIME) ?? $accept->get('text/x-markdown');
    if (!$markdown || $markdown->getQuality() <= 0) {
      return FALSE;
    }
    $html = $accept->get('text/html');
    return !$html || $markdown->getQuality() >= $html->getQuality();
  }

  /**
   * Checks whether a response is a buffered HTML document.
   *
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The response.
   *
   * @return bool
   *   TRUE for HTML responses with an in-memory body.
   */
  private function isHtml(Response $response): bool {
    return str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')
      && is_string($response->getContent());
  }

  /**
   * Turns an HTML response into its Markdown representation.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The HTML response.
   * @param string $base_url
   *   The absolute base URL of the site.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The same response, with a Markdown body.
   */
  private function toMarkdownResponse(Request $request, Response $response, string $base_url): Response {
    $page = $this->markdownConverter->convert((string) $response->getContent(), $request->getSchemeAndHttpHost());
    $canonical = $request->getSchemeAndHttpHost() . $request->getBaseUrl() . $request->getPathInfo();

    $front_matter = [
      '---',
      'title: ' . json_encode($page['title'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'url: ' . $canonical,
    ];
    if ($page['language'] !== '') {
      $front_matter[] = 'language: ' . $page['language'];
    }
    $front_matter[] = '---';

    if ($this->isFrontPage($request)) {
      // The front page is an interactive map with little text: describe the
      // whole site instead, like llms.txt does.
      $body = $this->llmsTxtBuilder->build($base_url) . "\n";
      if ($page['markdown'] !== '') {
        $body .= "## Page content\n\n" . $page['markdown'] . "\n";
      }
    }
    elseif (str_starts_with($page['markdown'], '# ')) {
      $body = $page['markdown'] . "\n";
    }
    else {
      $body = '# ' . preg_replace('/\s*\|.*$/u', '', $page['title']) . "\n\n" . $page['markdown'] . "\n";
    }

    $response->setContent(implode("\n", $front_matter) . "\n\n" . $body);
    $response->headers->set('Content-Type', self::MARKDOWN_MIME . '; charset=utf-8');
    $response->headers->remove('Content-Length');
    $response->headers->remove('ETag');
    $response->headers->set('Link', sprintf('<%s>; rel="canonical"; type="text/html"', $canonical), FALSE);
    $response->headers->set('X-Robots-Tag', 'noindex');
    return $response;
  }

  /**
   * Checks whether the request targets the front page.
   *
   * The routing system is no longer available at this point, so the check is
   * done on the path: the site root, with or without language prefix, or the
   * configured front page path.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return bool
   *   TRUE for the front page.
   */
  private function isFrontPage(Request $request): bool {
    $prefixes = array_filter((array) $this->configFactory->get('language.negotiation')->get('url.prefixes'));
    $path = rtrim($request->getPathInfo(), '/');
    foreach ($prefixes as $prefix) {
      if ($path === '/' . $prefix || str_starts_with($path, '/' . $prefix . '/')) {
        $path = substr($path, strlen($prefix) + 1);
        break;
      }
    }
    $front = rtrim((string) $this->configFactory->get('system.site')->get('page.front'), '/');
    return $path === '' || $path === $front;
  }

}
