<?php

declare(strict_types=1);

namespace Drupal\aabenforms_core\Property;

/**
 * The parcel and buildings behind one access address.
 */
final class PropertyRecord {

  /**
   * Constructs a property record.
   *
   * @param string $husnummerId
   *   DAR husnummer id the lookup started from.
   * @param string $jordstykkeId
   *   Matriklen jordstykke id.
   * @param string $matrikelnummer
   *   For example "53" or "12ab".
   * @param string|null $ejerlavskode
   *   Ejerlav code.
   * @param string|null $ejerlavsnavn
   *   Ejerlav name.
   * @param int|null $bfeNummer
   *   BFE number of the samlet fast ejendom the parcel belongs to.
   * @param int|null $registreretAreal
   *   Registered parcel area in square metres.
   * @param array<int, array<string, mixed>>|null $buildings
   *   BBR buildings, or NULL when BBR could not be read.
   * @param bool $demo
   *   TRUE when the record is synthetic demo data.
   */
  public function __construct(
    public readonly string $husnummerId,
    public readonly string $jordstykkeId,
    public readonly string $matrikelnummer,
    public readonly ?string $ejerlavskode = NULL,
    public readonly ?string $ejerlavsnavn = NULL,
    public readonly ?int $bfeNummer = NULL,
    public readonly ?int $registreretAreal = NULL,
    public readonly ?array $buildings = NULL,
    public readonly bool $demo = FALSE,
  ) {}

  /**
   * One-line form: "Matr.nr. 53, Udenbys Vester Kvarter, København".
   */
  public function label(): string {
    return 'Matr.nr. ' . $this->matrikelnummer . ($this->ejerlavsnavn ? ', ' . $this->ejerlavsnavn : '');
  }

  /**
   * Flat array for ECA tokens and the audit log.
   *
   * @return array<string, mixed>
   *   The record.
   */
  public function toArray(): array {
    return [
      'husnummer_id' => $this->husnummerId,
      'jordstykke_id' => $this->jordstykkeId,
      'matrikelnummer' => $this->matrikelnummer,
      'ejerlavskode' => $this->ejerlavskode,
      'ejerlavsnavn' => $this->ejerlavsnavn,
      'bfe_nummer' => $this->bfeNummer,
      'registreret_areal' => $this->registreretAreal,
      'building_count' => $this->buildings === NULL ? NULL : count($this->buildings),
      'buildings' => $this->buildings,
      'label' => $this->label(),
      'demo' => $this->demo,
    ];
  }

}
