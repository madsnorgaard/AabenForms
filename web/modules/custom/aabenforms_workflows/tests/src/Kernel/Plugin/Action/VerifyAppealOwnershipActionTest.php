<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Plugin\Action;

use Drupal\aabenforms_case\Entity\AabenformsCase;
use Drupal\aabenforms_workflows\Service\AppealOwnershipVerifier;
use Drupal\encrypt\Entity\EncryptionProfile;
use Drupal\key\Entity\Key;

/**
 * @coversDefaultClass \Drupal\aabenforms_workflows\Plugin\Action\VerifyAppealOwnershipAction
 *
 * @group aabenforms_workflows
 */
class VerifyAppealOwnershipActionTest extends WorkflowActionKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['real_aes'];

  protected const FREJA_CPR = '0101904521';
  protected const LARS_CPR = '0803755210';

  protected const CONFIGURATION = [
    'case_id_token' => '[case_id]',
    'workflow_id_token' => 'workflow_id_klage',
    'result_token' => 'appeal_ownership',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('aabenforms_case');
    // The applicant CPR is encrypted at rest, as in production.
    Key::create([
      'id' => 'aabenforms_cpr_test',
      'label' => 'CPR test key',
      'key_type' => 'encryption',
      'key_type_settings' => ['key_size' => '256'],
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => base64_encode(random_bytes(32)), 'base64_encoded' => TRUE],
      'key_input' => 'none',
    ])->save();
    EncryptionProfile::create([
      'id' => 'aabenforms_aes256',
      'label' => 'AES 256',
      'encryption_method' => 'real_aes',
      'encryption_key' => 'aabenforms_cpr_test',
    ])->save();
    $submission = $this->submit(['applicant_cpr' => self::FREJA_CPR]);
    $case = AabenformsCase::create(['title' => 'Test', 'submission_ref' => $submission->id()]);
    $case->save();
    $this->setTokens(['case_id' => (string) $case->id()]);

    $sessions = $this->container->get('aabenforms_mitid.session_manager');
    $sessions->storeSession('wf_freja', ['cpr' => self::FREJA_CPR]);
    $sessions->storeSession('wf_lars', ['cpr' => self::LARS_CPR]);
    $sessions->storeSession('wf_representative', [
      'cpr' => self::LARS_CPR,
      'representations' => [
        ['cpr' => self::FREJA_CPR, 'name' => 'Freja', 'basis' => 'fuldmagt', 'scopes' => ['klage']],
      ],
    ]);
    $sessions->storeSession('wf_other_scope', [
      'cpr' => self::LARS_CPR,
      'representations' => [
        ['cpr' => self::FREJA_CPR, 'name' => 'Freja', 'basis' => 'fuldmagt', 'scopes' => ['friplads']],
      ],
    ]);
  }

  /**
   * Only a party to the case, or their representative, passes the gate.
   *
   * @dataProvider appellants
   * @covers ::execute
   */
  public function testOnlyThePartyPasses(string $workflow_id, bool $allowed): void {
    $this->setTokens(['workflow_id_klage' => $workflow_id]);
    $this->runAction('aabenforms_verify_appeal_ownership', self::CONFIGURATION);
    $this->assertGate($allowed);
  }

  /**
   * Data provider for testOnlyThePartyPasses().
   */
  public static function appellants(): array {
    return [
      'the applicant' => ['wf_freja', TRUE],
      'a representative' => ['wf_representative', TRUE],
      'a representative in other matters' => ['wf_other_scope', FALSE],
      'someone else' => ['wf_lars', FALSE],
      'an unknown session' => ['wf_unknown', FALSE],
      'no session' => ['', FALSE],
    ];
  }

  /**
   * The party is denied when the case is missing or does not exist.
   *
   * @dataProvider unresolvableCases
   * @covers ::execute
   */
  public function testUnresolvableCaseIsDenied(string $case_id): void {
    $this->setTokens(['case_id' => $case_id, 'workflow_id_klage' => 'wf_freja']);
    $this->runAction('aabenforms_verify_appeal_ownership', self::CONFIGURATION);
    $this->assertGate(FALSE);
  }

  /**
   * Data provider for testUnresolvableCaseIsDenied().
   */
  public static function unresolvableCases(): array {
    return ['missing' => [''], 'unknown' => ['999']];
  }

  /**
   * The session id comes from the payload or the browser session, not the URL.
   *
   * @covers ::resolveWorkflowId
   */
  public function testWhereTheSessionIdIsReadFrom(): void {
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $request->query->set('workflow_id', 'wf_freja');
    $request->query->set('aabenforms_workflow_id', 'wf_freja');
    $this->runAction('aabenforms_verify_appeal_ownership', self::CONFIGURATION);
    $this->assertGate(FALSE);

    $request->getSession()->start();
    $request->getSession()->set('mitid_workflow_id', 'wf_freja');
    $this->runAction('aabenforms_verify_appeal_ownership', self::CONFIGURATION);
    $this->assertGate(TRUE);

    // The submitted payload names the current login, so it wins.
    $request->attributes->set('aabenforms_workflow_id', 'wf_lars');
    $this->runAction('aabenforms_verify_appeal_ownership', self::CONFIGURATION);
    $this->assertGate(FALSE);
  }

  /**
   * An error during verification overwrites an earlier pass.
   *
   * @covers ::execute
   */
  public function testErrorIsDenied(): void {
    $verifier = $this->createMock(AppealOwnershipVerifier::class);
    $verifier->method('verify')->willThrowException(new \RuntimeException('Storage down'));
    $this->container->set('aabenforms_workflows.appeal_ownership_verifier', $verifier);
    $this->setTokens(['appeal_ownership' => TRUE, 'appeal_ownership_status' => 'verified']);
    $this->runAction('aabenforms_verify_appeal_ownership', self::CONFIGURATION);
    $this->assertGate(FALSE);
  }

  /**
   * Asserts the outcome the way the flow's gate condition reads it.
   */
  protected function assertGate(bool $allowed): void {
    $status = $this->container->get('eca.token_services')->replaceClear('[appeal_ownership_status]');
    $this->assertSame($allowed ? 'verified' : 'failed', (string) $status);
  }

  /**
   * Adds ECA tokens.
   */
  protected function setTokens(array $tokens): void {
    foreach ($tokens as $name => $value) {
      $this->container->get('eca.token_services')->addTokenData($name, $value);
    }
  }

}
