<?php

declare(strict_types=1);

namespace Drupal\aabenforms_core\Property;

use Drupal\aabenforms_core\Demo\DemoEnvironment;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Property lookup over Datafordeler GraphQL: DAR, then Matriklen, then BBR.
 *
 * The chain:
 * - DAR_Husnummer.jordstykke gives the parcel id.
 * - MAT_Jordstykke gives matrikelnummer, area and the ids of its ejerlav and
 *   samlet fast ejendom.
 * - MAT_Ejerlav gives the ejerlav code and name.
 * - MAT_SamletFastEjendom gives the BFE number.
 * - BBR_Bygning gives the buildings registered on the house number.
 *
 * The services expose ids instead of embedding related records, so each step
 * is its own request. The parcel (first two steps) is required. Ejerlav, BFE
 * and buildings are best effort: a failure there is logged and leaves the
 * field empty, so a caseworker still gets the matrikelnummer.
 *
 * Without an API key the lookup answers with labelled demo data on demo
 * sites and refuses everywhere else. Synthetic property data must never
 * reach a real case.
 */
class DatafordelerPropertyLookup implements PropertyLookupInterface {

  private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

  private const BUILDING_FIELDS = [
    'id_lokalId',
    'byg007Bygningsnummer',
    'byg021BygningensAnvendelse',
    'byg026Opfoerelsesaar',
    'byg038SamletBygningsareal',
    'byg041BebyggetAreal',
    'byg054AntalEtager',
    'status',
  ];

  /**
   * The logger channel.
   */
  protected LoggerInterface $logger;

  public function __construct(
    protected DatafordelerClient $client,
    protected DemoEnvironment $demoEnvironment,
    LoggerChannelFactoryInterface $loggerFactory,
  ) {
    $this->logger = $loggerFactory->get('aabenforms_core');
  }

  /**
   * {@inheritdoc}
   */
  public function forHusnummer(string $husnummerId): ?PropertyRecord {
    $husnummerId = strtolower(trim($husnummerId));
    if (!preg_match(self::UUID, $husnummerId)) {
      return NULL;
    }

    if (!$this->client->isConfigured()) {
      if ($this->demoEnvironment->isDemoAllowed()) {
        $this->logger->warning('Property lookup ran in demo mode (no Datafordeler API key).');
        return $this->demoRecord($husnummerId);
      }
      throw new PropertyLookupUnavailableException('No Datafordeler API key configured.');
    }

    try {
      $husnummer = $this->client->nodes('DAR_Husnummer', 'id_lokalId', $husnummerId, ['id_lokalId', 'jordstykke']);
      $jordstykkeId = (string) ($husnummer[0]['jordstykke'] ?? '');
      if ($jordstykkeId === '') {
        return NULL;
      }
      $jordstykke = $this->client->nodes('MAT_Jordstykke', 'id_lokalId', $jordstykkeId, [
        'id_lokalId',
        'matrikelnummer',
        'registreretAreal',
        'ejerlavLokalId',
        'samletFastEjendomLokalId',
      ])[0] ?? NULL;
    }
    catch (DatafordelerException $e) {
      throw new PropertyLookupUnavailableException($e->getMessage(), 0, $e);
    }
    if ($jordstykke === NULL || (string) ($jordstykke['matrikelnummer'] ?? '') === '') {
      return NULL;
    }

    $ejerlavId = (string) ($jordstykke['ejerlavLokalId'] ?? '');
    $ejerlav = $this->optional('MAT_Ejerlav', 'id_lokalId', $ejerlavId, ['ejerlavskode', 'ejerlavsnavn']);
    $ejendomId = (string) ($jordstykke['samletFastEjendomLokalId'] ?? '');
    $ejendom = $this->optional('MAT_SamletFastEjendom', 'id_lokalId', $ejendomId, ['BFEnummer']);
    $buildings = $this->optional('BBR_Bygning', 'husnummer', $husnummerId, self::BUILDING_FIELDS, 100);

    return new PropertyRecord(
      $husnummerId,
      $jordstykkeId,
      (string) $jordstykke['matrikelnummer'],
      isset($ejerlav[0]['ejerlavskode']) ? (string) $ejerlav[0]['ejerlavskode'] : NULL,
      isset($ejerlav[0]['ejerlavsnavn']) ? (string) $ejerlav[0]['ejerlavsnavn'] : NULL,
      isset($ejendom[0]['BFEnummer']) ? (int) $ejendom[0]['BFEnummer'] : NULL,
      isset($jordstykke['registreretAreal']) ? (int) $jordstykke['registreretAreal'] : NULL,
      $buildings,
    );
  }

  /**
   * Runs a best-effort step.
   *
   * @return array<int, array<string, mixed>>|null
   *   The nodes, or NULL when the step was skipped or failed.
   */
  protected function optional(string $entity, string $field, string $value, array $fields, int $first = 1): ?array {
    if ($value === '') {
      return NULL;
    }
    try {
      return $this->client->nodes($entity, $field, $value, $fields, $first);
    }
    catch (DatafordelerException $e) {
      $this->logger->warning('Property lookup step @entity failed: @message', [
        '@entity' => $entity,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * A stable, obviously synthetic record for demo sites.
   */
  protected function demoRecord(string $husnummerId): PropertyRecord {
    $seed = hexdec(substr(hash('sha256', $husnummerId), 0, 6));
    return new PropertyRecord(
      $husnummerId,
      'demo-' . ($seed % 900000 + 100000),
      ($seed % 180 + 1) . chr(97 + $seed % 6),
      '9999999',
      'Demo Ejerlav (testdata)',
      9000000 + $seed % 1000000,
      400 + $seed % 800,
      [
        [
          'id_lokalId' => 'demo-bygning-1',
          'byg007Bygningsnummer' => 1,
          'byg021BygningensAnvendelse' => '120',
          'byg026Opfoerelsesaar' => 1950 + $seed % 60,
          'byg038SamletBygningsareal' => 110 + $seed % 90,
          'byg041BebyggetAreal' => 90 + $seed % 60,
          'byg054AntalEtager' => 1,
          'status' => '6',
        ],
      ],
      TRUE,
    );
  }

}
