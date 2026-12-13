<?php

declare(strict_types=1);

namespace Drupal\aabenforms_core\Address;

use Drupal\Core\Site\Settings;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Address register backed by Klimadatastyrelsen's Adressevælger service.
 *
 * Adressevælger is the DAWA replacement and serves DAR records. It uses the
 * same settings as the autocomplete proxy.
 *
 * The by-id endpoints answer 404 for roughly one in six requests for ids
 * that exist (measured 13 December 2026), and the service's cache keeps such
 * a 404 for a day. A single 404 is therefore not evidence that an address
 * does not exist: the lookup repeats with a cache-busting parameter and only
 * reports "no such address" when every attempt says so.
 */
class AdressevaelgerRegister implements AddressRegisterInterface {

  public const LOOKUP_ATTEMPTS = 4;

  private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

  private const MAX_SEARCH_LENGTH = 73;

  public function __construct(protected ClientInterface $httpClient) {}

  /**
   * {@inheritdoc}
   */
  public function lookup(string $id): ?VerifiedAddress {
    $id = strtolower(trim($id));
    if (!preg_match(self::UUID, $id)) {
      return NULL;
    }
    foreach (['adresser', 'husnumre'] as $type) {
      $record = $this->getById($type, $id);
      if ($record !== NULL) {
        return VerifiedAddress::fromRecord($record);
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function resolve(string $text): ?VerifiedAddress {
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    if ($text === '' || mb_strlen($text) > self::MAX_SEARCH_LENGTH) {
      return NULL;
    }

    [$status, $body] = $this->get('adresser/soeg', ['tekst' => $text, 'maksimum' => 10]);
    if ($status !== 200 || !is_array($body) || ($body['status'] ?? '') !== 'ok') {
      throw new AddressRegisterUnavailableException(sprintf('Address search answered %d.', $status));
    }

    $houses = [];
    foreach ($body['fund'] ?? [] as $hit) {
      if (($hit['type'] ?? '') === 'adresse' && !empty($hit['husnummerId'])) {
        $houses[strtolower((string) $hit['husnummerId'])] = TRUE;
      }
    }
    if (count($houses) !== 1) {
      return NULL;
    }

    $record = $this->getById('husnumre', (string) array_key_first($houses));
    return $record === NULL ? NULL : VerifiedAddress::fromRecord($record);
  }

  /**
   * Fetches one record, repeating past the service's sporadic 404.
   *
   * @return array|null
   *   The decoded record, or NULL when every attempt answered 404.
   */
  protected function getById(string $type, string $id): ?array {
    for ($attempt = 0; $attempt < self::LOOKUP_ATTEMPTS; $attempt++) {
      $query = $attempt === 0 ? [] : ['nocache' => bin2hex(random_bytes(6))];
      [$status, $body] = $this->get($type . '/' . $id, $query);
      if ($status === 404) {
        continue;
      }
      if ($status !== 200 || !is_array($body) || ($body['status'] ?? '') !== 'ok') {
        throw new AddressRegisterUnavailableException(sprintf('Address lookup answered %d.', $status));
      }
      return $body;
    }
    return NULL;
  }

  /**
   * Sends one GET to the service.
   *
   * @return array{0: int, 1: mixed}
   *   Status code and decoded JSON body (NULL when the body is not JSON).
   */
  protected function get(string $path, array $query): array {
    $base = rtrim((string) Settings::get('aabenforms_adressevaelger_api_url', 'https://adressevaelger.dk'), '/');
    $query['token'] = (string) Settings::get('aabenforms_adressevaelger_token', 'aabenforms-adr-2026');
    try {
      $response = $this->httpClient->request('GET', $base . '/' . $path, [
        'query' => $query,
        'timeout' => 4,
        'connect_timeout' => 2,
        'http_errors' => FALSE,
      ]);
    }
    catch (GuzzleException $e) {
      throw new AddressRegisterUnavailableException('Address register unreachable.', 0, $e);
    }
    return [$response->getStatusCode(), json_decode((string) $response->getBody(), TRUE)];
  }

}
