<?php

namespace Drupal\Tests\aabenforms_mitid\Unit\Service;

use Drupal\aabenforms_mitid\Service\MitIdTokenVerifier;
use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * Tests cryptographic id_token verification.
 *
 * Generates a throwaway RSA keypair, publishes its public half as a JWK in a
 * primed cache (so no HTTP), and signs real RS256 tokens to prove the verifier
 * accepts genuine tokens and rejects forged/tampered/wrong-audience ones.
 *
 * @coversDefaultClass \Drupal\aabenforms_mitid\Service\MitIdTokenVerifier
 * @group aabenforms_mitid
 */
class MitIdTokenVerifierTest extends UnitTestCase {

  /**
   * The verifier under test.
   *
   * @var \Drupal\aabenforms_mitid\Service\MitIdTokenVerifier
   */
  protected MitIdTokenVerifier $verifier;

  /**
   * PEM-encoded private key used to sign test tokens.
   *
   * @var \OpenSSLAsymmetricKey
   */
  protected $privateKey;

  /**
   * The public half of the signing key, as published by the provider.
   */
  protected array $jwk;

  /**
   * Requests the verifier sent to the provider.
   */
  protected array $requests = [];

  /**
   * The kid advertised in the JWKS and token headers.
   */
  protected const KID = 'test-kid-1';

  /**
   * The issuer the verifier is configured to accept.
   */
  protected const ISSUER = 'https://idp.example.test/realms/dk';

  /**
   * The audience (client_id) the verifier is configured for.
   */
  protected const CLIENT_ID = 'aabenforms-backend';

  /**
   * The configured jwks_uri (so no discovery HTTP is attempted).
   */
  protected const JWKS_URI = 'https://idp.example.test/realms/dk/certs';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $res = openssl_pkey_new([
      'private_key_bits' => 2048,
      'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    $this->privateKey = $res;
    $details = openssl_pkey_get_details($res);
    $this->jwk = $jwk = [
      'kty' => 'RSA',
      'use' => 'sig',
      'alg' => 'RS256',
      'kid' => self::KID,
      'n' => $this->b64url($details['rsa']['n']),
      'e' => $this->b64url($details['rsa']['e']),
    ];

    // Config: issuer, client_id, explicit jwks_uri (skips discovery).
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnMap([
      ['issuer', self::ISSUER],
      ['accepted_issuers', []],
      ['client_id', self::CLIENT_ID],
      ['jwks_uri', self::JWKS_URI],
    ]);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($config);

    // Prime the cache so jwks() returns our key set without HTTP.
    $cache = $this->createMock(CacheBackendInterface::class);
    $cid = 'aabenforms_mitid:jwks:' . md5(self::JWKS_URI);
    $cache->method('get')->willReturnCallback(
      static fn ($id) => $id === $cid ? (object) ['data' => [$jwk]] : FALSE
    );

    $httpClient = $this->createMock(ClientInterface::class);
    $logger = $this->createMock(LoggerChannelInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($logger);

    $this->verifier = new MitIdTokenVerifier($configFactory, $httpClient, $cache, $loggerFactory);
  }

  /**
   * Tests a genuine, correctly-signed token verifies and returns claims.
   *
   * @covers ::verify
   */
  public function testGenuineTokenVerifies(): void {
    $token = $this->makeToken(['cpr' => '0101904521', 'name' => 'Freja Nielsen']);
    $claims = $this->verifier->verify($token);
    $this->assertSame('0101904521', $claims['cpr']);
    $this->assertSame('Freja Nielsen', $claims['name']);
  }

  /**
   * Tests a tampered payload (forged CPR) is rejected - the core attack.
   *
   * @covers ::verify
   */
  public function testForgedPayloadRejected(): void {
    $token = $this->makeToken(['cpr' => '0101904521']);
    [$h, $p, $s] = explode('.', $token);
    $claims = json_decode($this->b64urlDecode($p), TRUE);
    $claims['cpr'] = '0000000000';
    $forged = $h . '.' . $this->b64url(json_encode($claims)) . '.' . $s;

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('signature verification failed');
    $this->verifier->verify($forged);
  }

  /**
   * Tests an alg=none downgrade is rejected.
   *
   * @covers ::verify
   */
  public function testAlgNoneRejected(): void {
    $header = $this->b64url(json_encode(['alg' => 'none', 'typ' => 'JWT']));
    $payload = $this->b64url(json_encode([
      'cpr' => '1',
      'iss' => self::ISSUER,
      'aud' => self::CLIENT_ID,
      'exp' => time() + 600,
    ]));
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Unsupported id_token alg');
    $this->verifier->verify($header . '.' . $payload . '.');
  }

  /**
   * Tests an unknown kid (no matching signing key) is rejected.
   *
   * @covers ::verify
   */
  public function testUnknownKidRejected(): void {
    $token = $this->makeToken(['cpr' => '1'], 'some-other-kid');
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('No matching RS256 signing key');
    $this->verifier->verify($token);
  }

  /**
   * Tests a wrong audience is rejected even with a valid signature.
   *
   * @covers ::verify
   */
  public function testWrongAudienceRejected(): void {
    $token = $this->makeToken(['cpr' => '1', 'aud' => 'some-other-client']);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('audience');
    $this->verifier->verify($token);
  }

  /**
   * Tests a wrong issuer is rejected even with a valid signature.
   *
   * @covers ::verify
   */
  public function testWrongIssuerRejected(): void {
    $token = $this->makeToken(['cpr' => '1', 'iss' => 'https://evil.example/realms/dk']);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('issuer');
    $this->verifier->verify($token);
  }

  /**
   * Tests an expired token is rejected even with a valid signature.
   *
   * @covers ::verify
   */
  public function testExpiredTokenRejected(): void {
    $token = $this->makeToken(['cpr' => '1', 'exp' => time() - 600]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('expired');
    $this->verifier->verify($token);
  }

  /**
   * A correctly signed token is refused when its lifetime does not hold.
   *
   * @covers ::validateClaims
   * @dataProvider lifetimeProvider
   */
  public function testLifetimeIsEnforced(array $offsets, string $message): void {
    $claims = array_map(static fn (?int $offset): ?int => $offset === NULL ? NULL : time() + $offset, $offsets);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage($message);
    $this->verifier->verify($this->makeToken($claims));
  }

  /**
   * Provides claim offsets from now, in seconds, and the refusal.
   */
  public static function lifetimeProvider(): array {
    return [
      'no expiry' => [['exp' => NULL], 'expired'],
      'not valid yet' => [['nbf' => 600], 'not yet valid'],
      'issued in the future' => [['iat' => 600], 'issued in the future'],
    ];
  }

  /**
   * The audience may be a list, as long as this client is in it.
   *
   * @covers ::validateClaims
   */
  public function testAudienceList(): void {
    $claims = $this->verifier->verify($this->makeToken(['aud' => ['other', self::CLIENT_ID]]));
    $this->assertSame('uuid-123', $claims['sub']);

    $this->expectExceptionMessage('audience');
    $this->verifier->verify($this->makeToken(['aud' => ['other', 'another']]));
  }

  /**
   * The public key must not work as a shared HMAC secret.
   *
   * @covers ::verify
   */
  public function testHmacSignedWithPublicKeyRejected(): void {
    [, $payload] = explode('.', $this->makeToken());
    $input = $this->b64url(json_encode(['alg' => 'HS256', 'kid' => self::KID])) . '.' . $payload;
    $publicKey = openssl_pkey_get_details($this->privateKey)['key'];

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Unsupported id_token alg');
    $this->verifier->verify($input . '.' . $this->b64url(hash_hmac('sha256', $input, $publicKey, TRUE)));
  }

  /**
   * Claiming a published key id does not help without its private key.
   *
   * @covers ::verify
   */
  public function testTokenSignedByStrangerRejected(): void {
    $this->privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('signature verification failed');
    $this->verifier->verify($this->makeToken());
  }

  /**
   * A key published for something else than RS256 signing is not used.
   *
   * @covers ::findKey
   * @testWith [{"use": "enc"}]
   *           [{"alg": "RS512"}]
   *           [{"kty": "EC"}]
   */
  public function testKeyForOtherPurposeRejected(array $override): void {
    $keys = json_encode(['keys' => [$override + $this->jwk]]);
    $verifier = $this->verifierWith([new Response(200, [], $keys), new Response(200, [], $keys)]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('No matching RS256 signing key');
    $verifier->verify($this->makeToken());
  }

  /**
   * A key the provider rotated in is fetched once, then cached.
   *
   * @covers ::signingKey
   * @covers ::jwks
   */
  public function testRotatedKeyIsFetchedAndCached(): void {
    $verifier = $this->verifierWith([
      new Response(200, [], json_encode(['keys' => [['kid' => 'old'] + $this->jwk]])),
      new Response(200, [], json_encode(['keys' => [$this->jwk]])),
    ]);
    $verifier->verify($this->makeToken());
    $verifier->verify($this->makeToken());
    $this->assertCount(2, $this->requests);
  }

  /**
   * Without the provider's keys no token is accepted.
   *
   * @covers ::jwks
   */
  public function testUnreachableProviderFailsClosed(): void {
    $verifier = $this->verifierWith([new ConnectException('down', new Request('GET', self::JWKS_URI))]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Unable to retrieve JWKS');
    $verifier->verify($this->makeToken());
  }

  /**
   * Without a configured key address it comes from the provider's discovery.
   *
   * @covers ::jwksUri
   */
  public function testKeyAddressComesFromDiscovery(): void {
    $verifier = $this->verifierWith([
      new Response(200, [], json_encode(['jwks_uri' => 'https://idp.example.test/keys'])),
      new Response(200, [], json_encode(['keys' => [$this->jwk]])),
    ], '');
    $verifier->verify($this->makeToken());
    $this->assertSame([
      self::ISSUER . '/.well-known/openid-configuration',
      'https://idp.example.test/keys',
    ], array_map(static fn (array $sent): string => (string) $sent['request']->getUri(), $this->requests));
  }

  /**
   * Builds a verifier with an empty cache and canned provider answers.
   */
  protected function verifierWith(array $responses, string $jwksUri = self::JWKS_URI): MitIdTokenVerifier {
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($this->requests));
    $loggerFactory = $this->createStub(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($this->createStub(LoggerChannelInterface::class));
    return new MitIdTokenVerifier(
      $this->getConfigFactoryStub([
        'aabenforms_mitid.settings' => [
          'issuer' => self::ISSUER,
          'client_id' => self::CLIENT_ID,
          'jwks_uri' => $jwksUri,
        ],
      ]),
      new Client(['handler' => $stack]),
      new MemoryBackend(new Time()),
      $loggerFactory,
    );
  }

  /**
   * Builds and signs an RS256 token with sensible default claims.
   *
   * @param array $claimOverrides
   *   Claims to merge over the defaults (iss/aud/exp/iat).
   * @param string|null $kid
   *   The kid header; defaults to the published signing kid.
   *
   * @return string
   *   The compact JWS.
   */
  protected function makeToken(array $claimOverrides = [], ?string $kid = NULL): string {
    $header = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid ?? self::KID];
    $claims = $claimOverrides + [
      'iss' => self::ISSUER,
      'aud' => self::CLIENT_ID,
      'exp' => time() + 600,
      'iat' => time(),
      'sub' => 'uuid-123',
    ];
    $signingInput = $this->b64url(json_encode($header)) . '.' . $this->b64url(json_encode($claims));
    openssl_sign($signingInput, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);
    return $signingInput . '.' . $this->b64url($signature);
  }

  /**
   * Base64url-encode.
   */
  protected function b64url(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
  }

  /**
   * Base64url-decode.
   */
  protected function b64urlDecode(string $data): string {
    $b64 = strtr($data, '-_', '+/');
    $pad = strlen($b64) % 4;
    if ($pad) {
      $b64 .= str_repeat('=', 4 - $pad);
    }
    return base64_decode($b64);
  }

}
