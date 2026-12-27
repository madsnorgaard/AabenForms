<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_webform\Kernel;

use Drupal\aabenforms_webform\Controller\AdressevaelgerProxyController;
use Drupal\KernelTests\KernelTestBase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the address proxy that keeps the register token on the server.
 *
 * @group aabenforms_webform
 */
class AdressevaelgerProxyTest extends KernelTestBase {

  /**
   * Requests sent to the address register.
   */
  protected array $sent = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('aabenforms_adressevaelger_api_url', 'https://register.example/');
    $this->setSetting('aabenforms_adressevaelger_token', 'server-side-token');
  }

  /**
   * Builds the controller on top of canned register responses.
   */
  protected function controller(mixed ...$responses): AdressevaelgerProxyController {
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($this->sent));
    return new AdressevaelgerProxyController(new Client(['handler' => $stack]));
  }

  /**
   * A search passes on the allowed parameters and the server's own token.
   */
  public function testSearchForwardsOnlyAllowedParameters(): void {
    $request = Request::create('/', 'GET', [
      'tekst' => 'Rådhuspladsen',
      'maksimum' => '5',
      'token' => 'browser-token',
      'callback' => 'evil',
    ]);
    $response = $this->controller(new Response(200, [], '{"status":"ok","fund":[1]}'))->proxy('adresser', 'soeg', $request);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['status' => 'ok', 'fund' => [1]], json_decode((string) $response->getContent(), TRUE));
    $uri = $this->sent[0]['request']->getUri();
    $this->assertSame('https://register.example/adresser/soeg', (string) $uri->withQuery(''));
    parse_str($uri->getQuery(), $query);
    $this->assertEquals(['token' => 'server-side-token', 'tekst' => 'Rådhuspladsen', 'maksimum' => '5'], $query);
  }

  /**
   * An id cannot climb out of the register's address path.
   */
  public function testLookupIdIsEncoded(): void {
    $this->controller(new Response(200, [], '{}'))->proxy('husnumre', '../admin?x=1', Request::create('/'));
    $this->assertSame('/husnumre/..%2Fadmin%3Fx%3D1', $this->sent[0]['request']->getUri()->getPath());
  }

  /**
   * An unknown register type is refused without calling the register.
   */
  public function testUnknownTypeIsRefused(): void {
    $this->assertSame(400, $this->controller()->proxy('personer', 'soeg', Request::create('/'))->getStatusCode());
    $this->assertSame([], $this->sent);
  }

  /**
   * A register failure becomes a 502 that does not reveal the token.
   *
   * @dataProvider failureProvider
   */
  public function testRegisterFailure(mixed $failure): void {
    $response = $this->controller($failure)->proxy('adresser', 'soeg', Request::create('/'));
    $this->assertSame(502, $response->getStatusCode());
    $this->assertStringNotContainsString('server-side-token', (string) $response->getContent());
  }

  /**
   * Provides register failures.
   */
  public static function failureProvider(): array {
    return [
      'server error' => [new Response(500, [], 'boom')],
      'unreachable' => [new ConnectException('timeout for ?token=server-side-token', new HttpRequest('GET', '/'))],
    ];
  }

}
