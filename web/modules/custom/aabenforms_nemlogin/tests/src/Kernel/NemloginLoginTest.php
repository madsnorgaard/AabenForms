<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_nemlogin\Kernel;

use ColinODell\PsrTestLogger\TestLogger;
use Drupal\aabenforms_nemlogin\Controller\NemloginController;
use Drupal\aabenforms_nemlogin\Service\NemloginSamlAuthenticator;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use OneLogin\Saml2\Utils;
use RobRichards\XMLSecLibs\XMLSecEnc;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests the NemLog-in login against signed and encrypted SAML responses.
 *
 * A throwaway identity provider built from keys generated in the test answers
 * the AuthnRequest the login really sent, so the SAML library validates real
 * signatures, conditions and encryption.
 *
 * @group aabenforms_nemlogin
 * @group identity
 */
class NemloginLoginTest extends KernelTestBase {

  protected const SP = 'https://kommune.example/saml';
  protected const ACS = 'https://kommune.example/nemlogin/acs';
  protected const IDP = 'https://idp.example/saml';
  protected const CPR = '2403482210';
  protected const SPA = 'https://frontend.example';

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
    'aabenforms_nemlogin',
  ];

  /**
   * Generated key pairs, each a [private key, certificate] pair of PEMs.
   */
  protected static array $pairs = [];

  /**
   * The server variables as they were before the test.
   */
  protected array $savedServer;

  /**
   * The CORS origin as it was before the test.
   */
  protected string|false $savedOrigin;

  /**
   * Collects log messages, which carry the reason a response was refused.
   */
  protected TestLogger $logger;

  /**
   * The citizen's browser session.
   */
  protected Session $browser;

  /**
   * {@inheritdoc}
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    foreach (['sp', 'idp', 'stranger'] as $name) {
      $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $csr = openssl_csr_new(['commonName' => $name . '.example'], $key);
      openssl_x509_export(openssl_csr_sign($csr, NULL, $key, 1), $certificate);
      openssl_pkey_export($key, $private);
      self::$pairs[$name] = [$private, $certificate];
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function tearDownAfterClass(): void {
    self::$pairs = [];
    parent::tearDownAfterClass();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    foreach (['nemlogin_key' => self::$pairs['sp'][0], 'nemlogin_cert' => self::$pairs['sp'][1]] as $id => $pem) {
      Key::create([
        'id' => $id,
        'label' => $id,
        'key_type' => 'authentication',
        'key_provider' => 'config',
        'key_provider_settings' => ['key_value' => $pem],
        'key_input' => 'none',
      ])->save();
    }
    $this->config('aabenforms_nemlogin.settings')->setData([
      'enabled' => TRUE,
      'strict' => TRUE,
      'sp_entity_id' => self::SP,
      'acs_url' => self::ACS,
      'slo_url' => 'https://kommune.example/nemlogin/slo',
      'idp_entity_id' => self::IDP,
      'idp_sso_url' => 'https://idp.example/sso',
      'idp_slo_url' => 'https://idp.example/slo',
      'idp_cert' => self::$pairs['idp'][1],
      'sp_cert_key' => 'nemlogin_cert',
      'sp_private_key_key' => 'nemlogin_key',
      'required_assurance_level' => 'substantial',
    ])->save();

    $this->logger = new TestLogger();
    $this->container->get('logger.factory')->addLogger($this->logger);
    $this->browser = new Session(new MockArraySessionStorage());

    // The SAML library reads the URL it is served on from $_SERVER.
    $this->savedServer = $_SERVER;
    $_SERVER['HTTP_HOST'] = 'kommune.example';
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['REQUEST_URI'] = '/nemlogin/acs';
    unset($_SERVER['QUERY_STRING'], $_SERVER['SERVER_PORT']);
    $this->savedOrigin = getenv('CORS_ALLOW_ORIGIN');
    putenv('CORS_ALLOW_ORIGIN=' . self::SPA);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $_SERVER = $this->savedServer;
    putenv($this->savedOrigin === FALSE ? 'CORS_ALLOW_ORIGIN' : 'CORS_ALLOW_ORIGIN=' . $this->savedOrigin);
    parent::tearDown();
  }

  /**
   * Calls the login route.
   */
  protected function login(array $query = []): Response {
    $request = Request::create('https://kommune.example/nemlogin/login', 'GET', $query);
    $request->setSession($this->browser);
    return NemloginController::create($this->container)->login($request);
  }

  /**
   * Starts a login and returns what the identity provider received.
   *
   * @return array
   *   The AuthnRequest element and the RelayState.
   */
  protected function startLogin(array $query = []): array {
    $response = $this->login($query);
    $this->assertSame(302, $response->getStatusCode());
    $location = (string) $response->headers->get('Location');
    $this->assertStringStartsWith('https://idp.example/sso?', $location);
    parse_str((string) parse_url($location, PHP_URL_QUERY), $sent);
    return [simplexml_load_string(gzinflate(base64_decode($sent['SAMLRequest']))), $sent['RelayState']];
  }

  /**
   * Posts a SAML response to the assertion consumer service.
   */
  protected function post(string $samlResponse, string $relayState): Response {
    $request = Request::create(self::ACS, 'POST', array_filter([
      'SAMLResponse' => $samlResponse,
      'RelayState' => $relayState,
    ]));
    $request->setSession($this->browser);
    return NemloginController::create($this->container)->acs($request);
  }

  /**
   * Builds the identity provider's answer to an AuthnRequest.
   *
   * @param string $requestId
   *   The id of the AuthnRequest that is answered.
   * @param array $override
   *   Values that differ from a correct answer.
   *
   * @return string
   *   The base64 encoded SAMLResponse.
   */
  protected function samlResponse(string $requestId, array $override = []): string {
    $o = $override + [
      'issuer' => self::IDP,
      'audience' => self::SP,
      'destination' => self::ACS,
      'recipient' => self::ACS,
      'from' => -60,
      'until' => 300,
      'cpr' => self::CPR,
      'loa' => 'Substantial',
      'assertion_signer' => 'idp',
      'response_signer' => 'idp',
      'encrypt' => TRUE,
      'tamper' => [],
    ];
    $time = static fn (int $offset): string => gmdate('Y-m-d\TH:i:s\Z', time() + $offset);
    $attributes = '';
    foreach (array_filter([
      NemloginSamlAuthenticator::ATTR_CPR => $o['cpr'],
      NemloginSamlAuthenticator::ATTR_NSIS_LOA => 'https://data.gov.dk/concept/core/nsis/loa/' . $o['loa'],
      NemloginSamlAuthenticator::ATTR_FULL_NAME => 'Test Testesen',
    ]) as $name => $value) {
      $attributes .= "<saml:Attribute Name=\"$name\"><saml:AttributeValue>$value</saml:AttributeValue></saml:Attribute>";
    }
    $assertion = '<saml:Assertion xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_' . bin2hex(random_bytes(16)) . '" Version="2.0" IssueInstant="' . $time(0) . '">'
      . "<saml:Issuer>{$o['issuer']}</saml:Issuer>"
      . '<saml:Subject><saml:NameID Format="urn:oasis:names:tc:SAML:2.0:nameid-format:persistent">person-uuid</saml:NameID>'
      . '<saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer">'
      . "<saml:SubjectConfirmationData InResponseTo=\"$requestId\" Recipient=\"{$o['recipient']}\" NotOnOrAfter=\"{$time($o['until'])}\"/>"
      . '</saml:SubjectConfirmation></saml:Subject>'
      . "<saml:Conditions NotBefore=\"{$time($o['from'])}\" NotOnOrAfter=\"{$time($o['until'])}\">"
      . "<saml:AudienceRestriction><saml:Audience>{$o['audience']}</saml:Audience></saml:AudienceRestriction></saml:Conditions>"
      . "<saml:AuthnStatement AuthnInstant=\"{$time(0)}\" SessionIndex=\"_session\"><saml:AuthnContext>"
      . '<saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:X509</saml:AuthnContextClassRef>'
      . '</saml:AuthnContext></saml:AuthnStatement>'
      . "<saml:AttributeStatement>$attributes</saml:AttributeStatement></saml:Assertion>";
    if ($o['assertion_signer']) {
      $assertion = Utils::addSign($assertion, ...self::$pairs[$o['assertion_signer']]);
    }
    $assertion = strtr($assertion, $o['tamper']);

    $document = new \DOMDocument();
    $document->loadXML('<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_' . bin2hex(random_bytes(16)) . '" Version="2.0"'
      . " IssueInstant=\"{$time(0)}\" Destination=\"{$o['destination']}\" InResponseTo=\"$requestId\"><saml:Issuer>{$o['issuer']}</saml:Issuer>"
      . '<samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status></samlp:Response>');
    $inner = new \DOMDocument();
    $inner->loadXML($assertion);
    if ($o['assertion_signer']) {
      // The schema wants the signature right after the issuer, but the helper
      // only puts it there for whole messages.
      $signature = $inner->documentElement->firstChild;
      $inner->documentElement->insertBefore($signature, $signature->nextSibling->nextSibling);
    }
    $node = $document->importNode($inner->documentElement, TRUE);
    if ($o['encrypt']) {
      $sessionKey = new XMLSecurityKey(XMLSecurityKey::AES256_GCM);
      $sessionKey->generateSessionKey();
      $spKey = new XMLSecurityKey(XMLSecurityKey::RSA_OAEP_MGF1P, ['type' => 'public']);
      $spKey->loadKey(self::$pairs['sp'][1], FALSE, TRUE);
      $wrapper = $document->documentElement->appendChild($document->createElementNS('urn:oasis:names:tc:SAML:2.0:assertion', 'saml:EncryptedAssertion'));
      $wrapper->appendChild($node);
      $encryption = new XMLSecEnc();
      $encryption->setNode($node);
      $encryption->type = XMLSecEnc::Element;
      $encryption->encryptKey($spKey, $sessionKey);
      $encryption->encryptNode($sessionKey);
    }
    else {
      $document->documentElement->appendChild($node);
    }
    $xml = (string) $document->saveXML();
    if ($o['response_signer']) {
      $xml = Utils::addSign($xml, ...self::$pairs[$o['response_signer']]);
    }
    return base64_encode($xml);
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
   * A correct response signs the citizen in on this site.
   */
  public function testLoginCreatesSession(): void {
    [$authnRequest, $relayState] = $this->startLogin(['return_url' => '/form/klage?step=2']);
    $this->assertSame(self::ACS, (string) $authnRequest['AssertionConsumerServiceURL']);
    $this->assertStringContainsString('nsis/loa/Substantial', $authnRequest->asXML());

    $response = $this->post($this->samlResponse((string) $authnRequest['ID']), $relayState);

    $this->assertSame('/form/klage?step=2', $response->headers->get('Location'));
    $workflowId = $this->browser->get('mitid_workflow_id');
    $this->assertMatchesRegularExpression('/^wf_[a-f0-9]{32}$/', $workflowId);
    $this->assertTrue($this->browser->get('mitid_authenticated'));
    $session = $this->container->get('aabenforms_identity.session_manager')->getSession($workflowId);
    $this->assertSame(self::CPR, $session['cpr']);
    $this->assertSame('substantial', $session['assurance_level']);
  }

  /**
   * The frontend gets a one-time code, never the session id, in the URL.
   */
  public function testFrontendGetsCodeInsteadOfSessionId(): void {
    $verifier = str_repeat('v', 50);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, TRUE)), '+/', '-_'), '=');
    [$authnRequest, $relayState] = $this->startLogin([
      'return_url' => self::SPA . '/demo',
      'client_challenge' => $challenge,
    ]);
    $location = (string) $this->post($this->samlResponse((string) $authnRequest['ID']), $relayState)->headers->get('Location');

    $this->assertStringStartsWith(self::SPA . '/demo?code=', $location);
    $workflowId = $this->browser->get('mitid_workflow_id');
    $this->assertStringNotContainsString($workflowId, $location);
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $this->assertSame($workflowId, $this->container->get('aabenforms_core.login_handoff')->redeem($query['code'], $verifier));
  }

  /**
   * The frontend cannot start a login without a challenge.
   */
  public function testFrontendLoginNeedsChallenge(): void {
    $this->assertSame(400, $this->login(['return_url' => self::SPA . '/demo'])->getStatusCode());
    $this->assertSame(400, $this->login(['return_url' => self::SPA . '/demo', 'client_challenge' => 'short'])->getStatusCode());
  }

  /**
   * A response that fails one check never creates a session.
   *
   * @dataProvider refusedResponseProvider
   */
  public function testInvalidResponseIsRefused(array $override, string $reason): void {
    [$authnRequest, $relayState] = $this->startLogin(['return_url' => '/form/klage']);
    $response = $this->post($this->samlResponse((string) $authnRequest['ID'], $override), $relayState);

    $this->assertSame('/', $response->headers->get('Location'));
    $this->assertNoSession();
    $log = implode("\n", array_map(
      static fn (array $record): string => strtr($record['message'], array_filter($record['context'], 'is_scalar')) . ' ' . ($record['context']['reason'] ?? ''),
      $this->logger->records,
    ));
    $this->assertStringContainsString($reason, $log);
    $this->assertStringNotContainsString(self::CPR, $log);
  }

  /**
   * Provides responses with a single fault, and the logged reason.
   */
  public static function refusedResponseProvider(): array {
    return [
      'issued for another service' => [['audience' => 'https://other.example/saml'], 'Invalid audience'],
      'sent to another address' => [['destination' => 'https://other.example/acs'], 'other.example/acs'],
      'confirmed for another recipient' => [
        ['recipient' => 'https://other.example/acs'],
        'valid SubjectConfirmation was not found',
      ],
      'issued by another provider' => [['issuer' => 'https://other-idp.example'], 'Invalid issuer'],
      'expired' => [['from' => -7200, 'until' => -3600], 'expired'],
      'not valid yet' => [['from' => 3600, 'until' => 7200], 'not yet valid'],
      'response signed with an unknown key' => [['response_signer' => 'stranger'], 'Signature validation failed'],
      'assertion signed with an unknown key' => [['assertion_signer' => 'stranger'], 'Signature validation failed'],
      'CPR changed after signing' => [['tamper' => [self::CPR => '1111111118']], 'Reference validation failed'],
      'unsigned response' => [['response_signer' => NULL], 'Message of the Response is not signed'],
      'unsigned assertion' => [['assertion_signer' => NULL], 'Assertion of the Response is not signed'],
      'assertion sent in the clear' => [['encrypt' => FALSE], 'not encrypted'],
      'assurance level too low' => [['loa' => 'Low'], 'below the required'],
      'no CPR' => [['cpr' => ''], 'no CPR number'],
    ];
  }

  /**
   * A login state is good for one response, and only a known one.
   */
  public function testRelayStateIsSingleUse(): void {
    [$authnRequest, $relayState] = $this->startLogin();
    $samlResponse = $this->samlResponse((string) $authnRequest['ID']);

    foreach (['', str_repeat('0', 32)] as $unknown) {
      $this->assertSame(400, $this->post($samlResponse, $unknown)->getStatusCode());
    }
    $this->assertNoSession();

    $this->assertSame(302, $this->post($samlResponse, $relayState)->getStatusCode());
    $this->browser->clear();
    $this->assertSame(400, $this->post($samlResponse, $relayState)->getStatusCode());
    $this->assertFalse($this->browser->has('mitid_workflow_id'));
  }

  /**
   * A post without a SAML response is a client error.
   */
  public function testMissingSamlResponse(): void {
    [, $relayState] = $this->startLogin();
    $this->assertSame(400, $this->post('', $relayState)->getStatusCode());
    $this->assertNoSession();
  }

  /**
   * After login the citizen is never sent to a foreign site.
   *
   * @dataProvider returnUrlProvider
   */
  public function testReturnUrl(string $returnUrl, string $expected): void {
    [$authnRequest, $relayState] = $this->startLogin(['return_url' => $returnUrl]);
    $response = $this->post($this->samlResponse((string) $authnRequest['ID']), $relayState);
    $this->assertSame($expected, $response->headers->get('Location'));
  }

  /**
   * Provides return URLs and where the citizen must land.
   */
  public static function returnUrlProvider(): array {
    return [
      'foreign site' => ['https://evil.example/', '/'],
      'lookalike of the frontend' => [self::SPA . '.evil.example/', '/'],
      'user info trick' => [self::SPA . '@evil.example/', '/'],
      'protocol relative' => ['//evil.example', '/'],
      'backslash' => ['/\evil.example', '/'],
      'tab' => ["/\t/evil.example", '/'],
      'relative path' => ['form/klage', '/form/klage'],
      'this site' => ['https://kommune.example/form/klage', 'https://kommune.example/form/klage'],
    ];
  }

  /**
   * The rail is closed until a municipality turns it on.
   */
  public function testDisabledRailRefusesLoginAndResponses(): void {
    [$authnRequest, $relayState] = $this->startLogin();
    $this->config('aabenforms_nemlogin.settings')->set('enabled', FALSE)->save();

    $this->assertSame(503, $this->login()->getStatusCode());
    $this->assertSame(503, $this->post($this->samlResponse((string) $authnRequest['ID']), $relayState)->getStatusCode());
    $this->assertNoSession();
  }

  /**
   * Without the service's own key no login can start.
   */
  public function testMissingKeyStopsLogin(): void {
    $this->config('aabenforms_nemlogin.settings')->set('sp_private_key_key', 'gone')->save();
    $this->assertSame(500, $this->login()->getStatusCode());
  }

  /**
   * Logout unbinds the citizen from the browser session.
   */
  public function testLogoutUnbindsBrowser(): void {
    $this->browser->set('mitid_workflow_id', 'wf_x');
    $this->browser->set('mitid_authenticated', TRUE);
    $request = Request::create('/nemlogin/slo');
    $request->setSession($this->browser);

    $this->assertSame('/', NemloginController::create($this->container)->slo($request)->headers->get('Location'));
    $this->assertFalse($this->browser->has('mitid_workflow_id'));
    $this->assertFalse($this->browser->has('mitid_authenticated'));
  }

  /**
   * Metadata carries the registered endpoints and never the private key.
   */
  public function testMetadata(): void {
    $response = NemloginController::create($this->container)->metadata();
    $this->assertSame(200, $response->getStatusCode());
    $xml = simplexml_load_string((string) $response->getContent());
    $this->assertSame(self::SP, (string) $xml['entityID']);
    $this->assertStringContainsString('Location="' . self::ACS . '"', (string) $response->getContent());
    $this->assertStringNotContainsString('PRIVATE KEY', (string) $response->getContent());

    $this->config('aabenforms_nemlogin.settings')->set('sp_entity_id', '')->save();
    $this->assertSame(500, NemloginController::create($this->container)->metadata()->getStatusCode());
  }

}
