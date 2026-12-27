<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Service;

use Drupal\aabenforms_core\Family\FamilyRelationsLookupInterface;
use Drupal\aabenforms_workflows\Service\SchoolTransferCaseView;
use Drupal\Core\Session\UserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\aabenforms_workflows\Traits\CprEncryptionProfileTrait;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;

/**
 * Tests what the school transfer read model shows after a decision.
 *
 * SchoolTransferReceiptTest covers who may see the receipt and the staff list.
 *
 * @group aabenforms_workflows
 */
class SchoolTransferCaseViewTest extends KernelTestBase {

  use CprEncryptionProfileTrait;

  protected const FREJA_CPR = '0101904521';
  protected const LARS_CPR = '0803755210';
  protected const EMIL_CPR = '0109182345';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'options',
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
    'aabenforms_case',
    'aabenforms_workflows',
    'aabenforms_digital_post',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installEntitySchema('aabenforms_case');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('aabenforms_digital_post', ['aabenforms_digital_post_log']);
    $this->createCprEncryptionProfile();
    $elements = '';
    $keys = [
      'applicant_cpr',
      'parent2_cpr',
      'child_cpr',
      'target_school',
      'parent1_status',
      'parent2_status',
      'caseworker_status',
    ];
    foreach ($keys as $key) {
      $elements .= "$key:\n  '#type': textfield\n  '#title': $key\n";
    }
    foreach (['school_transfer', 'other_form'] as $id) {
      Webform::create(['id' => $id, 'title' => $id, 'elements' => $elements])->save();
    }
  }

  /**
   * The receipt names only parents whose letter for this decision went out.
   */
  public function testReceiptListsWhoGotTheDecisionLetter(): void {
    $submission = $this->submission();
    $decided = 1780000000;
    $this->container->get('entity_type.manager')->getStorage('aabenforms_case')->create([
      'title' => 'Skoleskift',
      'case_type' => 'skoleskift',
      'submission_ref' => $submission->id(),
      'afgoerelse_type' => 'medhold',
      'afgoerelse_dato' => $decided,
      'klagefrist' => gmmktime(12, 0, 0, 7, 1, 2026),
    ])->save();

    // A decision letter from an earlier case, and another letter in this one.
    $this->letter(self::FREJA_CPR, SchoolTransferCaseView::DECISION_LETTER_SUBJECT, $decided - 86400);
    $this->letter(self::FREJA_CPR, 'Kvittering', $decided + 10);
    $this->letter(self::LARS_CPR, SchoolTransferCaseView::DECISION_LETTER_SUBJECT, $decided + 10);

    $receipt = $this->view()->receipt($submission);
    $this->assertSame('decided', $receipt['stage']);
    $this->assertSame('medhold', $receipt['afgoerelse_type']);
    $this->assertSame('2026-07-01', $receipt['klagefrist']);
    $this->assertSame(['Lars Andersen'], $receipt['decision_letters_sent_to']);

    $this->letter(self::FREJA_CPR, SchoolTransferCaseView::DECISION_LETTER_SUBJECT, $decided + 20);
    $this->assertSame(['Freja Nielsen', 'Lars Andersen'], $this->view()->receipt($submission)['decision_letters_sent_to']);
  }

  /**
   * The leader's list holds only co-signed, undecided transfers to their school.
   */
  public function testAwaitingDecision(): void {
    $this->config('aabenforms_workflows.org_chart')->set('employees', [
      'E1003' => ['name' => 'Skoleleder', 'account_name' => 'skoleleder', 'institution_numbers' => ['751104']],
    ])->save();
    $ready = $this->submission();
    $newer = $this->submission(['caseworker_status' => 'pending']);
    $this->submission(['parent2_status' => 'pending']);
    $this->submission(['parent1_status' => '']);
    $this->submission(['caseworker_status' => 'approved']);
    $this->submission(['caseworker_status' => 'rejected']);
    $this->submission(['target_school' => '999999']);
    $this->submission([], 'other_form');

    $listed = $this->view()->awaitingDecision(new UserSession(['uid' => 7, 'name' => 'skoleleder']));
    $this->assertSame([(int) $newer->id(), (int) $ready->id()], array_map(static fn ($s) => (int) $s->id(), $listed));
  }

  /**
   * The co-signer is found by full CPR only, however it is written.
   */
  public function testFindCoSignedBy(): void {
    $submission = $this->submission();
    $this->assertEquals($submission->id(), $this->view()->findCoSignedBy('080375-5210')?->id());
    $this->assertNull($this->view()->findCoSignedBy(self::FREJA_CPR)?->id(), 'The applicant is not the co-signer');
    $this->assertNull($this->view()->findCoSignedBy('080375')?->id());
    $this->assertNull($this->view()->findCoSignedBy('')?->id());

    $this->submission([], 'other_form');
    $this->assertEquals($submission->id(), $this->view()->findCoSignedBy(self::LARS_CPR)?->id());
    $this->submission(['parent2_status' => 'pending']);
    $this->assertNull($this->view()->findCoSignedBy(self::LARS_CPR)?->id(), 'The newest application is not co-signed yet');
  }

  /**
   * The receipt still works when the family registry is down.
   */
  public function testReceiptWithoutRegistry(): void {
    $registry = $this->createMock(FamilyRelationsLookupInterface::class);
    $registry->method('guardiansOf')->willThrowException(new \RuntimeException('down'));
    $this->container->set('aabenforms_core.family_lookup', $registry);

    $receipt = $this->view()->receipt($this->submission());
    $this->assertSame('awaiting_decision', $receipt['stage']);
    $this->assertSame([], $receipt['signed_by']);
  }

  /**
   * The service under test.
   */
  protected function view(): SchoolTransferCaseView {
    return $this->container->get('aabenforms_workflows.school_transfer_case_view');
  }

  /**
   * Saves a co-signed application from Freja and Lars for Emil.
   */
  protected function submission(array $data = [], string $webform = 'school_transfer'): WebformSubmission {
    $submission = WebformSubmission::create([
      'webform_id' => $webform,
      'data' => $data + [
        'applicant_cpr' => self::FREJA_CPR,
        'parent2_cpr' => self::LARS_CPR,
        'child_cpr' => self::EMIL_CPR,
        'target_school' => '751104',
        'parent1_status' => 'complete',
        'parent2_status' => 'complete',
      ],
    ]);
    $submission->save();
    return $submission;
  }

  /**
   * Logs a letter to a CPR as the Digital Post module does.
   */
  protected function letter(string $cpr, string $subject, int $created): void {
    $this->container->get('database')->insert('aabenforms_digital_post_log')->fields([
      'transaction_id' => $this->container->get('uuid')->generate(),
      'mode' => 'fake_db',
      'recipient_type' => 'cpr',
      'recipient_identifier_hash' => hash('sha256', 'cpr:' . $cpr),
      'sender_cvr' => '12345678',
      'subject' => $subject,
      'status' => 'success',
      'payload' => '{}',
      'created' => $created,
    ])->execute();
  }

}
