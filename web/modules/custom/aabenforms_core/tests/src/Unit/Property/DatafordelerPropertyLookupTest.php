<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_core\Unit\Property;

use Drupal\aabenforms_core\Demo\DemoEnvironment;
use Drupal\aabenforms_core\Property\DatafordelerClient;
use Drupal\aabenforms_core\Property\DatafordelerException;
use Drupal\aabenforms_core\Property\DatafordelerPropertyLookup;
use Drupal\aabenforms_core\Property\PropertyLookupUnavailableException;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the DAR -> Matriklen -> BBR chain.
 *
 * @group aabenforms_core
 * @coversDefaultClass \Drupal\aabenforms_core\Property\DatafordelerPropertyLookup
 */
class DatafordelerPropertyLookupTest extends UnitTestCase {

  private const HUSNUMMER_ID = '0a3f507a-ec01-32b8-e044-0003ba298018';

  /**
   * The Datafordeler client.
   *
   * @var \Drupal\aabenforms_core\Property\DatafordelerClient|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $client;

  /**
   * The [entity, field, value] of every query sent, in order.
   *
   * @var array<int, string[]>
   */
  protected array $calls = [];

  /**
   * Environment values to restore after each test.
   *
   * @var array<string, string|false>
   */
  protected array $environment = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['DDEV_HOSTNAME', DemoEnvironment::OPT_IN_VARIABLE] as $name) {
      $this->environment[$name] = getenv($name);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->environment as $name => $value) {
      putenv($value === FALSE ? $name : $name . '=' . $value);
    }
    parent::tearDown();
  }

  /**
   * Builds the lookup.
   *
   * @param array<string, array|\Throwable>|null $answers
   *   Nodes (or a failure) per entity, or NULL for "no API key".
   * @param bool $demoAllowed
   *   Whether the site is a demo site.
   */
  protected function lookup(?array $answers, bool $demoAllowed = FALSE): DatafordelerPropertyLookup {
    putenv('DDEV_HOSTNAME');
    putenv($demoAllowed ? DemoEnvironment::OPT_IN_VARIABLE . '=1' : DemoEnvironment::OPT_IN_VARIABLE);
    $this->calls = [];
    $this->client = $this->createMock(DatafordelerClient::class);
    $this->client->method('isConfigured')->willReturn($answers !== NULL);
    $this->client->method('nodes')->willReturnCallback(
      function (string $entity, string $field, string $value) use ($answers): array {
        $this->calls[] = [$entity, $field, $value];
        $answer = $answers[$entity] ?? [];
        if ($answer instanceof \Throwable) {
          throw $answer;
        }
        return $answer;
      }
    );
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    return new DatafordelerPropertyLookup($this->client, new DemoEnvironment(), $loggerFactory);
  }

  /**
   * Answers for a house number with one parcel and two buildings.
   */
  protected static function fullChain(): array {
    return [
      'DAR_Husnummer' => [['id_lokalId' => self::HUSNUMMER_ID, 'jordstykke' => '2534589']],
      'MAT_Jordstykke' => [
        [
          'id_lokalId' => '2534589',
          'matrikelnummer' => '53',
          'registreretAreal' => 614,
          'ejerlavLokalId' => '2000174',
          'samletFastEjendomLokalId' => '7654321',
        ],
      ],
      'MAT_Ejerlav' => [['ejerlavskode' => 2000174, 'ejerlavsnavn' => 'Udenbys Vester Kvarter, København']],
      'MAT_SamletFastEjendom' => [['BFEnummer' => 100063828]],
      'BBR_Bygning' => [
        ['id_lokalId' => 'b1', 'byg007Bygningsnummer' => 1, 'byg026Opfoerelsesaar' => 1905],
        ['id_lokalId' => 'b2', 'byg007Bygningsnummer' => 2, 'byg026Opfoerelsesaar' => 1987],
      ],
    ];
  }

  /**
   * @covers ::forHusnummer
   */
  public function testChainJoinsParcelEjerlavBfeAndBuildings(): void {
    $lookup = $this->lookup(self::fullChain());

    $record = $lookup->forHusnummer(strtoupper(self::HUSNUMMER_ID));

    $this->assertSame([
      ['DAR_Husnummer', 'id_lokalId', self::HUSNUMMER_ID],
      ['MAT_Jordstykke', 'id_lokalId', '2534589'],
      ['MAT_Ejerlav', 'id_lokalId', '2000174'],
      ['MAT_SamletFastEjendom', 'id_lokalId', '7654321'],
      ['BBR_Bygning', 'husnummer', self::HUSNUMMER_ID],
    ], $this->calls);
    $this->assertNotNull($record);
    $this->assertSame('53', $record->matrikelnummer);
    $this->assertSame('2000174', $record->ejerlavskode);
    $this->assertSame(100063828, $record->bfeNummer);
    $this->assertSame(614, $record->registreretAreal);
    $this->assertCount(2, $record->buildings);
    $this->assertFalse($record->demo);
    $this->assertSame('Matr.nr. 53, Udenbys Vester Kvarter, København', $record->label());
    $this->assertSame(2, $record->toArray()['building_count']);
  }

  /**
   * @covers ::forHusnummer
   */
  public function testBestEffortStepsDoNotCostTheParcel(): void {
    $answers = self::fullChain();
    $answers['MAT_Ejerlav'] = new DatafordelerException('ejerlav failed');
    $answers['BBR_Bygning'] = new DatafordelerException('The field `husnummer` does not exist');

    $record = $this->lookup($answers)->forHusnummer(self::HUSNUMMER_ID);

    $this->assertNotNull($record);
    $this->assertSame('53', $record->matrikelnummer);
    $this->assertNull($record->ejerlavsnavn);
    $this->assertSame(100063828, $record->bfeNummer);
    $this->assertNull($record->buildings);
    $this->assertNull($record->toArray()['building_count']);
  }

  /**
   * @covers ::forHusnummer
   */
  public function testHouseNumberWithoutParcelIsNull(): void {
    $answers = self::fullChain();
    $answers['DAR_Husnummer'] = [['id_lokalId' => self::HUSNUMMER_ID, 'jordstykke' => NULL]];

    $this->assertNull($this->lookup($answers)->forHusnummer(self::HUSNUMMER_ID));
  }

  /**
   * @covers ::forHusnummer
   */
  public function testParcelStepFailureIsUnavailable(): void {
    $answers = self::fullChain();
    $answers['MAT_Jordstykke'] = new DatafordelerException('Datafordeler answered 503.');

    $this->expectException(PropertyLookupUnavailableException::class);
    $this->lookup($answers)->forHusnummer(self::HUSNUMMER_ID);
  }

  /**
   * @covers ::forHusnummer
   */
  public function testDemoSiteWithoutKeyGetsLabelledDemoData(): void {
    $lookup = $this->lookup(NULL, TRUE);

    $record = $lookup->forHusnummer(self::HUSNUMMER_ID);

    $this->assertNotNull($record);
    $this->assertTrue($record->demo);
    $this->assertStringContainsString('testdata', (string) $record->ejerlavsnavn);
    $this->assertEquals($record, $lookup->forHusnummer(self::HUSNUMMER_ID));
    $this->assertSame([], $this->calls);
  }

  /**
   * Synthetic property data must never reach a real case.
   *
   * @covers ::forHusnummer
   */
  public function testProductionSiteWithoutKeyRefuses(): void {
    $this->expectException(PropertyLookupUnavailableException::class);
    $this->lookup(NULL, FALSE)->forHusnummer(self::HUSNUMMER_ID);
  }

  /**
   * @covers ::forHusnummer
   */
  public function testMalformedIdIsNullWithoutCall(): void {
    $this->assertNull($this->lookup(self::fullChain())->forHusnummer('not-a-uuid'));
    $this->assertSame([], $this->calls);
  }

  /**
   * A parcel that is missing or unnamed is "none", not a blank record.
   *
   * @covers ::forHusnummer
   */
  public function testParcelWithoutMatrikelnummerIsNull(): void {
    foreach ([[], [['id_lokalId' => '2534589', 'matrikelnummer' => '']]] as $parcel) {
      $lookup = $this->lookup(['MAT_Jordstykke' => $parcel] + self::fullChain());

      $this->assertNull($lookup->forHusnummer(self::HUSNUMMER_ID));
      $this->assertSame(['DAR_Husnummer', 'MAT_Jordstykke'], array_column($this->calls, 0));
    }
  }

}
