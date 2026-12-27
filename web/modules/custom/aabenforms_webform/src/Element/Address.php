<?php

namespace Drupal\aabenforms_webform\Element;

use Drupal\aabenforms_core\Address\AddressRegisterUnavailableException;
use Drupal\Core\Form\FormStateInterface;
use Drupal\webform\Element\WebformCompositeBase;

/**
 * Provides the form element behind the 'address' webform element.
 *
 * @FormElement("address")
 */
class Address extends WebformCompositeBase {

  /**
   * {@inheritdoc}
   */
  public static function getCompositeElements(array $element) {
    $elements = [];

    // Address search field with autocomplete.
    $elements['search'] = [
      '#type' => 'textfield',
      '#title' => t('Search address'),
      '#placeholder' => t('Start typing street name...'),
      '#attributes' => [
        'class' => ['address-search'],
        'data-address-autocomplete' => 'true',
        'autocomplete' => 'off',
      ],
    ];

    // Street address.
    $elements['street'] = [
      '#type' => 'textfield',
      '#title' => t('Street address'),
      '#required' => !empty($element['#required']),
      '#attributes' => [
        'class' => ['address-street'],
        'readonly' => 'readonly',
      ],
    ];

    // Postal code.
    $elements['postal_code'] = [
      '#type' => 'textfield',
      '#title' => t('Postal code'),
      '#maxlength' => 4,
      '#required' => !empty($element['#required']),
      '#attributes' => [
        'class' => ['address-postal-code'],
        'readonly' => 'readonly',
        'pattern' => '\d{4}',
      ],
    ];

    // City.
    $elements['city'] = [
      '#type' => 'textfield',
      '#title' => t('City'),
      '#required' => !empty($element['#required']),
      '#attributes' => [
        'class' => ['address-city'],
        'readonly' => 'readonly',
      ],
    ];

    // Hidden fields for structured data.
    $elements['address_id'] = [
      '#type' => 'hidden',
      '#attributes' => [
        'class' => ['address-id'],
      ],
    ];

    // Set by server-side verification, never trusted from the browser.
    $elements['husnummer_id'] = [
      '#type' => 'hidden',
    ];

    $elements['kommunekode'] = [
      '#type' => 'hidden',
    ];

    $elements['x_coordinate'] = [
      '#type' => 'hidden',
      '#attributes' => [
        'class' => ['address-x'],
      ],
    ];

    $elements['y_coordinate'] = [
      '#type' => 'hidden',
      '#attributes' => [
        'class' => ['address-y'],
      ],
    ];

    return $elements;
  }

  /**
   * {@inheritdoc}
   */
  public static function validateWebformComposite(&$element, FormStateInterface $form_state, &$complete_form) {
    parent::validateWebformComposite($element, $form_state, $complete_form);

    $value = $element['#value'] ?? [];

    // Skip validation if not required and empty.
    if (empty($element['#required']) && empty($value['street'])) {
      return;
    }

    // Validate required fields.
    $requiredFields = ['street', 'postal_code', 'city'];
    foreach ($requiredFields as $field) {
      if (empty($value[$field])) {
        $form_state->setError($element, t('Please select a valid Danish address from the autocomplete suggestions.'));
        return;
      }
    }

    // Validate postal code format.
    if (!empty($value['postal_code']) && !preg_match('/^\d{4}$/', $value['postal_code'])) {
      $form_state->setError($element, t('Postal code must be 4 digits.'));
    }

    // Validate the address id if require_valid_address is enabled.
    if (($element['#require_valid_address'] ?? TRUE) && empty($value['address_id'])) {
      $form_state->setError($element, t('Please select an address from the autocomplete suggestions.'));
      return;
    }

    // The visible fields are filled by JavaScript from the picker, so they
    // prove nothing. Look the id up and store what the register holds.
    if (!empty($value['address_id'])) {
      try {
        $address = \Drupal::service('aabenforms_core.address_register')->lookup((string) $value['address_id']);
      }
      catch (AddressRegisterUnavailableException $e) {
        if ($element['#require_valid_address'] ?? TRUE) {
          $form_state->setError($element, t('The address could not be verified right now. Please try again shortly.'));
        }
        return;
      }
      if ($address === NULL) {
        $form_state->setError($element, t('The address was not found in the Danish address register. Please select it from the suggestions again.'));
        return;
      }
      $form_state->setValueForElement($element, $address->toCompositeValue() + ['search' => $value['search'] ?? '']);
    }
  }

}
