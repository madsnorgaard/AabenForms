<?php

declare(strict_types=1);

namespace Drupal\aabenforms_core\Address;

/**
 * An address as Danmarks Adresseregister (DAR) holds it.
 *
 * Built only from a register answer, never from submitted text, so every
 * field is the register's own value.
 */
final class VerifiedAddress {

  public function __construct(
    public readonly string $id,
    public readonly string $husnummerId,
    public readonly string $street,
    public readonly string $postalCode,
    public readonly string $city,
    public readonly string $kommunekode,
    public readonly ?float $x,
    public readonly ?float $y,
  ) {}

  /**
   * Builds the address from an Adressevælger by-id record.
   *
   * @param array $record
   *   Either {adresse: {..., husnummer: {...}}} or {husnummer: {...}}.
   *
   * @return self|null
   *   The address, or NULL when the record lacks an id, street or postcode.
   */
  public static function fromRecord(array $record): ?self {
    $adresse = is_array($record['adresse'] ?? NULL) ? $record['adresse'] : [];
    $hus = $record['husnummer'] ?? $adresse['husnummer'] ?? NULL;
    if (!is_array($hus)) {
      return NULL;
    }

    $husnummerId = (string) ($hus['id_lokalid'] ?? '');
    $id = (string) ($adresse['id_lokalid'] ?? $husnummerId);
    $postalCode = (string) ($hus['postnummer']['postnr'] ?? '');
    $street = trim(($hus['vejnavn'] ?? '') . ' ' . ($hus['husnummertekst'] ?? ''));
    if ($id === '' || $husnummerId === '' || $street === '' || $postalCode === '') {
      return NULL;
    }

    $etage = trim((string) ($adresse['etagebetegnelse'] ?? ''));
    $doer = trim((string) ($adresse['doerbetegnelse'] ?? ''));
    if ($etage !== '') {
      $street .= ', ' . $etage . '.';
    }
    if ($doer !== '') {
      $street .= ($etage !== '' ? ' ' : ', ') . $doer;
    }

    $koord = $hus['adgangspunkt']['koordinater'] ?? [];
    $hasPoint = is_numeric($koord['x'] ?? NULL) && is_numeric($koord['y'] ?? NULL);

    return new self(
      $id,
      $husnummerId,
      $street,
      $postalCode,
      (string) ($hus['postnummer']['navn'] ?? ''),
      (string) ($hus['navngivenvejkommunedel']['kommune'] ?? ''),
      $hasPoint ? (float) $koord['x'] : NULL,
      $hasPoint ? (float) $koord['y'] : NULL,
    );
  }

  /**
   * One-line form: "Rådhuspladsen 1, 1550 København V".
   */
  public function label(): string {
    return $this->street . ', ' . trim($this->postalCode . ' ' . $this->city);
  }

  /**
   * The value of an 'address' composite webform element.
   *
   * @return array<string, string>
   *   Composite sub-element values.
   */
  public function toCompositeValue(): array {
    return [
      'street' => $this->street,
      'postal_code' => $this->postalCode,
      'city' => $this->city,
      'address_id' => $this->id,
      'husnummer_id' => $this->husnummerId,
      'kommunekode' => $this->kommunekode,
      'x_coordinate' => $this->x === NULL ? '' : (string) $this->x,
      'y_coordinate' => $this->y === NULL ? '' : (string) $this->y,
    ];
  }

}
