<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Integration;

use Drupal\aabenforms_workflows\Service\ParentCprVerifier;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\aabenforms_workflows\Traits\CprEncryptionProfileTrait;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;

/**
 * Tests a submission two parents must act on, with their own MitID sessions.
 *
 * Uses the real session store, CPR encryption, custody lookup (demo registry)
 * and audit log; ParentCprVerifierTest covers the branches with mocks.
 *
 * @group aabenforms_workflows
 * @group integration
 */
class MultiPartyWorkflowTest extends KernelTestBase {

  use CprEncryptionProfileTrait;

  protected const FREJA_CPR = '0101904521';
  protected const LARS_CPR = '0803755210';
  protected const SOFIE_CPR = '2506924015';
  protected const EMIL_CPR = '0109182345';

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
    'modeler_api',
    'eca',
    'eca_content',
    'webform',
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_workflows',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    $this->createCprEncryptionProfile();

    $elements = '';
    foreach (['parent1_cpr', 'parent2_cpr', 'child_cpr'] as $key) {
      $elements .= "$key:\n  '#type': textfield\n  '#title': $key\n";
    }
    Webform::create(['id' => 'two_parents', 'title' => 'Two parents', 'elements' => $elements])->save();

    $sessions = $this->container->get('aabenforms_mitid.session_manager');
    foreach (['freja' => self::FREJA_CPR, 'lars' => self::LARS_CPR, 'sofie' => self::SOFIE_CPR] as $name => $cpr) {
      $sessions->storeSession('wf_' . $name, ['cpr' => $cpr, 'name' => $name]);
    }
  }

  /**
   * Each parent can only sign for themselves.
   */
  public function testDualParentWorkflow(): void {
    $submission = $this->submission(self::FREJA_CPR, self::LARS_CPR);
    $this->assertStringNotContainsString(self::LARS_CPR, $submission->getElementData('parent2_cpr'), 'Stored encrypted');

    $this->assertSame(ParentCprVerifier::RESULT_MATCH, $this->verify($submission, 1, 'wf_freja'));
    $this->assertSame(ParentCprVerifier::RESULT_MATCH, $this->verify($submission, 2, 'wf_lars'));
    $this->assertSame(ParentCprVerifier::RESULT_MISMATCH, $this->verify($submission, 2, 'wf_freja'));
    $this->assertSame(ParentCprVerifier::RESULT_MISMATCH, $this->verify($submission, 1, 'wf_lars'));
  }

  /**
   * A signed-out parent's session id no longer signs anything.
   */
  public function testDeletedSessionCannotSign(): void {
    $submission = $this->submission(self::FREJA_CPR, self::LARS_CPR);
    $this->container->get('aabenforms_mitid.session_manager')->deleteSession('wf_lars');
    $this->assertSame(ParentCprVerifier::RESULT_MISSING_MITID_CPR, $this->verify($submission, 2, 'wf_lars'));
  }

  /**
   * On a custody-gated form the named parent must also hold custody.
   */
  public function testCustodyGateUsesTheRegistry(): void {
    // Sofie is named on the form, but has no custody of Emil.
    $submission = $this->submission(self::FREJA_CPR, self::SOFIE_CPR);
    $this->assertSame(ParentCprVerifier::RESULT_MATCH, $this->verify($submission, 2, 'wf_sofie'));

    $this->config('aabenforms_workflows.settings')->set('custody_gated_forms', ['two_parents'])->save();
    $this->assertSame(ParentCprVerifier::RESULT_MATCH, $this->verify($submission, 1, 'wf_freja'));
    $this->assertSame(ParentCprVerifier::RESULT_NO_CUSTODY, $this->verify($submission, 2, 'wf_sofie'));
  }

  /**
   * A refused signature leaves an audit row without any raw CPR.
   */
  public function testRefusedSignatureIsAuditedWithoutCpr(): void {
    $this->verify($this->submission(self::FREJA_CPR, self::LARS_CPR), 2, 'wf_sofie');
    $rows = $this->container->get('database')->select('aabenforms_audit_log', 'a')
      ->fields('a')
      ->condition('purpose', 'parent_approval_cpr_mismatch')
      ->execute()
      ->fetchAll();
    $this->assertCount(1, $rows);
    $this->assertSame('failure', $rows[0]->status);
    $this->assertSame(hash('sha256', self::SOFIE_CPR), $rows[0]->identifier_hash);
    foreach ([self::SOFIE_CPR, self::LARS_CPR] as $cpr) {
      $this->assertStringNotContainsString($cpr, json_encode($rows));
    }
  }

  /**
   * Saves and reloads a submission naming two parents and Emil.
   */
  protected function submission(string $parent1, string $parent2): WebformSubmission {
    $submission = WebformSubmission::create([
      'webform_id' => 'two_parents',
      'data' => ['parent1_cpr' => $parent1, 'parent2_cpr' => $parent2, 'child_cpr' => self::EMIL_CPR],
    ]);
    $submission->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('webform_submission');
    $storage->resetCache();
    return $storage->load($submission->id());
  }

  /**
   * Runs the approval check for a parent slot and session.
   */
  protected function verify(WebformSubmission $submission, int $parent, string $session): string {
    return $this->container->get('aabenforms_workflows.parent_cpr_verifier')->verify($submission, $parent, $session);
  }

}
