<?php

declare(strict_types=1);

namespace Drupal\aabenforms_core\Property;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Site\Settings;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Client for the Datafordeler GraphQL endpoint (fleksibel opslagslogik).
 *
 * Datafordeler's REST services for DAR, Matriklen and BBR close on
 * 15 January 2027, so this talks to the entity-based GraphQL service only.
 * Every query is bitemporal: virkningstid and registreringstid are required
 * and are set to "now", which returns the currently valid registration.
 *
 * The API key travels in the query string. Guzzle puts the full URL in its
 * exception messages, so transport errors are rethrown without the original
 * exception to keep the key out of logs.
 */
class DatafordelerClient {

  public const DEFAULT_URL = 'https://graphql.datafordeler.dk/flexible/v1';

  private const SAFE_VALUE = '/^[A-Za-z0-9-]{1,64}$/';

  public function __construct(
    protected ClientInterface $httpClient,
    protected TimeInterface $time,
  ) {}

  /**
   * Whether an API key is configured.
   */
  public function isConfigured(): bool {
    return $this->apiKey() !== '';
  }

  /**
   * Fetches the nodes of one entity matching one equality filter.
   *
   * @param string $entity
   *   The GraphQL entity, for example "DAR_Husnummer".
   * @param string $filterField
   *   The field to filter on, for example "id_lokalId".
   * @param string $filterValue
   *   The value to match. Limited to letters, digits and hyphens (ids), so
   *   it cannot alter the query.
   * @param string[] $fields
   *   The scalar fields to select.
   * @param int $first
   *   Page size.
   *
   * @return array<int, array<string, mixed>>
   *   The matching nodes.
   *
   * @throws \Drupal\aabenforms_core\Property\DatafordelerException
   */
  public function nodes(string $entity, string $filterField, string $filterValue, array $fields, int $first = 1): array {
    foreach ([$entity, $filterField, ...$fields] as $name) {
      if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
        throw new DatafordelerException('Invalid GraphQL name.');
      }
    }
    if (!preg_match(self::SAFE_VALUE, $filterValue)) {
      throw new DatafordelerException('Invalid filter value.');
    }

    $now = gmdate('Y-m-d\TH:i:s\Z', $this->time->getCurrentTime());
    $query = sprintf(
      '{ %s(first: %d, virkningstid: "%s", registreringstid: "%s", where: { %s: { eq: "%s" } }) { nodes { %s } } }',
      $entity,
      max(1, $first),
      $now,
      $now,
      $filterField,
      $filterValue,
      implode(' ', $fields),
    );

    $data = $this->post($query);
    $nodes = $data[$entity]['nodes'] ?? NULL;
    if (!is_array($nodes)) {
      throw new DatafordelerException(sprintf('%s: response has no nodes.', $entity));
    }
    return array_values(array_filter($nodes, 'is_array'));
  }

  /**
   * Posts a query and returns its "data" member.
   *
   * @throws \Drupal\aabenforms_core\Property\DatafordelerException
   */
  protected function post(string $query): array {
    $key = $this->apiKey();
    if ($key === '') {
      throw new DatafordelerException('No Datafordeler API key configured.');
    }
    $url = rtrim((string) Settings::get('aabenforms_datafordeler_graphql_url', self::DEFAULT_URL), '/');

    try {
      $response = $this->httpClient->request('POST', $url, [
        'query' => ['apikey' => $key],
        'json' => ['query' => $query],
        'timeout' => 6,
        'connect_timeout' => 3,
        'http_errors' => FALSE,
      ]);
    }
    catch (GuzzleException $e) {
      throw new DatafordelerException('Datafordeler unreachable (' . get_class($e) . ').');
    }

    $status = $response->getStatusCode();
    $body = json_decode((string) $response->getBody(), TRUE);
    if (is_array($body) && !empty($body['errors'])) {
      $first = $body['errors'][0]['message'] ?? 'unknown error';
      throw new DatafordelerException('Datafordeler GraphQL error: ' . (is_string($first) ? $first : 'unknown error'));
    }
    if ($status !== 200 || !is_array($body) || !is_array($body['data'] ?? NULL)) {
      throw new DatafordelerException(sprintf('Datafordeler answered %d.', $status));
    }
    return $body['data'];
  }

  /**
   * The configured API key, or an empty string.
   */
  protected function apiKey(): string {
    return trim((string) Settings::get('aabenforms_datafordeler_api_key', ''));
  }

}
