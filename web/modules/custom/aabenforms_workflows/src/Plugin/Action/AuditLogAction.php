<?php

namespace Drupal\aabenforms_workflows\Plugin\Action;

use Drupal\aabenforms_core\Service\AuditLogger;
use Drupal\aabenforms_core\Service\CprAccess;
use Drupal\Core\Action\Attribute\Action;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\eca\Attribute\EcaAction;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * ECA Action: Audit Log Entry.
 */
#[Action(
  id: 'aabenforms_audit_log',
  label: new TranslatableMarkup('Audit Log'),
  type: 'aabenforms',
)]
#[EcaAction(
  description: new TranslatableMarkup('Creates an audit log entry for GDPR compliance.'),
  version_introduced: '2.0.0',
)]
class AuditLogAction extends AabenFormsActionBase {

  /**
   * The audit logger.
   *
   * @var \Drupal\aabenforms_core\Service\AuditLogger
   */
  protected AuditLogger $auditLogger;

  /**
   * The CPR access helper (decrypts CPR stored at rest).
   *
   * @var \Drupal\aabenforms_core\Service\CprAccess
   */
  protected CprAccess $cprAccess;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->auditLogger = $container->get('aabenforms_core.audit_logger');
    $instance->cprAccess = $container->get('aabenforms_core.cpr_access');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'event_type' => 'workflow_action',
      'cpr_token' => 'cpr',
      'message_template' => 'Workflow action executed',
      'additional_data_token' => '',
      'status' => 'success',
      'status_token' => '',
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form['event_type'] = [
      '#type' => 'select',
      '#title' => $this->t('Event type'),
      '#description' => $this->t('Type of audit event.'),
      '#options' => [
        'workflow_action' => $this->t('Workflow Action'),
        'cpr_access' => $this->t('CPR Access'),
        'cvr_access' => $this->t('CVR Access'),
        'data_export' => $this->t('Data Export'),
        'custom' => $this->t('Custom'),
      ],
      '#default_value' => $this->configuration['event_type'],
      '#required' => TRUE,
    ];

    $form['cpr_token'] = [
      '#type' => 'textfield',
      '#title' => $this->t('CPR token name'),
      '#description' => $this->t('Token containing CPR number (for GDPR compliance). Leave empty if not applicable.'),
      '#default_value' => $this->configuration['cpr_token'],
    ];

    $form['message_template'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Message template'),
      '#description' => $this->t('Log message template. Use [token_name] for token replacement.'),
      '#default_value' => $this->configuration['message_template'],
      '#required' => TRUE,
      '#rows' => 3,
    ];

    $form['additional_data_token'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Additional data token'),
      '#description' => $this->t('Optional token containing additional structured data to log.'),
      '#default_value' => $this->configuration['additional_data_token'],
    ];

    $form['status_token'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Status token'),
      '#description' => $this->t('Optional token whose value determines the logged status. A prior step result such as <code>citizen_data_status</code> or <code>citizen_mitid_valid_status</code>. Values like found/verified/match/completed map to success; denied maps to denied; anything else (not_found, failed, error) maps to failure. Leave empty to use the fixed status below.'),
      '#default_value' => $this->configuration['status_token'],
    ];

    $form['status'] = [
      '#type' => 'select',
      '#title' => $this->t('Status'),
      '#description' => $this->t('Status to log when no status token is configured.'),
      '#options' => [
        'success' => $this->t('Success'),
        'failure' => $this->t('Failure'),
        'denied' => $this->t('Denied'),
        'skipped' => $this->t('Skipped'),
      ],
      '#default_value' => $this->configuration['status'],
    ];

    return parent::buildConfigurationForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->configuration['event_type'] = $form_state->getValue('event_type');
    $this->configuration['cpr_token'] = $form_state->getValue('cpr_token');
    $this->configuration['message_template'] = $form_state->getValue('message_template');
    $this->configuration['additional_data_token'] = $form_state->getValue('additional_data_token');
    $this->configuration['status_token'] = $form_state->getValue('status_token');
    $this->configuration['status'] = $form_state->getValue('status');
    parent::submitConfigurationForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function execute(): void {
    try {
      $eventType = $this->configuration['event_type'] ?? 'workflow_action';
      if (empty($eventType)) {
        $eventType = 'workflow_action';
      }

      // Get CPR if specified.
      $cpr = NULL;
      if (!empty($this->configuration['cpr_token'])) {
        $cpr = $this->getTokenValue($this->configuration['cpr_token'], '');
        // Decrypt if stored encrypted at rest before hashing for the audit.
        $cpr = $this->cprAccess->reveal((string) $cpr);
        if ($cpr) {
          $cpr = preg_replace('/[^0-9]/', '', $cpr);
        }
      }

      // Process message template with token replacement.
      $message = $this->configuration['message_template'] ?? 'Workflow action executed';
      $message = $this->replaceTokensInString($message);

      // Get additional data. Read the raw token (mixed) instead of going through
      // getTokenValue(), which coerces to string and silently drops arrays - the
      // exact case the form field 'Additional data token' is meant to handle.
      $additionalData = [];
      if (!empty($this->configuration['additional_data_token'])) {
        $data = $this->tokenService->getTokenData($this->configuration['additional_data_token']);
        if (is_array($data)) {
          $additionalData = $data;
        }
      }

      // Derive the status from the real outcome of a prior step rather than
      // always recording success. This is what keeps the audit trail honest.
      $status = $this->resolveStatus();

      // Create audit log entry.
      if ($cpr && $eventType === 'cpr_access') {
        $this->auditLogger->log(
          'cpr_access',
          $cpr,
          'workflow_action',
          $status,
          array_merge(['message' => $message], $additionalData)
        );
      }
      else {
        $this->auditLogger->log(
          $eventType,
          $cpr ?: 'system',
          $message,
          $status,
          array_merge(['action_id' => $this->getPluginId()], $additionalData)
        );
      }

      $this->log('Audit log entry created: {type} ({status})', [
        'type' => $eventType,
        'status' => $status,
      ]);
      $this->recordStep('GDPR Audit Trail', 'Audit log entry created for regulatory compliance');

    }
    catch (\Exception $e) {
      $this->handleError($e, 'Creating audit log entry');
    }
  }

  /**
   * Resolves the status to log.
   *
   * When a status token is configured, the real outcome of the prior step is
   * read and normalised; otherwise the configured fixed status is used. This
   * stops the audit log from recording success for a step that failed or was
   * never verified.
   *
   * @return string
   *   One of 'success', 'failure', 'denied' or 'skipped'.
   */
  protected function resolveStatus(): string {
    $statusToken = (string) ($this->configuration['status_token'] ?? '');
    if ($statusToken !== '') {
      $raw = $this->getTokenValue($statusToken, '');
      if ($raw !== '') {
        return $this->normalizeStatus($raw);
      }
    }
    $fixed = (string) ($this->configuration['status'] ?? 'success');
    return $fixed !== '' ? $this->normalizeStatus($fixed) : 'success';
  }

  /**
   * Maps a raw status marker to the audit-log vocabulary.
   *
   * @param string $raw
   *   The raw status from a result token or config (for example 'found',
   *   'verified', 'match', 'not_found', 'failed', 'denied').
   *
   * @return string
   *   One of 'success', 'failure', 'denied' or 'skipped'.
   */
  protected function normalizeStatus(string $raw): string {
    $value = strtolower(trim($raw));
    if (in_array($value, ['success', 'completed', 'found', 'verified', 'match', 'true', '1', 'ok'], TRUE)) {
      return 'success';
    }
    if ($value === 'denied') {
      return 'denied';
    }
    if ($value === 'skipped') {
      return 'skipped';
    }
    return 'failure';
  }

  /**
   * Replaces tokens in a string.
   *
   * @param string $string
   *   The string with tokens.
   *
   * @return string
   *   String with tokens replaced.
   */
  protected function replaceTokensInString(string $string): string {
    // Simple token replacement: [token_name] -> value.
    preg_match_all('/\[([^\]]+)\]/', $string, $matches);

    foreach ($matches[1] as $tokenName) {
      $value = $this->getTokenValue($tokenName, '[' . $tokenName . ']');
      if (!is_string($value) && !is_numeric($value)) {
        $value = is_array($value) ? json_encode($value) : (string) $value;
      }
      $string = str_replace('[' . $tokenName . ']', $value, $string);
    }

    return $string;
  }

}
