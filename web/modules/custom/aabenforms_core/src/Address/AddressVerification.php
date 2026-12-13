<?php

declare(strict_types=1);

namespace Drupal\aabenforms_core\Address;

/**
 * Outcome of verifying the address elements of one submission.
 */
final class AddressVerification {

  /**
   * Constructs the outcome.
   *
   * @param array $data
   *   The submission data with every verified address replaced by the
   *   register's own values.
   * @param array<string, string> $errors
   *   Citizen-facing messages keyed by element key.
   * @param bool $unavailable
   *   TRUE when an address that must be verified could not be checked.
   */
  public function __construct(
    public readonly array $data,
    public readonly array $errors = [],
    public readonly bool $unavailable = FALSE,
  ) {}

  /**
   * Whether the submission may proceed with $data.
   */
  public function passed(): bool {
    return !$this->errors && !$this->unavailable;
  }

}
