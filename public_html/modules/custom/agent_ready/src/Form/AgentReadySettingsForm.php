<?php

declare(strict_types=1);

namespace Drupal\agent_ready\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configures the Agent Ready module.
 */
final class AgentReadySettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'agent_ready_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['agent_ready.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['organization'] = [
      '#type' => 'details',
      '#title' => $this->t('Organization (JSON-LD)'),
      '#open' => TRUE,
    ];
    $form['organization']['organization_type'] = [
      '#type' => 'select',
      '#title' => $this->t('Schema.org type'),
      '#options' => [
        'Organization' => $this->t('Organization'),
        'LocalBusiness' => $this->t('Local business'),
        'NGO' => $this->t('NGO'),
        'Project' => $this->t('Project'),
      ],
      '#config_target' => 'agent_ready.settings:organization_type',
    ];
    $form['organization']['organization_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Name'),
      '#description' => $this->t('Leave empty to use the site name.'),
      '#config_target' => 'agent_ready.settings:organization_name',
    ];
    $form['organization']['organization_description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#rows' => 3,
      '#config_target' => 'agent_ready.settings:organization_description',
    ];
    $form['organization']['email'] = [
      '#type' => 'email',
      '#title' => $this->t('Contact email'),
      '#config_target' => 'agent_ready.settings:email',
    ];
    $form['organization']['contact_path'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Contact page path'),
      '#config_target' => 'agent_ready.settings:contact_path',
    ];
    $form['organization']['logo_path'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Logo path'),
      '#description' => $this->t('Path relative to the Drupal root, for example %example.', ['%example' => 'themes/taranto_viva/logo.svg']),
      '#config_target' => 'agent_ready.settings:logo_path',
    ];
    $form['organization']['area_served'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Area served'),
      '#config_target' => 'agent_ready.settings:area_served',
    ];
    $form['organization']['founder_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Founder name'),
      '#config_target' => 'agent_ready.settings:founder_name',
    ];
    $form['organization']['founder_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Founder profile URL'),
      '#config_target' => 'agent_ready.settings:founder_url',
    ];
    $form['organization']['same_as'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Profiles (sameAs)'),
      '#description' => $this->t('One URL per line: social networks, directories, Wikidata, GitHub... They let agents confirm these profiles belong to the same entity.'),
      '#config_target' => new ConfigTarget(
        'agent_ready.settings',
        'same_as',
        [static::class, 'linesFromConfig'],
        [static::class, 'linesToConfig'],
      ),
    ];

    $form['features'] = [
      '#type' => 'details',
      '#title' => $this->t('Agent features'),
      '#open' => TRUE,
    ];
    $form['features']['markdown_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Serve Markdown when the request has an "Accept: text/markdown" header'),
      '#config_target' => 'agent_ready.settings:markdown_enabled',
    ];
    $form['features']['link_header_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Advertise llms.txt, the Markdown alternate and the MCP Server Card in HTTP Link headers'),
      '#config_target' => 'agent_ready.settings:link_header_enabled',
    ];
    $form['features']['webmcp_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Register WebMCP tools for in-browser agents'),
      '#config_target' => 'agent_ready.settings:webmcp_enabled',
    ];

    $form['mcp'] = [
      '#type' => 'details',
      '#title' => $this->t('MCP Server Card'),
    ];
    $form['mcp']['mcp_server_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Server name'),
      '#description' => $this->t('Reverse-DNS name with exactly one slash, for example %example.', ['%example' => 'com.example/drupal']),
      '#pattern' => '[a-zA-Z0-9.\-]+/[a-zA-Z0-9._\-]+',
      '#config_target' => 'agent_ready.settings:mcp_server_name',
    ];
    $form['mcp']['mcp_server_version'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Server version'),
      '#config_target' => 'agent_ready.settings:mcp_server_version',
    ];
    $form['mcp']['mcp_endpoint_path'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Endpoint path'),
      '#config_target' => 'agent_ready.settings:mcp_endpoint_path',
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * Converts a config sequence to one item per line.
   *
   * @param array|null $value
   *   The config value.
   *
   * @return string
   *   The form value.
   */
  public static function linesFromConfig(?array $value): string {
    return implode("\n", $value ?? []);
  }

  /**
   * Converts one item per line to a config sequence.
   *
   * @param string|null $value
   *   The form value.
   *
   * @return array
   *   The config value.
   */
  public static function linesToConfig(?string $value): array {
    return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $value))));
  }

}
