<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_core\Kernel;

use Drupal\aabenforms_core\Service\IdentitySessionManager;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the shared verified-identity session store and its 15-minute expiry.
 */
#[Group('aabenforms_core')]
class IdentitySessionManagerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'encrypt', 'domain', 'aabenforms_core'];

  protected const CPR = '0101904521';

  /**
   * The time the service sees.
   */
  protected int $now;

  /**
   * The service under test.
   */
  protected IdentitySessionManager $sessions;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    // Start at the real time: the keyvalue store applies its own expiry too.
    $this->now = $this->container->get('datetime.time')->getRequestTime();
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturnCallback(fn (): int => $this->now);
    $this->sessions = new IdentitySessionManager(
      $this->container->get('keyvalue.expirable'),
      $time,
      $this->container->get('logger.factory'),
      $this->container->get('aabenforms_core.audit_logger'),
    );
  }

  /**
   * A session is readable for 15 minutes and is then deleted, not just hidden.
   */
  public function testSessionExpires(): void {
    // A caller cannot extend its own session through the payload.
    $this->sessions->storeSession('wf_a', ['cpr' => self::CPR, 'expires_at' => $this->now + 999999]);

    $this->now += 900;
    $this->assertTrue($this->sessions->hasValidSession('wf_a'));
    $this->assertSame(self::CPR, $this->sessions->getCprFromSession('wf_a'));

    $this->now++;
    $this->assertFalse($this->sessions->hasValidSession('wf_a'));
    $this->assertNull($this->sessions->getCprFromSession('wf_a'));
    $this->assertNull($this->sessions->getPersonDataFromSession('wf_a'));
    $this->assertNull($this->container->get('keyvalue.expirable')->get('aabenforms_mitid_sessions')->get('wf_a'));
  }

  /**
   * A handle opens only its own session, and logout leaves the others.
   */
  public function testSessionsAreSeparateAndDeletable(): void {
    $this->sessions->storeSession('wf_a', ['cpr' => self::CPR, 'name' => 'Freja', 'id_token' => 'secret']);
    $this->sessions->storeSession('wf_b', ['name' => 'Lars']);

    $this->assertNull($this->sessions->getSession('wf_'));
    $this->assertNull($this->sessions->getCprFromSession('wf_b'));
    $person = $this->sessions->getPersonDataFromSession('wf_a');
    $this->assertSame([self::CPR, 'Freja', NULL], [$person['cpr'], $person['name'], $person['email']]);
    $this->assertArrayNotHasKey('id_token', $person);

    $this->assertTrue($this->sessions->deleteSession('wf_a'));
    $this->assertNull($this->sessions->getSession('wf_a'));
    $this->assertNotNull($this->sessions->getSession('wf_b'));
  }

  /**
   * Login and logout are audited without the CPR or the bearer handle.
   */
  public function testAuditTrailCarriesNoIdentity(): void {
    $this->sessions->storeSession('wf_a', ['cpr' => self::CPR, 'assurance_level' => 'substantial']);
    $this->sessions->deleteSession('wf_a');

    $rows = $this->container->get('database')->select('aabenforms_audit_log', 'a')->fields('a')->orderBy('id')->execute()->fetchAll();
    $this->assertSame(['identity_session_created', 'identity_session_deleted'], array_column($rows, 'purpose'));
    $this->assertSame(['assurance_level' => 'substantial'], json_decode($rows[0]->context, TRUE));
    $this->assertStringNotContainsString(self::CPR, json_encode($rows));
    $this->assertStringNotContainsString('wf_a', json_encode($rows));
  }

}
