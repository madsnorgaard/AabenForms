<?php

namespace Drupal\aabenforms_webform\Plugin\WebformElement;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\webform\Plugin\WebformElement\WebformCompositeBase;
use Drupal\webform\WebformSubmissionInterface;

/**
 * Provides an 'address' webform element for Danish addresses.
 *
 * Autocomplete is powered by the Klimadatastyrelsen Adressevælger service via
 * an in-app proxy.
 *
 * @WebformElement(
 *   id = "address",
 *   label = @Translation("Address"),
 *   description = @Translation("Danish address with Adressevælger autocomplete."),
 *   category = @Translation("Danish Elements"),
 *   multiline = TRUE,
 *   composite = TRUE,
 *   states_wrapper = TRUE,
 * )
 */
class AddressElement extends WebformCompositeBase {

  /**
   * {@inheritdoc}
   */
  protected function defineDefaultProperties() {
    return [
      'enable_geolocation' => FALSE,
      'require_valid_address' => TRUE,
    ] + parent::defineDefaultProperties();
  }

  /**
   * {@inheritdoc}
   */
  protected function defineDefaultMultipleProperties() {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  protected function formatHtmlItemValue(array $element, WebformSubmissionInterface $webform_submission, array $options = []) {
    return $this->formatTextItemValue($element, $webform_submission, $options);
  }

  /**
   * {@inheritdoc}
   */
  protected function formatTextItemValue(array $element, WebformSubmissionInterface $webform_submission, array $options = []) {
    $value = $this->getValue($element, $webform_submission, $options);

    if (empty($value)) {
      return [];
    }

    $lines = [];
    if (!empty($value['street'])) {
      $lines[] = $value['street'];
    }
    if (!empty($value['postal_code']) || !empty($value['city'])) {
      $lines[] = trim(($value['postal_code'] ?? '') . ' ' . ($value['city'] ?? ''));
    }

    return array_filter($lines);
  }

  /**
   * {@inheritdoc}
   */
  public function prepare(array &$element, ?WebformSubmissionInterface $webform_submission = NULL) {
    parent::prepare($element, $webform_submission);

    // Attach the Adressevælger widget + integration library.
    $element['#attached']['library'][] = 'aabenforms_webform/address';

    // Point the widget at the in-app proxy; the access token is injected
    // server-side by the proxy, so only a placeholder is exposed to the client.
    $element['#attached']['drupalSettings']['aabenforms_webform']['adressevaelger'] = [
      'proxyUrl' => Url::fromUserInput('/aabenforms/adressevaelger')->toString(),
      'token' => 'proxy',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state) {
    $form = parent::form($form, $form_state);

    $form['element']['enable_geolocation'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable geolocation'),
      '#description' => $this->t('Store X/Y coordinates (ETRS89/UTM32) for mapping.'),
      '#return_value' => TRUE,
    ];

    $form['element']['require_valid_address'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Require valid address'),
      '#description' => $this->t('User must select from autocomplete suggestions (prevents free-text entry).'),
      '#return_value' => TRUE,
    ];

    return $form;
  }

}
