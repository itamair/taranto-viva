<?php

declare(strict_types=1);

namespace Drupal\agent_ready\Hook;

use Drupal\agent_ready\JsonLdBuilder;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Markup;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations for the Agent Ready module.
 */
final class AgentReadyHooks {

  use StringTranslationTrait;

  /**
   * Constructs an AgentReadyHooks object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\agent_ready\JsonLdBuilder $jsonLdBuilder
   *   The JSON-LD builder.
   * @param \Drupal\Core\Routing\AdminContext $adminContext
   *   The admin context.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly JsonLdBuilder $jsonLdBuilder,
    #[Autowire(service: 'router.admin_context')]
    private readonly AdminContext $adminContext,
  ) {}

  /**
   * Implements hook_page_attachments().
   *
   * Adds the schema.org JSON-LD graph and the WebMCP tools to front-end pages.
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $cacheability = CacheableMetadata::createFromRenderArray($attachments)
      ->addCacheContexts(['route']);
    if ($this->adminContext->isAdminRoute()) {
      $cacheability->applyTo($attachments);
      return;
    }

    $json_ld = $this->jsonLdBuilder->build($cacheability);
    $attachments['#attached']['html_head'][] = [
      [
        '#type' => 'html_tag',
        '#tag' => 'script',
        '#attributes' => ['type' => 'application/ld+json'],
        // JSON_HEX_TAG keeps "</script>" sequences in content from closing the
        // element early.
        '#value' => Markup::create(json_encode($json_ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)),
      ],
      'agent_ready_json_ld',
    ];

    $config = $this->configFactory->get('agent_ready.settings');
    if ($config->get('webmcp_enabled')) {
      $attachments['#attached']['library'][] = 'agent_ready/webmcp';
      $attachments['#attached']['drupalSettings']['agentReady'] = [
        'searchPath' => $config->get('search_path'),
        'placesEndpoint' => '/taranto_viva_geoplaces_geojson',
      ];
    }
    $cacheability->applyTo($attachments);
  }

  /**
   * Implements hook_form_FORM_ID_alter() for search_block_form.
   *
   * Annotates the site search form as a declarative WebMCP tool.
   */
  #[Hook('form_search_block_form_alter')]
  public function searchBlockFormAlter(array &$form, FormStateInterface $form_state): void {
    if (!$this->configFactory->get('agent_ready.settings')->get('webmcp_enabled')) {
      return;
    }
    $form['#attributes']['toolname'] = 'search_site_form';
    $form['#attributes']['tooldescription'] = (string) $this->t('Full-text search of Taranto-Viva.com content (places, images, events, reports and pages). Submits the keywords and shows the result page.');
    if (isset($form['keys'])) {
      $form['keys']['#attributes']['toolparamdescription'] = (string) $this->t('Keywords or phrase to search for.');
    }
  }

}
