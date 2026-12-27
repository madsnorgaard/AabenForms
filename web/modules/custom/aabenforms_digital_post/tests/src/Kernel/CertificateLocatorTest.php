<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_digital_post\Kernel;

use Drupal\aabenforms_digital_post\Certificate\CertificateLocatorInterface;
use Drupal\aabenforms_digital_post\Certificate\VendorCertificateLocatorAdapter;
use Drupal\aabenforms_digital_post\Exception\CertificateException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\key\Entity\Key;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the configured source yields a usable certificate or an error.
 */
#[Group('aabenforms_digital_post')]
class CertificateLocatorTest extends KernelTestBase {

  private const PASSPHRASE_VARIABLE = 'AABENFORMS_TEST_CERT_PASSPHRASE';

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
   * The self-signed test certificate, PEM encoded.
   */
  private string $pem = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['aabenforms_digital_post']);

    $privateKey = openssl_pkey_new(['private_key_bits' => 2048]);
    $x509 = openssl_csr_sign(openssl_csr_new(['commonName' => 'aabenforms-test'], $privateKey), NULL, $privateKey, 1);
    openssl_x509_export($x509, $this->pem);
    openssl_pkcs12_export($x509, $pkcs12, $privateKey, 'test-pass');
    $this->createKey('dp_cert', $pkcs12);
    $this->createKey('dp_empty', '');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    putenv(self::PASSPHRASE_VARIABLE);
    parent::tearDown();
  }

  /**
   * A certificate held in the Key module opens with the passphrase variable.
   */
  public function testCertificateFromKey(): void {
    putenv(self::PASSPHRASE_VARIABLE . '=test-pass');
    $locator = $this->locator(['cert_source' => 'key', 'cert_key' => 'dp_cert']);

    $adapter = new VendorCertificateLocatorAdapter($locator->locate());
    $this->assertSame(openssl_x509_fingerprint($this->pem), openssl_x509_fingerprint($adapter->getCertificate()));
    $this->assertSame($this->validTo(), $locator->expiresAt()->getTimestamp());
  }

  /**
   * The expiry of a certificate that cannot be opened is unknown.
   */
  public function testExpiryIsUnknownWithoutThePassphrase(): void {
    $this->assertNull($this->locator(['cert_source' => 'key', 'cert_key' => 'dp_cert'])->expiresAt());
    $this->assertNull($this->locator(['cert_source' => 'key', 'cert_key' => 'no_such_key'])->expiresAt());
  }

  /**
   * The expiry of a PEM file is read; other files and no file have none.
   */
  public function testExpiryOfFile(): void {
    $path = $this->siteDirectory . '/cert.pem';
    file_put_contents($path, $this->pem);
    $this->assertSame($this->validTo(), $this->locator(['cert_path' => $path])->expiresAt()->getTimestamp());

    file_put_contents($path, 'not a certificate');
    $this->assertNull($this->locator(['cert_path' => $path])->expiresAt());
    $this->assertNull($this->locator(['cert_path' => ''])->expiresAt());
  }

  /**
   * An unusable certificate setting stops with an error that names it.
   */
  #[DataProvider('provideUnusableSettings')]
  public function testUnusableSettingsAreRefused(array $settings, string $message): void {
    $this->expectException(CertificateException::class);
    $this->expectExceptionMessage($message);
    $this->locator($settings)->locate();
  }

  /**
   * Data provider for testUnusableSettingsAreRefused().
   */
  public static function provideUnusableSettings(): array {
    return [
      'no key chosen' => [['cert_source' => 'key'], 'cert_key is empty'],
      'missing key' => [['cert_source' => 'key', 'cert_key' => 'no_such_key'], '"no_such_key" does not exist'],
      'empty key' => [['cert_source' => 'key', 'cert_key' => 'dp_empty'], '"dp_empty" is empty'],
      'unknown source' => [['cert_source' => 'vault'], '"vault" is not supported'],
    ];
  }

  /**
   * Applies the settings and returns the locator they select.
   */
  private function locator(array $settings): CertificateLocatorInterface {
    $config = $this->config('aabenforms_digital_post.settings')
      ->set('cert_passphrase_state', self::PASSPHRASE_VARIABLE);
    foreach ($settings as $name => $value) {
      $config->set($name, $value);
    }
    // An unsupported source is not valid configuration, so skip the schema.
    $config->save(TRUE);
    return $this->container->get('aabenforms_digital_post.certificate_locator_factory')->create();
  }

  /**
   * The expiry timestamp of the test certificate.
   */
  private function validTo(): int {
    return openssl_x509_parse($this->pem)['validTo_time_t'];
  }

  /**
   * Stores bytes in a Key entity.
   */
  private function createKey(string $id, string $bytes): void {
    Key::create([
      'id' => $id,
      'label' => $id,
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => base64_encode($bytes), 'base64_encoded' => TRUE],
    ])->save();
  }

}
