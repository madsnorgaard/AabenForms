<?php

namespace Drupal\aabenforms_workflows\Plugin\Action;

use Drupal\aabenforms_core\Address\AddressRegisterInterface;
use Drupal\aabenforms_core\Address\AddressRegisterUnavailableException;
use Drupal\aabenforms_core\Address\VerifiedAddress;
use Drupal\aabenforms_core\Property\PropertyLookupInterface;
use Drupal\aabenforms_core\Property\PropertyLookupUnavailableException;
use Drupal\Core\Action\Attribute\Action;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\eca\Attribute\EcaAction;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms a submitted address in DAR and fetches its parcel and buildings.
 *
 * Reads an address from the submission, either an 'address' composite (DAR
 * id) or free text, confirms it against the address register and then asks
 * Datafordeler for matrikelnummer, ejerlav, BFE number and BBR buildings.
 *
 * Writes two tokens: the result token (array, see PropertyRecord::toArray(),
 * plus the confirmed address under "address") and "<result token>_status":
 * - found: address confirmed and property data fetched.
 * - address_only: address confirmed, property data unavailable.
 * - not_found: the address does not point at one house number in DAR, or
 *   the house number has no parcel.
 * - skipped: the submission holds no address.
 * - error: the address register could not be asked.
 *
 * The action never stops the flow. A caseworker can still handle a building
 * case whose address the registers could not place.
 */
#[Action(
  id: 'aabenforms_property_lookup',
  label: new TranslatableMarkup('Property Lookup (DAR, Matriklen, BBR)'),
  type: 'aabenforms',
)]
#[EcaAction(
  description: new TranslatableMarkup('Confirms the address in the Danish address register and looks up parcel and building data on Datafordeler.'),
  version_introduced: '2.1.0',
)]
class PropertyLookupAction extends AabenFormsActionBase {

  private const STEP = 'Property Lookup';

  /**
   * The address register.
   */
  protected AddressRegisterInterface $addressRegister;

  /**
   * The property lookup.
   */
  protected PropertyLookupInterface $propertyLookup;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->setRegisters(
      $container->get('aabenforms_core.address_register'),
      $container->get('aabenforms_core.property_lookup'),
    );
    return $instance;
  }

  /**
   * Setter injection for the registers, public for unit tests.
   */
  public function setRegisters(AddressRegisterInterface $addressRegister, PropertyLookupInterface $propertyLookup): void {
    $this->addressRegister = $addressRegister;
    $this->propertyLookup = $propertyLookup;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'address_field' => 'property_address',
      'result_token' => 'property_data',
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form['address_field'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Address element key'),
      '#description' => $this->t('The webform element that holds the address: an Address element or a text field.'),
      '#default_value' => $this->configuration['address_field'],
      '#required' => TRUE,
    ];
    $form['result_token'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Result token name'),
      '#description' => $this->t('Token to store the property data in. The status is written to this name with "_status" appended.'),
      '#default_value' => $this->configuration['result_token'],
      '#required' => TRUE,
    ];
    return parent::buildConfigurationForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->configuration['address_field'] = $form_state->getValue('address_field');
    $this->configuration['result_token'] = $form_state->getValue('result_token');
    parent::submitConfigurationForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function execute(): void {
    $submission = $this->getSubmission();
    $value = $submission?->getElementData((string) $this->configuration['address_field']);
    $isComposite = is_array($value);
    $reference = $isComposite ? trim((string) ($value['address_id'] ?? '')) : trim((string) ($value ?? ''));

    if ($reference === '') {
      $this->finish(NULL, 'skipped', 'Skipped - the submission holds no address', 'skipped');
      return;
    }

    try {
      $address = $isComposite ? $this->addressRegister->lookup($reference) : $this->addressRegister->resolve($reference);
    }
    catch (AddressRegisterUnavailableException $e) {
      $this->log('Property lookup: address register unavailable: {message}', ['message' => $e->getMessage()], 'error');
      $this->finish(NULL, 'error', 'The address register is temporarily unavailable', 'failed');
      return;
    }
    if ($address === NULL) {
      $this->finish(NULL, 'not_found', 'The address does not match exactly one house number in Danmarks Adresseregister (DAR). A caseworker must place it.', 'skipped');
      return;
    }

    try {
      $property = $this->propertyLookup->forHusnummer($address->husnummerId);
    }
    catch (PropertyLookupUnavailableException $e) {
      $this->log('Property lookup unavailable: {message}', ['message' => $e->getMessage()], 'warning');
      $this->finish(
        ['address' => $this->addressData($address)],
        'address_only',
        sprintf('Address confirmed in DAR: %s. Parcel and building data (Datafordeler) is not available.', $address->label()),
      );
      return;
    }
    if ($property === NULL) {
      $this->finish(
        ['address' => $this->addressData($address)],
        'not_found',
        sprintf('Address confirmed in DAR: %s. No parcel is registered for it.', $address->label()),
        'skipped',
      );
      return;
    }

    $buildings = $property->buildings === NULL ? 'BBR not available' : count($property->buildings) . ' building(s) in BBR';
    $this->finish(
      $property->toArray() + ['address' => $this->addressData($address)],
      'found',
      $property->demo
        ? sprintf('Address confirmed in DAR: %s. Demo: parcel and building data simulated with test data. Real lookups require a Datafordeler API key.', $address->label())
        : sprintf('Address confirmed in DAR: %s. %s, %s.', $address->label(), $property->label(), $buildings),
    );
  }

  /**
   * The confirmed address as token data.
   *
   * @return array<string, string>
   *   Address parts plus a one-line label.
   */
  protected function addressData(VerifiedAddress $address): array {
    return $address->toCompositeValue() + ['label' => $address->label()];
  }

  /**
   * Writes the tokens and records the step.
   */
  protected function finish(?array $result, string $status, string $description, string $stepStatus = 'completed'): void {
    $resultToken = (string) ($this->configuration['result_token'] ?? '');
    if ($resultToken !== '') {
      $this->setTokenValue($resultToken, $result);
      $this->setTokenValue($resultToken . '_status', $status);
    }
    $this->recordStep(self::STEP, $description, $stepStatus);
  }

}
