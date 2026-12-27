<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_core\Unit\Property;

use Drupal\aabenforms_core\Property\DatafordelerClient;
use Drupal\aabenforms_core\Property\DatafordelerException;
use Drupal\Component\Datetime\TimeInterface;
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
 * Tests the Datafordeler GraphQL client.
 *
 * @group aabenforms_core
 * @coversDefaultClass \Drupal\aabenforms_core\Property\DatafordelerClient
 */
class DatafordelerClientTest extends UnitTestCase {

  private const ID = '0a3f507a-ec01-32b8-e044-0003ba298018';

  /**
   * Requests the client sent.
   *
   * @var array<int, array<string, mixed>>
   */
  protected array $history = [];

  /**
   * Builds a client with the given key and queued responses.
   */
  protected function client(array $responses, string $key = 'secret-key'): DatafordelerClient {
    new Settings(['aabenforms_datafordeler_api_key' => $key]);
    $this->history = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($this->history));
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(gmmktime(12, 30, 0, 12, 13, 2026));
    return new DatafordelerClient(new Client(['handler' => $stack]), $time);
  }

  /**
   * @covers ::nodes
   */
  public function testQueryIsBitemporalAndCarriesTheKeyInTheUrl(): void {
    $client = $this->client([
      new Response(200, [], json_encode([
        'data' => ['DAR_Husnummer' => ['nodes' => [['id_lokalId' => self::ID, 'jordstykke' => '2534589']]]],
      ])),
    ]);

    $nodes = $client->nodes('DAR_Husnummer', 'id_lokalId', self::ID, ['id_lokalId', 'jordstykke']);

    $this->assertSame([['id_lokalId' => self::ID, 'jordstykke' => '2534589']], $nodes);
    $request = $this->history[0]['request'];
    $this->assertSame('POST', $request->getMethod());
    $this->assertSame('https://graphql.datafordeler.dk/flexible/v1?apikey=secret-key', (string) $request->getUri());
    $this->assertSame(
      '{ DAR_Husnummer(first: 1, virkningstid: "2026-12-13T12:30:00Z", registreringstid: "2026-12-13T12:30:00Z", '
      . 'where: { id_lokalId: { eq: "' . self::ID . '" } }) { nodes { id_lokalId jordstykke } } }',
      json_decode((string) $request->getBody(), TRUE)['query'],
    );
  }

  /**
   * @covers ::nodes
   * @dataProvider injections
   */
  public function testValuesThatCouldAlterTheQueryAreRefused(string $entity, string $field, string $value): void {
    $client = $this->client([]);

    try {
      $client->nodes($entity, $field, $value, ['id_lokalId']);
      $this->fail('Expected the query to be refused.');
    }
    catch (DatafordelerException) {
      $this->assertCount(0, $this->history);
    }
  }

  /**
   * Inputs that must never be interpolated into a query.
   */
  public static function injections(): array {
    return [
      'quote in value' => [
        'DAR_Husnummer',
        'id_lokalId',
        'x" } }) { nodes { id_lokalId } } CPR_Person(where: { a: { eq: "',
      ],
      'empty value' => ['DAR_Husnummer', 'id_lokalId', ''],
      'brace in entity' => ['DAR_Husnummer { x }', 'id_lokalId', self::ID],
      'space in field' => ['DAR_Husnummer', 'id lokalId', self::ID],
    ];
  }

  /**
   * @covers ::nodes
   */
  public function testGraphqlErrorsSurfaceWithTheirMessage(): void {
    $client = $this->client([
      new Response(200, [], json_encode([
        'errors' => [['message' => 'The field `husnummer` does not exist on the type `BBR_BygningFilterInput`.']],
      ])),
    ]);

    $this->expectException(DatafordelerException::class);
    $this->expectExceptionMessage('BBR_BygningFilterInput');
    $client->nodes('BBR_Bygning', 'husnummer', self::ID, ['id_lokalId']);
  }

  /**
   * Guzzle's own message holds the full URL, API key included.
   *
   * @covers ::nodes
   */
  public function testTransportErrorsNeverCarryTheApiKey(): void {
    $url = 'https://graphql.datafordeler.dk/flexible/v1?apikey=secret-key';
    $client = $this->client([new ConnectException('cURL error 28 for ' . $url, new Request('POST', $url))]);

    try {
      $client->nodes('DAR_Husnummer', 'id_lokalId', self::ID, ['id_lokalId']);
      $this->fail('Expected a DatafordelerException.');
    }
    catch (DatafordelerException $e) {
      $this->assertStringNotContainsString('secret-key', $e->getMessage());
      $this->assertNull($e->getPrevious());
    }
  }

  /**
   * @covers ::nodes
   * @covers ::isConfigured
   */
  public function testNothingIsSentWithoutKey(): void {
    $client = $this->client([], '');

    $this->assertFalse($client->isConfigured());
    try {
      $client->nodes('DAR_Husnummer', 'id_lokalId', self::ID, ['id_lokalId']);
      $this->fail('Expected a DatafordelerException.');
    }
    catch (DatafordelerException) {
      $this->assertCount(0, $this->history);
    }
  }

  /**
   * @covers ::nodes
   */
  public function testUnauthorizedIsAnError(): void {
    $client = $this->client([new Response(401, [], 'Unauthorized')]);

    $this->expectException(DatafordelerException::class);
    $this->expectExceptionMessage('401');
    $client->nodes('DAR_Husnummer', 'id_lokalId', self::ID, ['id_lokalId']);
  }

  /**
   * An answer without usable nodes is a failure, not "no such property".
   *
   * @covers ::nodes
   * @dataProvider unusableAnswers
   */
  public function testUnusableAnswerIsAnError(Response $response): void {
    $client = $this->client([$response]);

    $this->expectException(DatafordelerException::class);
    $client->nodes('DAR_Husnummer', 'id_lokalId', self::ID, ['id_lokalId']);
  }

  /**
   * Answers that say nothing about the property.
   */
  public static function unusableAnswers(): array {
    return [
      'not json' => [new Response(200, [], '<html>')],
      'no data' => [new Response(200, [], '{"data":null}')],
      'entity missing' => [new Response(200, [], '{"data":{}}')],
      'nodes not a list' => [new Response(200, [], '{"data":{"DAR_Husnummer":{"nodes":null}}}')],
      'data with an error status' => [new Response(503, [], '{"data":{"DAR_Husnummer":{"nodes":[]}}}')],
    ];
  }

}
