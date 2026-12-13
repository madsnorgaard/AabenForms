<?php

declare(strict_types=1);

namespace Drupal\aabenforms_core\Address;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Verifies the 'address' elements of a submission against the register.
 *
 * The citizen frontend saves submissions through the API without running the
 * Drupal form, so element validators never see them. This is the check both
 * paths share: the DAR id the browser sent is looked up, and the street,
 * postcode, city and coordinates stored are the register's, not the
 * browser's.
 */
class SubmissionAddressVerifier {

  public const MESSAGE_SELECT = 'Vælg en adresse fra listen.';

  public const MESSAGE_UNKNOWN = 'Vi kan ikke finde adressen i Danmarks Adresseregister. Vælg adressen fra listen igen.';

  private const FLAT_SUFFIXES = ['_street', '_postal_code', '_city', '_id'];

  /**
   * The logger channel.
   */
  protected LoggerInterface $logger;

  public function __construct(
    protected AddressRegisterInterface $register,
    LoggerChannelFactoryInterface $loggerFactory,
  ) {
    $this->logger = $loggerFactory->get('aabenforms_core');
  }

  /**
   * Verifies every address element present in the form.
   *
   * Accepts both shapes a client may send for element "key": the composite
   * (data[key][address_id]) and the frontend's flat keys (data[key_id],
   * data[key_street], ...). A verified address is stored as the composite and
   * the flat keys are dropped.
   *
   * @param array $elements
   *   The webform's flattened, decoded elements keyed by element key.
   * @param array $data
   *   The submitted values.
   */
  public function verify(array $elements, array $data): AddressVerification {
    $errors = [];
    $unavailable = FALSE;

    foreach ($elements as $key => $element) {
      if (!is_array($element) || ($element['#type'] ?? '') !== 'address') {
        continue;
      }
      $key = (string) $key;
      $strict = (bool) ($element['#require_valid_address'] ?? TRUE);
      $submitted = $this->submittedValue($key, $data);

      if ($submitted['address_id'] === '') {
        if (!empty($element['#required']) || ($strict && $submitted['street'] !== '')) {
          $errors[$key] = self::MESSAGE_SELECT;
        }
        elseif ($submitted['street'] !== '') {
          $data = $this->store($key, $submitted, $data);
        }
        else {
          $data = $this->store($key, NULL, $data);
        }
        continue;
      }

      try {
        $address = $this->register->lookup($submitted['address_id']);
      }
      catch (AddressRegisterUnavailableException $e) {
        $this->logger->error('Address register unavailable while verifying @key: @message', [
          '@key' => $key,
          '@message' => $e->getMessage(),
        ]);
        if ($strict) {
          $unavailable = TRUE;
        }
        else {
          $submitted['address_id'] = '';
          $data = $this->store($key, $submitted, $data);
        }
        continue;
      }

      if ($address === NULL) {
        $errors[$key] = self::MESSAGE_UNKNOWN;
        continue;
      }
      $data = $this->store($key, $address->toCompositeValue(), $data);
    }

    return new AddressVerification($data, $errors, $unavailable);
  }

  /**
   * Reads what the client sent for one address element.
   *
   * @return array{street: string, postal_code: string, city: string, address_id: string}
   *   The submitted parts, empty strings when absent.
   */
  protected function submittedValue(string $key, array $data): array {
    $composite = is_array($data[$key] ?? NULL) ? $data[$key] : [];
    $read = static function (string $part, string $flat) use ($composite, $data, $key): string {
      $value = $composite[$part] ?? $data[$key . $flat] ?? '';
      return is_scalar($value) ? trim((string) $value) : '';
    };
    return [
      'street' => $read('street', '_street'),
      'postal_code' => $read('postal_code', '_postal_code'),
      'city' => $read('city', '_city'),
      'address_id' => $read('address_id', '_id'),
    ];
  }

  /**
   * Writes the composite for one element and drops the flat keys.
   */
  protected function store(string $key, ?array $value, array $data): array {
    foreach (self::FLAT_SUFFIXES as $suffix) {
      unset($data[$key . $suffix]);
    }
    if ($value === NULL) {
      unset($data[$key]);
    }
    else {
      $data[$key] = $value;
    }
    return $data;
  }

}
