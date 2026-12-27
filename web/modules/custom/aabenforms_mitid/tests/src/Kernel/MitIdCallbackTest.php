<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_mitid\Kernel;

use Drupal\aabenforms_mitid\Controller\MitIdController;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\aabenforms_core\Traits\DemoEnvironmentTrait;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response as HttpResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests the MitID login callback with really signed id_tokens.
 *
 * Runs as a production site: neither DDEV nor the demo opt-in is set.
 *
 * @group aabenforms_mitid
 * @group identity
 */
class MitIdCallbackTest extends KernelTestBase {

  use DemoEnvironmentTrait;

  protected const ISSUER = 'https://idp.example/realms/dk';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'node',
    'domain',
    'key',
    'encrypt',
    'aabenforms_core',
    'aabenforms_mitid',
  ];

  /**
   * The key the identity provider signs with, generated for the test.
   */
  protected \OpenSSLAsymmetricKey $key;

  /**
   * Answers from the identity provider, in order.
   */
  protected MockHandler $provider;

  /**
   * Requests sent to the identity provider.
   */
  protected array $sent = [];

  /**
   * The citizen's browser session.
   */
  protected Session $browser;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setDemoEnvironment('production');
    $this->installEntitySchema('user');
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    $this->config('aabenforms_mitid.settings')->setData([
      'client_id' => 'kommune',
      'client_secret' => 'a-test-secret',
      'issuer' => self::ISSUER,
      'authorization_endpoint' => self::ISSUER . '/auth',
      'token_endpoint' => self::ISSUER . '/token',
      'userinfo_endpoint' => self::ISSUER . '/userinfo',
      'security' => ['required_assurance_level' => 'substantial'],
    ])->save();

    $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $this->provider = new MockHandler();
    $stack = HandlerStack::create($this->provider);
    $stack->push(Middleware::history($this->sent));
    $this->container->set('http_client', new Client(['handler' => $stack]));
    $this->browser = new Session(new MockArraySessionStorage());
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->restoreDemoEnvironment();
    parent::tearDown();
  }

  /**
   * Calls a controller method as the citizen's browser.
   */
  protected function visit(string $method, array $query): Response {
    $request = Request::create('https://kommune.example/mitid/' . $method, 'GET', $query);
    $request->setSession($this->browser);
    $stack = $this->container->get('request_stack');
    $stack->push($request);
    try {
      return MitIdController::create($this->container)->$method($request);
    }
    finally {
      $stack->pop();
    }
  }

  /**
   * Starts a login and returns the parameters the provider received.
   */
  protected function startLogin(array $query = []): array {
    $location = (string) $this->visit('login', $query)->headers->get('Location');
    $this->assertStringStartsWith(self::ISSUER . '/auth?', $location);
    parse_str((string) parse_url($location, PHP_URL_QUERY), $parameters);
    return $parameters;
  }

  /**
   * Queues a token response, the discovery document and the published key.
   */
  protected function answerWithToken(array $claims, ?\OpenSSLAsymmetricKey $signer = NULL): void {
    $encode = static fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    $claims += [
      'iss' => self::ISSUER,
      'aud' => 'kommune',
      'iat' => time(),
      'exp' => time() + 300,
      'sub' => 'person-uuid',
      'cpr' => '0101701234',
      'name' => 'Jane Doe',
      'acr' => 'substantial',
    ];
    $input = $encode(json_encode(['alg' => 'RS256', 'kid' => 'k1'])) . '.' . $encode(json_encode($claims));
    openssl_sign($input, $signature, $signer ?? $this->key, OPENSSL_ALGO_SHA256);
    $rsa = openssl_pkey_get_details($this->key)['rsa'];
    $idToken = $input . '.' . $encode($signature);
    $this->provider->append(
      new HttpResponse(200, [], json_encode(['access_token' => 'access', 'id_token' => $idToken])),
      new HttpResponse(200, [], json_encode(['jwks_uri' => self::ISSUER . '/certs'])),
      new HttpResponse(200, [], json_encode([
        'keys' => [
          ['kty' => 'RSA', 'kid' => 'k1', 'n' => $encode($rsa['n']), 'e' => $encode($rsa['e'])],
        ],
      ])),
    );
  }

  /**
   * Asserts that nobody is signed in, in the browser or in the store.
   */
  protected function assertNoSession(): void {
    $this->assertFalse($this->browser->has('mitid_workflow_id'));
    $this->assertFalse($this->browser->has('mitid_authenticated'));
    $this->assertSame([], $this->container->get('keyvalue.expirable')->get('aabenforms_mitid_sessions')->getAll());
  }

  /**
   * A genuine token signs the citizen in, once.
   */
  public function testCallbackCreatesSessionOnce(): void {
    $login = $this->startLogin(['return_url' => '/form/klage']);
    $this->answerWithToken(['nonce' => $login['nonce']]);
    $callback = ['code' => 'the-code', 'state' => $login['state']];

    $this->assertSame('/form/klage', $this->visit('callback', $callback)->headers->get('Location'));
    $workflowId = $this->browser->get('mitid_workflow_id');
    $this->assertMatchesRegularExpression(MitIdController::WORKFLOW_ID_PATTERN, $workflowId);
    $this->assertSame('0101701234', $this->container->get('aabenforms_mitid.session_manager')->getCprFromSession($workflowId));

    // The code is redeemed with the secret behind the challenge from login.
    parse_str((string) $this->sent[0]['request']->getBody(), $exchange);
    $this->assertSame('the-code', $exchange['code']);
    $this->assertSame($login['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $exchange['code_verifier'], TRUE)), '+/', '-_'), '='));

    // The state is used up.
    $this->assertSame(400, $this->visit('callback', $callback)->getStatusCode());
    $this->assertCount(3, $this->sent);
  }

  /**
   * A token that fails one check never creates a session.
   *
   * @testWith [{"nonce": "another-login"}]
   *           [{"nonce": null}]
   *           [{"acr": "low"}]
   *           [{"acr": "made-up"}]
   *           [{"aud": "another-client"}]
   *           [{"iss": "https://evil.example"}]
   *           [{"exp": 1000}]
   */
  public function testInvalidTokenIsRefused(array $claims): void {
    $login = $this->startLogin(['return_url' => '/form/klage']);
    $this->answerWithToken($claims + ['nonce' => $login['nonce']]);

    $response = $this->visit('callback', ['code' => 'c', 'state' => $login['state']]);
    $this->assertSame('/', $response->headers->get('Location'));
    $this->assertCount(3, $this->sent, 'The token was fetched and checked against the published key');
    $this->assertNoSession();
  }

  /**
   * A token signed by someone else never creates a session.
   */
  public function testForgedTokenIsRefused(): void {
    $login = $this->startLogin();
    $stranger = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $this->answerWithToken(['nonce' => $login['nonce']], $stranger);

    $this->visit('callback', ['code' => 'c', 'state' => $login['state']]);
    $this->assertCount(3, $this->sent);
    $this->assertNoSession();
  }

  /**
   * A failing token endpoint ends the login without a session.
   *
   * @dataProvider tokenEndpointFailureProvider
   */
  public function testTokenEndpointFailure(int $status, string $body = ''): void {
    $login = $this->startLogin();
    $this->provider->append($status === 0
      ? new ConnectException('timeout', new HttpRequest('POST', '/token'))
      : new HttpResponse($status, [], $body));
    $response = $this->visit('callback', ['code' => 'c', 'state' => $login['state']]);
    $this->assertSame('/', $response->headers->get('Location'));
    $this->assertNoSession();
  }

  /**
   * Provides the token endpoint's status and body; status 0 is no answer.
   */
  public static function tokenEndpointFailureProvider(): array {
    return [
      'code refused' => [400, '{"error":"invalid_grant"}'],
      'not JSON' => [200, '<html>'],
      'no id_token' => [200, '{"access_token":"a"}'],
      'unreachable' => [0],
    ];
  }

  /**
   * A callback this browser did not ask for is refused before any exchange.
   */
  public function testForeignStateIsRefused(): void {
    $login = $this->startLogin();
    $callback = ['code' => 'c', 'state' => $login['state']];

    $this->assertSame(400, $this->visit('callback', ['state' => str_repeat('0', 32)] + $callback)->getStatusCode());
    $this->assertSame(400, $this->visit('callback', ['code' => 'c'])->getStatusCode());
    $this->browser = new Session(new MockArraySessionStorage());
    $this->assertSame(400, $this->visit('callback', $callback)->getStatusCode(), 'State from another browser');
    $this->assertSame([], $this->sent);
    $this->assertNoSession();
  }

  /**
   * A login left open too long has to start again.
   */
  public function testStaleStateIsRefused(): void {
    $login = $this->startLogin();
    $request = Request::create('/');
    $request->setSession($this->browser);
    $this->container->get('request_stack')->push($request);
    $store = $this->container->get('tempstore.private')->get('aabenforms_mitid');
    $key = 'oauth_state_' . $login['state'];
    $store->set($key, ['created' => time() - 3600] + $store->get($key));

    $this->assertSame(400, $this->visit('callback', ['code' => 'c', 'state' => $login['state']])->getStatusCode());
    $this->assertSame([], $this->sent);
    $this->assertNull($store->get($key));
  }

  /**
   * A login the citizen cancels at the provider leaves no session.
   */
  public function testCancelledLoginLeavesNoSession(): void {
    $login = $this->startLogin();
    // The code would work, so only the error can end this login.
    $this->answerWithToken(['nonce' => $login['nonce']]);
    $response = $this->visit('callback', ['error' => 'access_denied', 'state' => $login['state'], 'code' => 'c']);
    $this->assertSame('/', $response->headers->get('Location'));
    $this->assertSame([], $this->sent);
    $this->assertNoSession();
  }

  /**
   * After login the citizen is never sent to a foreign site.
   *
   * @dataProvider returnUrlProvider
   */
  public function testReturnUrl(string $returnUrl, string $expected): void {
    $login = $this->startLogin(['return_url' => $returnUrl]);
    $this->answerWithToken(['nonce' => $login['nonce']]);
    $response = $this->visit('callback', ['code' => 'c', 'state' => $login['state']]);
    $this->assertSame($expected, $response->headers->get('Location'));
  }

  /**
   * Provides return URLs and where the citizen must land.
   */
  public static function returnUrlProvider(): array {
    return [
      'foreign site' => ['https://evil.example/', '/'],
      'protocol relative' => ['//evil.example', '/'],
      'backslash' => ['/\evil.example', '/'],
      'tab' => ["/\t/evil.example", '/'],
      'relative path' => ['form/klage', '/form/klage'],
    ];
  }

}
