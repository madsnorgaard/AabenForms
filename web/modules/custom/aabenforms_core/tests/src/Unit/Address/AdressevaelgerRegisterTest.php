<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_core\Unit\Address;

use Drupal\aabenforms_core\Address\AddressRegisterUnavailableException;
use Drupal\aabenforms_core\Address\AdressevaelgerRegister;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * Tests the Adressevælger-backed address register.
 *
 * @group aabenforms_core
 * @coversDefaultClass \Drupal\aabenforms_core\Address\AdressevaelgerRegister
 */
class AdressevaelgerRegisterTest extends UnitTestCase {

  private const ADRESSE_ID = '70865c44-d570-44e7-a6f5-6f7c90add725';

  private const HUSNUMMER_ID = '0a3f507a-ec01-32b8-e044-0003ba298018';

  /**
   * Requests the register sent, in order.
   *
   * @var array<int, array<string, mixed>>
   */
  protected array $history = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings(['aabenforms_adressevaelger_token' => 'test-token']);
  }

  /**
   * Builds a register that answers with the queued responses.
   */
  protected function register(array $responses): AdressevaelgerRegister {
    $this->history = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($this->history));
    return new AdressevaelgerRegister(new Client(['handler' => $stack]));
  }

  /**
   * A husnummer record in the shape the live service returns.
   */
  protected static function husnummer(): array {
    return [
      'id_lokalid' => self::HUSNUMMER_ID,
      'husnummertekst' => '1',
      'vejnavn' => 'Rådhuspladsen',
      'adgangspunkt' => ['koordinater' => ['x' => 724434.93, 'y' => 6175755.61]],
      'postnummer' => ['navn' => 'København V', 'postnr' => '1550'],
      'navngivenvejkommunedel' => ['kommune' => '0101'],
    ];
  }

  /**
   * A JSON response.
   */
  protected static function json(array $body, int $status = 200): Response {
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
  }

  /**
   * @covers ::lookup
   */
  public function testLookupReturnsTheRegistersOwnValues(): void {
    $register = $this->register([
      self::json([
        'status' => 'ok',
        'adresse' => [
          'id_lokalid' => self::ADRESSE_ID,
          'etagebetegnelse' => '2',
          'doerbetegnelse' => 'tv',
          'husnummer' => self::husnummer(),
        ],
      ]),
    ]);

    $address = $register->lookup(strtoupper(self::ADRESSE_ID));

    $this->assertNotNull($address);
    $this->assertSame(self::ADRESSE_ID, $address->id);
    $this->assertSame(self::HUSNUMMER_ID, $address->husnummerId);
    $this->assertSame('Rådhuspladsen 1, 2. tv', $address->street);
    $this->assertSame('1550', $address->postalCode);
    $this->assertSame('København V', $address->city);
    $this->assertSame('0101', $address->kommunekode);
    $this->assertSame(724434.93, $address->x);
    $this->assertSame('Rådhuspladsen 1, 2. tv, 1550 København V', $address->label());

    $uri = $this->history[0]['request']->getUri();
    $this->assertSame('/adresser/' . self::ADRESSE_ID, $uri->getPath());
    $this->assertSame('token=test-token', $uri->getQuery());
  }

  /**
   * The live service answers 404 for a share of requests for existing ids.
   *
   * @covers ::lookup
   */
  public function testLookupRepeatsPastSporadic404(): void {
    $register = $this->register([
      new Response(404),
      new Response(404),
      self::json(['status' => 'ok', 'adresse' => ['id_lokalid' => self::ADRESSE_ID, 'husnummer' => self::husnummer()]]),
    ]);

    $this->assertNotNull($register->lookup(self::ADRESSE_ID));
    $this->assertCount(3, $this->history);
    $this->assertStringNotContainsString('nocache', $this->history[0]['request']->getUri()->getQuery());
    $this->assertStringContainsString('nocache=', $this->history[1]['request']->getUri()->getQuery());
  }

  /**
   * @covers ::lookup
   */
  public function testLookupFallsBackToHusnummer(): void {
    $responses = array_fill(0, AdressevaelgerRegister::LOOKUP_ATTEMPTS, new Response(404));
    $responses[] = self::json(['status' => 'ok', 'husnummer' => self::husnummer()]);
    $register = $this->register($responses);

    $address = $register->lookup(self::HUSNUMMER_ID);

    $this->assertNotNull($address);
    $this->assertSame(self::HUSNUMMER_ID, $address->id);
    $this->assertSame('Rådhuspladsen 1', $address->street);
    $this->assertSame('/husnumre/' . self::HUSNUMMER_ID, end($this->history)['request']->getUri()->getPath());
  }

  /**
   * @covers ::lookup
   */
  public function testUnknownIdIsNullOnlyAfterEveryAttempt(): void {
    $register = $this->register(array_fill(0, 2 * AdressevaelgerRegister::LOOKUP_ATTEMPTS, new Response(404)));

    $this->assertNull($register->lookup(self::ADRESSE_ID));
    $this->assertCount(2 * AdressevaelgerRegister::LOOKUP_ATTEMPTS, $this->history);
  }

  /**
   * @covers ::lookup
   */
  public function testMalformedIdNeverReachesTheService(): void {
    $register = $this->register([]);

    $this->assertNull($register->lookup('../soeg?tekst=x'));
    $this->assertNull($register->lookup(''));
    $this->assertCount(0, $this->history);
  }

  /**
   * @covers ::lookup
   * @dataProvider unavailableResponses
   */
  public function testOutageIsNotAnAnswer(Response|\Throwable $response): void {
    $register = $this->register([$response]);

    $this->expectException(AddressRegisterUnavailableException::class);
    $register->lookup(self::ADRESSE_ID);
  }

  /**
   * Responses that say nothing about whether the address exists.
   */
  public static function unavailableResponses(): array {
    return [
      'server error' => [new Response(503)],
      'rejected token' => [new Response(400, [], 'Ugyldigt token (x)')],
      'error envelope' => [self::json(['status' => 'fejl', 'beskrivelse' => 'x'])],
      'not json' => [new Response(200, [], '<html>')],
      'timeout' => [new ConnectException('timed out', new Request('GET', 'https://adressevaelger.dk'))],
    ];
  }

  /**
   * @covers ::resolve
   */
  public function testResolveAcceptsTextThatPointsAtOneHouse(): void {
    $register = $this->register([
      self::json([
        'status' => 'ok',
        'fund' => [
          ['type' => 'adresse', 'id' => 'a1', 'husnummerId' => self::HUSNUMMER_ID],
          ['type' => 'adresse', 'id' => 'a2', 'husnummerId' => self::HUSNUMMER_ID],
        ],
      ]),
      self::json(['status' => 'ok', 'husnummer' => self::husnummer()]),
    ]);

    $address = $register->resolve("  Rådhuspladsen 1,\n1550 København V ");

    $this->assertNotNull($address);
    $this->assertSame(self::HUSNUMMER_ID, $address->husnummerId);
    parse_str($this->history[0]['request']->getUri()->getQuery(), $query);
    $this->assertSame('Rådhuspladsen 1, 1550 København V', $query['tekst']);
    $this->assertSame('/adresser/soeg', $this->history[0]['request']->getUri()->getPath());
  }

  /**
   * @covers ::resolve
   * @dataProvider ambiguousHits
   */
  public function testResolveRefusesToGuess(array $hits): void {
    $register = $this->register([self::json(['status' => 'ok', 'fund' => $hits])]);

    $this->assertNull($register->resolve('Vestergade 5'));
    $this->assertCount(1, $this->history);
  }

  /**
   * Search results that do not single out one house number.
   */
  public static function ambiguousHits(): array {
    return [
      'no hits' => [[]],
      'two houses' => [
        [
          ['type' => 'adresse', 'id' => 'a1', 'husnummerId' => self::HUSNUMMER_ID],
          ['type' => 'adresse', 'id' => 'a2', 'husnummerId' => '11111111-1111-1111-1111-111111111111'],
        ],
      ],
      'only a street' => [[['type' => 'vejnavn', 'id' => 'v1', 'titel' => 'Vestergade']]],
    ];
  }

  /**
   * @covers ::resolve
   */
  public function testResolveSkipsTextTheServiceWouldReject(): void {
    $register = $this->register([]);

    $this->assertNull($register->resolve(str_repeat('a', 74)));
    $this->assertNull($register->resolve('   '));
    $this->assertCount(0, $this->history);
  }

}
