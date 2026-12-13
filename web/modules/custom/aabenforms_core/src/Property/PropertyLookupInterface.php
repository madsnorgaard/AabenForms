<?php

declare(strict_types=1);

namespace Drupal\aabenforms_core\Property;

/**
 * Parcel (Matriklen) and building (BBR) data for an access address.
 */
interface PropertyLookupInterface {

  /**
   * Looks up the property behind a DAR house number.
   *
   * @param string $husnummerId
   *   A DAR husnummer id that has been verified against the address
   *   register.
   *
   * @return \Drupal\aabenforms_core\Property\PropertyRecord|null
   *   The property, or NULL when the house number has no parcel.
   *
   * @throws \Drupal\aabenforms_core\Property\PropertyLookupUnavailableException
   *   When the registers cannot be asked.
   */
  public function forHusnummer(string $husnummerId): ?PropertyRecord;

}
