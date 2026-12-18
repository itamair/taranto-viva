<?php

declare(strict_types=1);

namespace Drupal\agent_ready;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Controller\TitleResolverInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Builds the schema.org JSON-LD graph describing the site and current page.
 */
final class JsonLdBuilder {

  /**
   * Schema.org types that are a CreativeWork, so they get authoring dates.
   */
  private const CREATIVE_WORK_TYPES = [
    'Article',
    'BlogPosting',
    'NewsArticle',
    'Photograph',
    'ImageObject',
    'Report',
    'CreativeWork',
    'Map',
  ];

  /**
   * Constructs a JsonLdBuilder object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   * @param \Drupal\Core\Path\PathMatcherInterface $pathMatcher
   *   The path matcher.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Core\Controller\TitleResolverInterface $titleResolver
   *   The title resolver.
   * @param \Drupal\Core\File\FileUrlGeneratorInterface $fileUrlGenerator
   *   The file URL generator.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly RouteMatchInterface $routeMatch,
    private readonly PathMatcherInterface $pathMatcher,
    private readonly LanguageManagerInterface $languageManager,
    private readonly RequestStack $requestStack,
    private readonly TitleResolverInterface $titleResolver,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * Builds the JSON-LD document for the current page.
   *
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability metadata, updated with the dependencies of the output.
   *
   * @return array
   *   The JSON-LD document, ready to be JSON encoded.
   */
  public function build(CacheableMetadata $cacheability): array {
    $config = $this->configFactory->get('agent_ready.settings');
    $site = $this->configFactory->get('system.site');
    $cacheability->addCacheableDependency($config);
    $cacheability->addCacheableDependency($site);
    $cacheability->addCacheContexts(['url.site', 'url.path', 'languages:language_interface']);

    $base = $this->getBaseUrl();
    $langcode = $this->languageManager->getCurrentLanguage()->getId();
    $site_name = $config->get('organization_name') ?: $site->get('name');
    $description = (string) $config->get('organization_description');
    $org_id = $base . '/#organization';
    $website_id = $base . '/#website';
    $home_url = Url::fromRoute('<front>', [], ['absolute' => TRUE])->toString();

    $graph = [];
    $graph[] = $this->buildOrganization($config, $site_name, $base, $home_url, $description);

    $website = [
      '@type' => 'WebSite',
      '@id' => $website_id,
      'url' => $home_url,
      'name' => $site_name,
      'description' => $site->get('slogan') ?: $description,
      'inLanguage' => array_keys($this->languageManager->getLanguages()),
      'publisher' => ['@id' => $org_id],
    ];
    if ($search_path = $config->get('search_path')) {
      $search_url = Url::fromUserInput($search_path, ['absolute' => TRUE])->toString();
      $website['potentialAction'] = [
        '@type' => 'SearchAction',
        'target' => [
          '@type' => 'EntryPoint',
          'urlTemplate' => $search_url . '?keys={search_term_string}',
        ],
        'query-input' => 'required name=search_term_string',
      ];
    }
    $graph[] = $website;

    $request = $this->requestStack->getCurrentRequest();
    $page_url = $request ? $request->getSchemeAndHttpHost() . $request->getRequestUri() : $home_url;
    // Drop any query string from the page identifier.
    $page_url = strtok($page_url, '?');
    $is_front = $this->pathMatcher->isFrontPage();

    $webpage = [
      '@type' => $is_front ? 'CollectionPage' : 'WebPage',
      '@id' => $page_url . '#webpage',
      'url' => $page_url,
      'name' => $is_front ? $site_name : $this->getPageTitle($site_name),
      'isPartOf' => ['@id' => $website_id],
      'inLanguage' => $langcode,
      'publisher' => ['@id' => $org_id],
    ];

    if ($is_front) {
      $webpage['about'] = ['@id' => $org_id];
      $webpage['description'] = $description;
      $webpage['mainEntity'] = [
        '@type' => 'Map',
        '@id' => $page_url . '#map',
        'name' => (string) ($site->get('slogan') ?: $site_name),
        'url' => $page_url,
        'description' => 'Interactive map of places of interest, georeferenced images, events and civic reports in Taranto.',
        'spatialCoverage' => $this->buildAreaServed($config),
        'publisher' => ['@id' => $org_id],
      ];
    }

    $node = $this->routeMatch->getParameter('node');
    if ($node instanceof NodeInterface && $this->routeMatch->getRouteName() === 'entity.node.canonical') {
      $cacheability->addCacheableDependency($node);
      $entity = $this->buildNodeEntity($node, $config, $page_url, $org_id);
      if ($entity) {
        $webpage['mainEntity'] = ['@id' => $entity['@id']];
        $webpage['name'] = $node->label();
        $graph[] = $entity;
      }
    }
    $graph[] = $webpage;

    return [
      '@context' => 'https://schema.org',
      '@graph' => $graph,
    ];
  }

  /**
   * Builds the Organization node.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The module settings.
   * @param string $site_name
   *   The organization name.
   * @param string $base
   *   The absolute base URL of the site.
   * @param string $home_url
   *   The absolute URL of the front page.
   * @param string $description
   *   The organization description.
   *
   * @return array
   *   The Organization JSON-LD node.
   */
  private function buildOrganization(ImmutableConfig $config, string $site_name, string $base, string $home_url, string $description): array {
    $organization = [
      '@type' => $config->get('organization_type') ?: 'Organization',
      '@id' => $base . '/#organization',
      'name' => $site_name,
      'url' => $home_url,
    ];
    if ($description) {
      $organization['description'] = $description;
    }
    if ($logo = $config->get('logo_path')) {
      $organization['logo'] = [
        '@type' => 'ImageObject',
        'url' => $this->fileUrlGenerator->generateAbsoluteString($logo),
      ];
    }
    $email = $config->get('email');
    if ($email) {
      $organization['email'] = $email;
    }
    $contact_point = ['@type' => 'ContactPoint', 'contactType' => 'customer support'];
    if ($email) {
      $contact_point['email'] = $email;
    }
    if ($contact_path = $config->get('contact_path')) {
      $contact_point['url'] = Url::fromUserInput($contact_path, ['absolute' => TRUE])->toString();
    }
    $contact_point['availableLanguage'] = array_keys($this->languageManager->getLanguages());
    $organization['contactPoint'] = $contact_point;

    if ($area = $this->buildAreaServed($config)) {
      $organization['areaServed'] = $area;
    }
    if ($founder = $config->get('founder_name')) {
      $organization['founder'] = array_filter([
        '@type' => 'Person',
        'name' => $founder,
        'sameAs' => $config->get('founder_url') ?: NULL,
      ]);
    }
    $same_as = array_values(array_filter((array) $config->get('same_as')));
    if ($same_as) {
      $organization['sameAs'] = $same_as;
    }
    return $organization;
  }

  /**
   * Builds the area served (a Place) from the settings.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The module settings.
   *
   * @return array
   *   The Place JSON-LD node, or an empty array.
   */
  private function buildAreaServed(ImmutableConfig $config): array {
    $area = (string) $config->get('area_served');
    if ($area === '') {
      return [];
    }
    return [
      '@type' => 'City',
      'name' => $area,
      'geo' => [
        '@type' => 'GeoCoordinates',
        'latitude' => 40.4644,
        'longitude' => 17.2470,
      ],
    ];
  }

  /**
   * Builds the main entity JSON-LD node for a content entity.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   * @param \Drupal\Core\Config\ImmutableConfig $config
   *   The module settings.
   * @param string $page_url
   *   The absolute URL of the page.
   * @param string $org_id
   *   The identifier of the Organization node.
   *
   * @return array|null
   *   The JSON-LD node, or NULL when the bundle is not mapped.
   */
  private function buildNodeEntity(NodeInterface $node, ImmutableConfig $config, string $page_url, string $org_id): ?array {
    $type = $config->get('node_types.' . $node->bundle());
    if (!$type) {
      return NULL;
    }
    $entity = [
      '@type' => $type,
      '@id' => $page_url . '#' . strtolower($type),
      'name' => $node->label(),
      'url' => $page_url,
    ];
    if ($description = $this->getNodeDescription($node)) {
      $entity['description'] = $description;
    }

    $geo = $this->getNodeGeo($node);
    $dates = $this->getNodeDates($node);

    if (in_array($type, self::CREATIVE_WORK_TYPES, TRUE)) {
      $entity['headline'] = Unicode::truncate($node->label(), 110, TRUE, TRUE);
      $entity['inLanguage'] = $node->language()->getId();
      $entity['datePublished'] = date('c', (int) $node->getCreatedTime());
      $entity['dateModified'] = date('c', (int) $node->getChangedTime());
      $entity['publisher'] = ['@id' => $org_id];
      if ($geo) {
        $entity['contentLocation'] = ['@type' => 'Place', 'geo' => $geo];
      }
    }
    elseif ($type === 'Event') {
      if (!empty($dates['start'])) {
        $entity['startDate'] = $dates['start'];
      }
      if (!empty($dates['end'])) {
        $entity['endDate'] = $dates['end'];
      }
      $entity['eventAttendanceMode'] = 'https://schema.org/OfflineEventAttendanceMode';
      $entity['location'] = $geo
        ? ['@type' => 'Place', 'name' => $node->label(), 'geo' => $geo]
        : $this->buildAreaServed($config);
      $entity['organizer'] = ['@id' => $org_id];
    }
    elseif ($geo) {
      $entity['geo'] = $geo;
      $entity['hasMap'] = $page_url;
    }

    return $entity;
  }

  /**
   * Gets a short plain-text description of a node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return string
   *   The description, or an empty string.
   */
  private function getNodeDescription(NodeInterface $node): string {
    if (!$node->hasField('body') || $node->get('body')->isEmpty()) {
      return '';
    }
    $item = $node->get('body')->first();
    $text = $item->summary ?: $item->value;
    $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    return Unicode::truncate($text, 300, TRUE, TRUE);
  }

  /**
   * Gets the coordinates of the first non-empty geofield of a node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return array
   *   A GeoCoordinates JSON-LD node, or an empty array.
   */
  private function getNodeGeo(NodeInterface $node): array {
    foreach ($node->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() !== 'geofield') {
        continue;
      }
      $items = $node->get($name);
      if (!$items instanceof FieldItemListInterface || $items->isEmpty()) {
        continue;
      }
      $item = $items->first();
      if (is_numeric($item->lat ?? NULL) && is_numeric($item->lon ?? NULL)) {
        return [
          '@type' => 'GeoCoordinates',
          'latitude' => round((float) $item->lat, 6),
          'longitude' => round((float) $item->lon, 6),
        ];
      }
    }
    return [];
  }

  /**
   * Gets the start and end dates of the first date field of a node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return array
   *   An array with optional 'start' and 'end' ISO 8601 strings.
   */
  private function getNodeDates(NodeInterface $node): array {
    foreach ($node->getFieldDefinitions() as $name => $definition) {
      if (!in_array($definition->getType(), ['daterange', 'datetime', 'smartdate'], TRUE)) {
        continue;
      }
      $items = $node->get($name);
      if ($items->isEmpty()) {
        continue;
      }
      $item = $items->first();
      return array_filter([
        'start' => $this->normalizeDate($item->value ?? NULL),
        'end' => $this->normalizeDate($item->end_value ?? NULL),
      ]);
    }
    return [];
  }

  /**
   * Normalizes a stored date value to an ISO 8601 string.
   *
   * @param mixed $value
   *   A datetime storage string or a timestamp.
   *
   * @return string|null
   *   The ISO 8601 date, or NULL.
   */
  private function normalizeDate(mixed $value): ?string {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    if (is_numeric($value)) {
      return date('c', (int) $value);
    }
    // Date-only values are kept as they are, datetimes are stored in UTC.
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
      return (string) $value;
    }
    $timestamp = strtotime($value . ' UTC');
    return $timestamp ? date('c', $timestamp) : NULL;
  }

  /**
   * Gets the title of the current page as a plain string.
   *
   * @param string $fallback
   *   The title to use when none can be resolved.
   *
   * @return string
   *   The page title.
   */
  private function getPageTitle(string $fallback): string {
    $request = $this->requestStack->getCurrentRequest();
    $route = $this->routeMatch->getRouteObject();
    if (!$request || !$route) {
      return $fallback;
    }
    $title = $this->titleResolver->getTitle($request, $route);
    if (is_array($title)) {
      $title = $title['#markup'] ?? '';
    }
    $title = trim(strip_tags((string) $title));
    return $title !== '' ? $title : $fallback;
  }

  /**
   * Gets the absolute base URL of the site, without language prefix.
   *
   * @return string
   *   The base URL, without trailing slash.
   */
  private function getBaseUrl(): string {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request) {
      return rtrim(Url::fromRoute('<front>', [], ['absolute' => TRUE])->toString(), '/');
    }
    return $request->getSchemeAndHttpHost() . $request->getBasePath();
  }

}
