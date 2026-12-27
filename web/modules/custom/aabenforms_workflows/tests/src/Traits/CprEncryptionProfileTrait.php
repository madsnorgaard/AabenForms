<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Traits;

use Drupal\encrypt\Entity\EncryptionProfile;
use Drupal\key\Entity\Key;

/**
 * Creates the key and profile that CPR encryption at rest needs.
 */
trait CprEncryptionProfileTrait {

  /**
   * Creates a throwaway key and the default CPR encryption profile.
   */
  protected function createCprEncryptionProfile(): void {
    Key::create([
      'id' => 'aabenforms_cpr_test',
      'label' => 'CPR test key',
      'key_type' => 'encryption',
      'key_type_settings' => ['key_size' => '256'],
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => base64_encode(random_bytes(32)), 'base64_encoded' => TRUE],
      'key_input' => 'none',
    ])->save();
    EncryptionProfile::create([
      'id' => 'aabenforms_aes256',
      'label' => 'AES 256',
      'encryption_method' => 'real_aes',
      'encryption_key' => 'aabenforms_cpr_test',
    ])->save();
  }

}
