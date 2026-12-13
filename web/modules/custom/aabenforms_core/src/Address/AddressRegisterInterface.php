<?php

declare(strict_types=1);

namespace Drupal\aabenforms_core\Address;

/**
 * Authoritative address lookups against Danmarks Adresseregister (DAR).
 *
 * What a browser sends as an address is a claim. Consumers that act on an
 * address (property lookups, case routing, letters) ask this register and
 * use its answer instead of the submitted text.
 */
interface AddressRegisterInterface {

  /**
   * Looks up an address or access address by its DAR id.
   *
   * @param string $id
   *   A DAR adresse or husnummer id (UUID).
   *
   * @return \Drupal\aabenforms_core\Address\VerifiedAddress|null
   *   The register's record, or NULL when no such address exists.
   *
   * @throws \Drupal\aabenforms_core\Address\AddressRegisterUnavailableException
   *   When the register cannot be asked. Never a reason to accept the id.
   */
  public function lookup(string $id): ?VerifiedAddress;

  /**
   * Resolves free text to one access address.
   *
   * @param string $text
   *   For example "Vestergade 5, 8000 Aarhus C".
   *
   * @return \Drupal\aabenforms_core\Address\VerifiedAddress|null
   *   The access address when the text points at exactly one house number,
   *   NULL when it matches none or several.
   *
   * @throws \Drupal\aabenforms_core\Address\AddressRegisterUnavailableException
   *   When the register cannot be asked.
   */
  public function resolve(string $text): ?VerifiedAddress;

}
