<?php

namespace Drupal\Tests\aabenforms_core\Kernel;

use Drupal\encrypt\Entity\EncryptionProfile;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests EncryptionService with a real AES-256 profile and a throwaway key.
 */
#[Group('aabenforms_core')]
#[Group('integration')]
class EncryptionServiceIntegrationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'node',
    'domain',
    'key',
    'encrypt',
    'real_aes',
    'aabenforms_core',
  ];

  /**
   * The encryption service.
   *
   * @var \Drupal\aabenforms_core\Service\EncryptionService
   */
  protected $encryptionService;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('domain');
    $this->installEntitySchema('key');
    $this->installConfig(['system', 'domain', 'key', 'encrypt', 'aabenforms_core']);

    $this->createProfile('aabenforms_aes256');
    $this->encryptionService = $this->container->get('aabenforms_core.encryption_service');
  }

  /**
   * Creates an encryption profile with its own random key.
   */
  protected function createProfile(string $id): void {
    Key::create([
      'id' => $id . '_key',
      'label' => 'Test key',
      'key_type' => 'encryption',
      'key_type_settings' => ['key_size' => '256'],
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => base64_encode(random_bytes(32)), 'base64_encoded' => TRUE],
      'key_input' => 'none',
    ])->save();
    EncryptionProfile::create([
      'id' => $id,
      'label' => 'Test profile',
      'encryption_method' => 'real_aes',
      'encryption_key' => $id . '_key',
    ])->save();
  }

  /**
   * A CPR survives the round trip and is not readable in the ciphertext.
   */
  public function testCprEncryptionDecryptionCycle(): void {
    $cpr = '0101701234';

    $encrypted = $this->encryptionService->encryptCpr($cpr);

    $this->assertStringNotContainsString($cpr, $encrypted);
    $this->assertStringNotContainsString($cpr, (string) base64_decode($encrypted));
    $this->assertSame($cpr, $this->encryptionService->decryptCpr($encrypted));
  }

  /**
   * Free text, Danish letters and the empty string survive the round trip.
   */
  public function testGenericDataEncryption(): void {
    foreach (['Følsomme oplysninger: æøå', ''] as $plaintext) {
      $encrypted = $this->encryptionService->encrypt($plaintext);

      $this->assertNotSame($plaintext, $encrypted);
      $this->assertSame($plaintext, $this->encryptionService->decrypt($encrypted));
    }
  }

  /**
   * Anything but ten digits is refused before it reaches the cipher.
   */
  public function testInvalidCprFormat(): void {
    foreach (['12345', '010170-1234', '01017012345', ''] as $invalid) {
      try {
        $this->encryptionService->encryptCpr($invalid);
        $this->fail("'$invalid' was accepted as a CPR");
      }
      catch (\InvalidArgumentException $e) {
        $this->assertStringContainsString('Invalid CPR number format', $e->getMessage());
      }
    }
  }

  /**
   * A missing profile throws instead of returning the input unchanged.
   */
  public function testInvalidEncryptionProfile(): void {
    foreach (['encrypt', 'decrypt'] as $method) {
      try {
        $this->encryptionService->$method('test data', 'non_existent_profile');
        $this->fail("$method() ran without a profile");
      }
      catch (\RuntimeException $e) {
        $this->assertStringContainsString("'non_existent_profile' not found", $e->getMessage());
      }
    }
  }

  /**
   * Equal CPRs give different ciphertexts, so rows cannot be correlated.
   */
  public function testMultipleCprEncryption(): void {
    $cprs = ['0101701234', '0202705678', '0101701234'];

    $encrypted = array_map($this->encryptionService->encryptCpr(...), $cprs);

    $this->assertCount(3, array_unique($encrypted));
    $this->assertSame($cprs, array_map($this->encryptionService->decryptCpr(...), $encrypted));
  }

  /**
   * Another key or an altered ciphertext fails; it never yields a value.
   */
  public function testWrongKeyAndTamperedCiphertextAreRefused(): void {
    $this->createProfile('other_tenant');
    $encrypted = $this->encryptionService->encryptCpr('0101701234');
    $tampered = $encrypted;
    $tampered[-1] = $tampered[-1] === '0' ? '1' : '0';

    foreach ([[$encrypted, 'other_tenant'], [$tampered, NULL]] as [$ciphertext, $profile]) {
      try {
        $this->encryptionService->decrypt($ciphertext, $profile);
        $this->fail('Decryption succeeded with the wrong key or altered data.');
      }
      catch (\RuntimeException $e) {
        $this->assertStringStartsWith('Failed to decrypt data', $e->getMessage());
      }
    }
  }

}
