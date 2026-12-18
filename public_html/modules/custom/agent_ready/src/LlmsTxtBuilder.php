<?php

declare(strict_types=1);

namespace Drupal\agent_ready;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;

/**
 * Builds the llms.txt summary of the site.
 *
 * URLs are built from plain strings, not from the router, so that the builder
 * also works outside of the routing system (e.g. in the HTTP middleware).
 *
 * @see https://llmstxt.org/
 */
final class LlmsTxtBuilder {

  /**
   * Constructs a LlmsTxtBuilder object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LanguageManagerInterface $languageManager,
  ) {}

  /**
   * Builds the llms.txt Markdown document.
   *
   * @param string $base_url
   *   The absolute base URL of the site, without trailing slash.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
   *   (optional) Cacheability metadata to update with the dependencies.
   *
   * @return string
   *   The llms.txt document.
   */
  public function build(string $base_url, ?CacheableMetadata $cacheability = NULL): string {
    $config = $this->configFactory->get('agent_ready.settings');
    $site = $this->configFactory->get('system.site');
    $cacheability?->addCacheableDependency($config);
    $cacheability?->addCacheableDependency($site);
    $cacheability?->addCacheableDependency($this->configFactory->get('language.negotiation'));

    $name = $config->get('organization_name') ?: $site->get('name');
    $languages = $this->languageManager->getLanguages();
    $primary = isset($languages['en']) ? 'en' : $this->languageManager->getDefaultLanguage()->getId();

    $lines = [];
    $lines[] = '# ' . $name;
    $lines[] = '';
    if ($slogan = $site->get('slogan')) {
      $lines[] = '> ' . $slogan;
      $lines[] = '';
    }
    if ($description = $config->get('organization_description')) {
      $lines[] = $description;
      $lines[] = '';
    }

    $language_notes = [];
    foreach ($languages as $language) {
      $language_notes[] = sprintf('%s (`%s`)', $language->getName(), $this->languageUrl($base_url, '/', $language->getId()));
    }
    $lines[] = 'Content is available in: ' . implode(', ', $language_notes) . '. Links below point to the ' . $languages[$primary]->getName() . ' version; replace the language prefix to switch language.';
    $lines[] = '';

    $lines[] = '## Key pages';
    $lines[] = '';
    foreach ((array) $config->get('key_pages') as $page) {
      $lines[] = $this->formatLink($page, $this->languageUrl($base_url, $page['path'], $primary));
    }
    $lines[] = '';

    $lines[] = '## Data';
    $lines[] = '';
    foreach ((array) $config->get('data_endpoints') as $endpoint) {
      $lines[] = $this->formatLink($endpoint, $base_url . $endpoint['path']);
    }
    $lines[] = '';

    $lines[] = '## For AI agents';
    $lines[] = '';
    if ($config->get('markdown_enabled')) {
      $lines[] = '- Markdown: request any page with the `Accept: text/markdown` HTTP header to receive a Markdown version instead of HTML.';
    }
    if ($search_path = $config->get('search_path')) {
      $lines[] = sprintf('- [Site search](%s?keys={query}): full-text search across all content.', $this->languageUrl($base_url, $search_path, $primary));
    }
    $lines[] = sprintf('- [MCP Server Card](%s/.well-known/mcp/server-card.json): Model Context Protocol server of the site (authenticated users only).', $base_url);
    if ($config->get('webmcp_enabled')) {
      $lines[] = '- WebMCP: pages register in-browser tools (`search_site`, `find_places`, `get_page_markdown`) for agents running in the browser.';
    }
    $lines[] = '';

    $lines[] = '## Contact';
    $lines[] = '';
    if ($contact_path = $config->get('contact_path')) {
      $lines[] = sprintf('- [Contact form](%s)', $this->languageUrl($base_url, $contact_path, $primary));
    }
    if ($email = $config->get('email')) {
      $lines[] = sprintf('- Email: <%s>', $email);
    }
    $lines[] = '';

    $lines[] = '## Optional';
    $lines[] = '';
    foreach ((array) $config->get('same_as') as $url) {
      $lines[] = sprintf('- [%s](%s)', parse_url($url, PHP_URL_HOST) ?: $url, $url);
    }
    $lines[] = sprintf('- [robots.txt](%s/robots.txt): crawling rules and content signals.', $base_url);

    return implode("\n", $lines) . "\n";
  }

  /**
   * Formats a configured link as a llms.txt list item.
   *
   * @param array $link
   *   An array with 'title' and optional 'description' keys.
   * @param string $url
   *   The absolute URL.
   *
   * @return string
   *   The Markdown list item.
   */
  private function formatLink(array $link, string $url): string {
    $item = sprintf('- [%s](%s)', $link['title'], $url);
    if (!empty($link['description'])) {
      $item .= ': ' . $link['description'];
    }
    return $item;
  }

  /**
   * Builds the absolute URL of a path in a given language.
   *
   * @param string $base_url
   *   The absolute base URL, without trailing slash.
   * @param string $path
   *   The path alias, with leading slash.
   * @param string $langcode
   *   The language code.
   *
   * @return string
   *   The absolute URL including the language prefix, if any.
   */
  public function languageUrl(string $base_url, string $path, string $langcode = LanguageInterface::LANGCODE_DEFAULT): string {
    $prefixes = (array) $this->configFactory->get('language.negotiation')->get('url.prefixes');
    $prefix = $prefixes[$langcode] ?? '';
    $url = $base_url . ($prefix !== '' ? '/' . $prefix : '');
    return $path === '/' ? $url . '/' : $url . $path;
  }

}
