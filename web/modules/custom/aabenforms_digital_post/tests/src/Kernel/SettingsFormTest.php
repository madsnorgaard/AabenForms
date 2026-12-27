<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_digital_post\Kernel;

use Drupal\aabenforms_digital_post\Form\SettingsForm;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what the Digital Post settings form accepts and stores.
 */
#[Group('aabenforms_digital_post')]
class SettingsFormTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'key',
    'encrypt',
    'real_aes',
    'domain',
    'aabenforms_core',
    'aabenforms_digital_post',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['aabenforms_digital_post']);
  }

  /**
   * Valid settings are stored, with the CVR reduced to its digits.
   */
  public function testValidSettingsAreStored(): void {
    $values = [
      'test_mode' => 'wiremock',
      'registration_lookup' => 'live',
      'sender_name' => 'Test Kommune',
      'cert_source' => 'file',
      'cert_path' => '/certs/dp.p12',
      'cert_passphrase_state' => 'DP_CERT_PASS',
      'wiremock_url' => 'http://mock.test:8080',
      'live_test_endpoint' => 'https://test.example/kombi',
      'live_endpoint' => 'https://live.example/kombi',
    ];

    $this->assertSame([], $this->submit(['sender_cvr' => '12 34 56 78'] + $values));

    $stored = $this->config(SettingsForm::CONFIG);
    $this->assertSame('12345678', $stored->get('sender_cvr'));
    foreach ($values as $key => $value) {
      $this->assertSame($value, $stored->get($key), $key);
    }
  }

  /**
   * Invalid settings are refused and leave the stored settings unchanged.
   */
  #[DataProvider('provideInvalidSettings')]
  public function testInvalidSettingsAreRefused(array $values, array $expectedErrors): void {
    $before = $this->config(SettingsForm::CONFIG)->getRawData();

    $this->assertSame($expectedErrors, $this->submit($values));

    $this->assertSame($before, $this->config(SettingsForm::CONFIG)->getRawData());
  }

  /**
   * Data provider for testInvalidSettingsAreRefused().
   */
  public static function provideInvalidSettings(): array {
    return [
      'short CVR' => [['sender_cvr' => '1234567'], ['sender_cvr']],
      'long CVR' => [['sender_cvr' => '123456789'], ['sender_cvr']],
      'CVR without digits' => [['sender_cvr' => 'kommune'], ['sender_cvr']],
      'WireMock without a URL' => [['test_mode' => 'wiremock', 'wiremock_url' => ''], ['wiremock_url']],
      'WireMock with a bare host' => [['test_mode' => 'wiremock', 'wiremock_url' => 'wiremock:8080'], ['wiremock_url']],
      'live test' => [['test_mode' => 'live_test', 'cert_path' => __FILE__], ['test_mode']],
      'live without a certificate file' => [
        ['test_mode' => 'live', 'cert_path' => '/no/such.p12'],
        ['test_mode', 'cert_path'],
      ],
      'unknown mode' => [['test_mode' => 'off'], ['test_mode']],
    ];
  }

  /**
   * Only the Digital Post administration permission opens the form.
   */
  public function testRouteAccess(): void {
    $access = $this->container->get('access_manager');
    $route = 'aabenforms_digital_post.settings';
    // The first user is the superuser; use up that id.
    $this->createUser();

    $this->assertFalse($access->checkNamedRoute($route, [], $this->createUser(['send aabenforms digital post'])));
    $this->assertTrue($access->checkNamedRoute($route, [], $this->createUser(['administer aabenforms digital post'])));
  }

  /**
   * Submits the form and returns the names of the elements with errors.
   */
  private function submit(array $values): array {
    $formState = (new FormState())->setValues($values);
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $formState);
    return array_keys($formState->getErrors());
  }

}
