<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_digital_post_session_inbox\Kernel;

use Drupal\aabenforms_digital_post_session_inbox\Controller\SessionInboxController;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests which letters the citizen inbox endpoint returns, and to whom.
 */
#[Group('aabenforms_digital_post')]
class SessionInboxControllerTest extends KernelTestBase {

  private const FREJA_CPR = '0101904521';
  private const LARS_CPR = '0803755210';
  private const FREJA_SESSION = 'wf_session_freja';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'key',
    'encrypt',
    'real_aes',
    'domain',
    'externalauth',
    'openid_connect',
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_digital_post',
    'aabenforms_digital_post_session_inbox',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    $this->installSchema('aabenforms_digital_post', ['aabenforms_digital_post_log']);
    $this->container->get('aabenforms_mitid.session_manager')
      ->storeSession(self::FREJA_SESSION, ['cpr' => '010190-4521']);
  }

  /**
   * A citizen sees only letters addressed to their own CPR.
   */
  public function testCitizenSeesOnlyOwnLetters(): void {
    $this->letter('tx-freja', self::FREJA_CPR);
    $this->letter('tx-lars', self::LARS_CPR);
    $this->letter('tx-company', self::FREJA_CPR, ['recipient_type' => 'cvr']);

    $response = $this->request(self::FREJA_SESSION);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['tx-freja'], $this->transactionIds($response));
    $this->assertStringNotContainsString(self::FREJA_CPR, $response->getContent());
    $this->assertStringNotContainsString(hash('sha256', 'cpr:' . self::FREJA_CPR), $response->getContent());
    $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
  }

  /**
   * Without a live session in the Authorization header there are no letters.
   */
  public function testNoLettersWithoutLiveSession(): void {
    $this->letter('tx-freja', self::FREJA_CPR);
    $sessions = $this->container->get('keyvalue.expirable')->get('aabenforms_mitid_sessions');
    $sessions->set('wf_session_expired', ['cpr' => self::FREJA_CPR, 'expires_at' => 1]);
    $sessions->set('wf_session_no_cpr', ['expires_at' => PHP_INT_MAX]);

    $this->assertSame([], $this->transactionIds($this->request(NULL)));
    $this->assertSame([], $this->transactionIds($this->request(NULL, ['session' => self::FREJA_SESSION])));
    $this->assertSame([], $this->transactionIds($this->request('wf_session_unknown')));
    $this->assertSame([], $this->transactionIds($this->request('wf_session_expired')));
    $this->assertSame([], $this->transactionIds($this->request('wf_session_no_cpr')));
  }

  /**
   * The newest letters come first and the limit stays between 1 and 20.
   */
  public function testNewestFirstWithinLimit(): void {
    for ($i = 1; $i <= 21; $i++) {
      $this->letter("tx-$i", self::FREJA_CPR, ['created' => 1000 + $i]);
    }

    $this->assertSame(['tx-21', 'tx-20'], $this->transactionIds($this->request(self::FREJA_SESSION, ['limit' => 2])));
    $this->assertCount(5, $this->transactionIds($this->request(self::FREJA_SESSION)));
    $this->assertCount(5, $this->transactionIds($this->request(self::FREJA_SESSION, ['limit' => -1])));
    $this->assertCount(20, $this->transactionIds($this->request(self::FREJA_SESSION, ['limit' => 500])));
  }

  /**
   * Script in a letter body is removed; a physical letter is marked as such.
   */
  public function testLetterContent(): void {
    $this->letter('tx-html', self::FREJA_CPR, [
      'channel' => 'physical',
      'payload' => json_encode(['body' => '<p onclick="x()">Hej</p><script>x()</script>']),
    ]);
    $this->letter('tx-no-body', self::FREJA_CPR, ['created' => 1, 'payload' => 'not json']);

    [$html, $noBody] = json_decode($this->request(self::FREJA_SESSION)->getContent(), TRUE)['data'];

    $this->assertSame('<p>Hej</p>x()', $html['body_html']);
    $this->assertSame('physical', $html['channel']);
    $this->assertSame('Afgørelse', $html['subject']);
    $this->assertSame('success', $html['status']);
    $this->assertSame(1000, $html['created']);
    $this->assertSame('', $noBody['body_html']);
    $this->assertSame('digital', $noBody['channel']);
  }

  /**
   * Requests the inbox.
   */
  private function request(?string $session, array $query = []): Response {
    $request = Request::create('/api/digital-post/recent', 'GET', $query);
    if ($session !== NULL) {
      $request->headers->set('Authorization', 'Bearer ' . $session);
    }
    return SessionInboxController::create($this->container)->getRecent($request);
  }

  /**
   * The transaction ids in a response, in order.
   */
  private function transactionIds(Response $response): array {
    return array_column(json_decode($response->getContent(), TRUE)['data'], 'transaction_id');
  }

  /**
   * Logs a sent letter.
   */
  private function letter(string $transactionId, string $cpr, array $fields = []): void {
    $this->container->get('database')->insert('aabenforms_digital_post_log')->fields($fields + [
      'transaction_id' => $transactionId,
      'mode' => 'fake_db',
      'channel' => 'digital',
      'recipient_type' => 'cpr',
      'recipient_identifier_hash' => hash('sha256', 'cpr:' . $cpr),
      'sender_cvr' => '12345678',
      'subject' => 'Afgørelse',
      'status' => 'success',
      'payload' => '{}',
      'created' => 1000,
    ])->execute();
  }

}
