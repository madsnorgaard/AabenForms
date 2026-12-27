<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_digital_post_beskedfordeler\Kernel;

use Drupal\aabenforms_case\Entity\AabenformsCase;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests linking a sent letter to its case so a receipt can find it.
 */
#[Group('aabenforms_digital_post')]
class RecordDigitalPostRefActionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'options',
    'key',
    'encrypt',
    'real_aes',
    'domain',
    'modeler_api',
    'eca',
    'webform',
    'aabenforms_core',
    'aabenforms_case',
    'aabenforms_digital_post',
    'aabenforms_digital_post_beskedfordeler',
  ];

  /**
   * The case the letter belongs to.
   */
  private AabenformsCase $case;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('aabenforms_case');
    $this->installSchema('aabenforms_digital_post', ['aabenforms_digital_post_log']);
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    $this->container->get('module_handler')->loadInclude('aabenforms_digital_post_beskedfordeler', 'install');
    _aabenforms_digital_post_beskedfordeler_install_log_columns();
    $this->case = AabenformsCase::create(['case_type' => 'merudgifter', 'status' => 'afgoerelse']);
    $this->case->save();
  }

  /**
   * A recorded letter is pending until its receipt closes it with an audit row.
   */
  #[DataProvider('provideOutcomes')]
  public function testReceiptFindsRecordedCase(string $outcome, string $auditStatus): void {
    $firstRevision = $this->case->getRevisionId();
    $this->record((string) $this->case->id(), 'tx-1');

    $case = $this->reload();
    $this->assertSame('tx-1', $case->get('digital_post_tx')->value);
    $this->assertSame('pending', $case->get('digital_post_receipt_status')->value);
    $this->assertNotSame($firstRevision, $case->getRevisionId());

    $this->container->get('aabenforms_digital_post_beskedfordeler.receipt_handler')->handle('tx-1', $outcome);

    $this->assertSame($outcome, $this->reload()->get('digital_post_receipt_status')->value);
    $audit = $this->container->get('database')->select('aabenforms_audit_log', 'a')
      ->fields('a', ['status', 'context'])
      ->condition('action', 'digital_post_receipt')
      ->execute()->fetchAssoc();
    $this->assertSame($auditStatus, $audit['status']);
    $this->assertSame(['transaction_id' => 'tx-1'], json_decode($audit['context'], TRUE));
  }

  /**
   * Data provider for testReceiptFindsRecordedCase().
   */
  public static function provideOutcomes(): array {
    return ['delivered' => ['delivered', 'success'], 'failed' => ['failed', 'failure']];
  }

  /**
   * A repeated flow keeps the first reference.
   */
  public function testExistingReferenceIsKept(): void {
    $this->record((string) $this->case->id(), 'tx-1');
    $revision = $this->reload()->getRevisionId();

    $this->record((string) $this->case->id(), 'tx-2');

    $this->assertSame('tx-1', $this->reload()->get('digital_post_tx')->value);
    $this->assertSame($revision, $this->reload()->getRevisionId());
  }

  /**
   * A missing case or transaction id is a failed step and changes nothing.
   */
  #[DataProvider('provideMissingInput')]
  public function testMissingInputFails(string $caseId, string $transactionId): void {
    $this->record($caseId, $transactionId);

    $steps = $this->container->get('aabenforms_core.workflow_execution_collector')->getSteps();
    $this->assertSame(['failed'], array_column($steps, 'status'));
    $this->assertNull($this->reload()->get('digital_post_tx')->value);
  }

  /**
   * Data provider for testMissingInputFails(). The only case has id 1.
   */
  public static function provideMissingInput(): array {
    return ['no transaction' => ['1', ''], 'no case id' => ['', 'tx-1'], 'unknown case' => ['99999', 'tx-1']];
  }

  /**
   * Runs the action with the given token values.
   */
  private function record(string $caseId, string $transactionId): void {
    $tokens = $this->container->get('eca.token_services');
    $tokens->addTokenData('case_id', $caseId);
    $tokens->addTokenData('digital_post_result', ['transaction_id' => $transactionId]);
    $this->container->get('plugin.manager.action')
      ->createInstance('aabenforms_case_record_digital_post')
      ->execute();
  }

  /**
   * Reloads the case from storage.
   */
  private function reload(): AabenformsCase {
    return $this->container->get('entity_type.manager')->getStorage('aabenforms_case')->loadUnchanged($this->case->id());
  }

}
