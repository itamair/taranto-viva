<?php

declare(strict_types=1);

namespace Drupal\agent_ready;

use League\HTMLToMarkdown\HtmlConverter;

/**
 * Converts a rendered HTML page into a compact Markdown document.
 */
final class MarkdownConverter {

  /**
   * Elements that carry no readable content for agents.
   */
  private const REMOVED_TAGS = [
    'script',
    'style',
    'noscript',
    'template',
    'svg',
    'canvas',
    'iframe',
    'form',
    'button',
    'input',
    'select',
    'textarea',
    'nav',
    'link',
    'meta',
  ];

  /**
   * Converts a full HTML page into Markdown.
   *
   * @param string $html
   *   The full HTML document.
   * @param string $base_url
   *   The scheme and host used to make relative links absolute.
   *
   * @return array
   *   An array with the keys 'title', 'language' and 'markdown'.
   */
  public function convert(string $html, string $base_url): array {
    $previous = libxml_use_internal_errors(TRUE);
    $document = new \DOMDocument();
    $document->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_COMPACT);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $xpath = new \DOMXPath($document);
    $title = trim((string) $xpath->evaluate('string(//title)'));
    $language = trim((string) $xpath->evaluate('string(/html/@lang)'));

    $root = $xpath->query('//main')->item(0)
      ?? $xpath->query('//*[@role="main"]')->item(0)
      ?? $xpath->query('//body')->item(0);
    if (!$root) {
      return ['title' => $title, 'language' => $language, 'markdown' => ''];
    }

    $this->removeNodes($xpath, $root);
    $this->absolutizeUrls($xpath, $root, $base_url);

    $inner = '';
    foreach ($root->childNodes as $child) {
      $inner .= $document->saveHTML($child);
    }

    return [
      'title' => $title,
      'language' => $language,
      'markdown' => $this->toMarkdown($inner),
    ];
  }

  /**
   * Converts an HTML fragment to Markdown.
   *
   * @param string $html
   *   The HTML fragment.
   *
   * @return string
   *   The Markdown.
   */
  public function toMarkdown(string $html): string {
    if (class_exists(HtmlConverter::class)) {
      $converter = new HtmlConverter([
        'strip_tags' => TRUE,
        'remove_nodes' => implode(' ', self::REMOVED_TAGS),
        'header_style' => 'atx',
        'hard_break' => TRUE,
        'strip_placeholder_links' => TRUE,
      ]);
      $markdown = $converter->convert($html);
    }
    else {
      // Minimal fallback that keeps paragraphs and line breaks readable.
      $html = preg_replace('#<(br|/p|/div|/li|/h[1-6]|/tr)\b[^>]*>#i', "$0\n", $html);
      $markdown = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    // Collapse the whitespace left behind by Twig templates.
    $markdown = preg_replace('/[ \t]+$/m', '', $markdown);
    $markdown = preg_replace("/\n{3,}/", "\n\n", $markdown);
    return trim($markdown);
  }

  /**
   * Removes the nodes that carry no readable content.
   *
   * @param \DOMXPath $xpath
   *   The XPath helper.
   * @param \DOMNode $root
   *   The root node to clean.
   */
  private function removeNodes(\DOMXPath $xpath, \DOMNode $root): void {
    $queries = array_map(static fn(string $tag): string => './/' . $tag, self::REMOVED_TAGS);
    $queries[] = './/*[@aria-hidden="true"]';
    $queries[] = './/*[contains(concat(" ", normalize-space(@class), " "), " visually-hidden ")]';
    $nodes = [];
    foreach ($xpath->query(implode(' | ', $queries), $root) as $node) {
      $nodes[] = $node;
    }
    foreach ($nodes as $node) {
      $node->parentNode?->removeChild($node);
    }
  }

  /**
   * Makes the relative links and images of a node absolute.
   *
   * @param \DOMXPath $xpath
   *   The XPath helper.
   * @param \DOMNode $root
   *   The root node.
   * @param string $base_url
   *   The scheme and host.
   */
  private function absolutizeUrls(\DOMXPath $xpath, \DOMNode $root, string $base_url): void {
    foreach ($xpath->query('.//a[@href] | .//img[@src]', $root) as $element) {
      /** @var \DOMElement $element */
      $attribute = $element->hasAttribute('href') ? 'href' : 'src';
      $value = $element->getAttribute($attribute);
      if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
        $element->setAttribute($attribute, $base_url . $value);
      }
    }
  }

}
