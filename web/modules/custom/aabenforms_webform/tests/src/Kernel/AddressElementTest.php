<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_webform\Kernel;

use Drupal\aabenforms_core\Address\AddressRegisterInterface;
use Drupal\aabenforms_core\Address\AddressRegisterUnavailableException;
use Drupal\aabenforms_core\Address\VerifiedAddress;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the address element on Drupal-rendered webforms.
 */
#[Group('aabenforms_webform')]
class AddressElementTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'path',
    'path_alias',
    'field',
    'key',
    'encrypt',
    'domain',
    'webform',
    'aabenforms_core',
    'aabenforms_webform',
  ];

  protected const ADDRESS_ID = '70865c44-d570-44e7-a6f5-6f7c90add725';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installEntitySchema('path_alias');
    $this->installSchema('webform', ['webform']);
    $this->installConfig(['system', 'webform']);

    $register = $this->createStub(AddressRegisterInterface::class);
    $register->method('lookup')->willReturnCallback(static fn (string $id): ?VerifiedAddress => match ($id) {
      self::ADDRESS_ID => new VerifiedAddress($id, 'husnummer', 'Rådhuspladsen 1', '1550', 'København V', '0101', 1.0, 2.0),
      'outage' => throw new AddressRegisterUnavailableException('down'),
      default => NULL,
    });
    $this->container->set('aabenforms_core.address_register', $register);
  }

  /**
   * Submits an address through the form's own validation.
   *
   * @return \Drupal\webform\WebformSubmissionInterface|string[]
   *   The saved submission, or the error messages.
   */
  protected function submitAddress(array $address, array $properties = []): mixed {
    Webform::create(['id' => 'flytning', 'title' => 'Flytning'])
      ->setElements(['home' => ['#type' => 'address', '#title' => 'Adresse'] + $properties])
      ->save();
    // WebformSubmissionForm::submitFormValues() saves the values as sent, not
    // as validated, so the form is submitted here.
    $form = $this->container->get('entity_type.manager')->getFormObject('webform_submission', 'api');
    $form->setEntity(WebformSubmission::create(['webform_id' => 'flytning', 'data' => ['home' => $address]]));
    $form_state = (new FormState())->setTriggeringElement(['#parents' => []]);
    $this->container->get('form_builder')->submitForm($form, $form_state);
    if ($errors = $form_state->getErrors()) {
      return array_map('strval', array_values($errors));
    }
    $form->getEntity()->save();
    return $form->getEntity();
  }

  /**
   * The register's address is stored, not the one the browser sent.
   */
  public function testRegisterAddressIsStoredAndShown(): void {
    $submission = $this->submitAddress([
      'street' => 'Forfalsket 1',
      'postal_code' => '9999',
      'city' => 'Ingensteder',
      'address_id' => self::ADDRESS_ID,
    ]);

    $this->assertInstanceOf(WebformSubmission::class, $submission);
    $value = WebformSubmission::load($submission->id())->getElementData('home');
    $this->assertSame('Rådhuspladsen 1', $value['street']);
    $this->assertSame('1550', $value['postal_code']);
    $this->assertSame('København V', $value['city']);

    $element = $submission->getWebform()->getElement('home');
    $plugin = $this->container->get('plugin.manager.webform.element')->getElementInstance($element);
    $this->assertSame("Rådhuspladsen 1\n1550 København V", (string) $plugin->formatText($element, $submission));
    $html = $plugin->formatHtml($element, $submission);
    $this->assertStringContainsString('1550 København V', (string) $this->container->get('renderer')->renderInIsolation($html));
    $options = $this->container->get('webform_submission.exporter')->getDefaultExportOptions();
    $this->assertContains('Rådhuspladsen 1', $plugin->buildExportRecord($element, $submission, $options));
  }

  /**
   * An address the register cannot confirm is refused.
   */
  #[DataProvider('refusedAddresses')]
  public function testUnconfirmedAddressIsRefused(array $address, array $properties, string $message): void {
    $errors = $this->submitAddress($address, $properties);
    $this->assertIsArray($errors);
    $this->assertStringContainsString($message, implode(' ', $errors));
    $this->assertSame([], WebformSubmission::loadMultiple());
  }

  /**
   * Addresses that must not be saved.
   */
  public static function refusedAddresses(): array {
    $typed = ['street' => 'Forfalsket 1', 'postal_code' => '1550', 'city' => 'København V'];
    return [
      'typed by hand' => [$typed, [], 'select an address from the autocomplete'],
      'unknown id' => [$typed + ['address_id' => 'unknown'], [], 'was not found'],
      'register down' => [$typed + ['address_id' => 'outage'], [], 'could not be verified right now'],
      'required but empty' => [[], ['#required' => TRUE], 'required'],
    ];
  }

  /**
   * An optional address may be left empty.
   */
  public function testOptionalAddressMayBeEmpty(): void {
    $this->assertInstanceOf(WebformSubmission::class, $this->submitAddress([]));
  }

  /**
   * The form renders with the fields the address picker fills in.
   */
  public function testFormRendersThePickerFields(): void {
    $webform = Webform::create(['id' => 'flytning', 'title' => 'Flytning'])
      ->setElements(['home' => ['#type' => 'address', '#title' => 'Adresse']]);
    $webform->save();
    $build = $webform->getSubmissionForm();
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    foreach (['address-search', 'address-street', 'address-postal-code', 'address-city', 'address-id'] as $class) {
      $this->assertStringContainsString($class, $html);
    }
  }

}
