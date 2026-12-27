<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_digital_post_queue\Kernel;

use Drupal\aabenforms_case\Entity\AabenformsCase;
use Drupal\advancedqueue\Entity\Queue;
use Drupal\advancedqueue\Entity\QueueInterface;
use Drupal\advancedqueue\Job;
use Drupal\encrypt\Entity\EncryptionProfile;
use Drupal\KernelTests\KernelTestBase;
use Drupal\key\Entity\Key;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the enqueue action from ECA tokens to the queued and sent letter.
 */
#[Group('aabenforms_digital_post')]
class EnqueueDigitalPostActionTest extends KernelTestBase {

  private const FREJA_CPR = '0101904521';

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
    'eca_content',
    'webform',
    'advancedqueue',
    'aabenforms_core',
    'aabenforms_webform',
    'aabenforms_mitid',
    'aabenforms_case',
    'aabenforms_workflows',
    'aabenforms_digital_post',
    'aabenforms_digital_post_beskedfordeler',
    'aabenforms_digital_post_queue',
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
    $this->installSchema('advancedqueue', ['advancedqueue']);
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log', 'aabenforms_trace']);
    $this->installSchema('aabenforms_digital_post', ['aabenforms_digital_post_log']);
    $this->installConfig(['aabenforms_digital_post', 'aabenforms_digital_post_queue']);
    $this->config('aabenforms_digital_post.settings')->set('sender_cvr', '12345678')->save();
    $this->setToken('citizen_cpr', self::FREJA_CPR);
  }

  /**
   * A citizen letter waits with an encrypted CPR and is sent to that citizen.
   */
  public function testCitizenLetterIsQueuedEncryptedAndSent(): void {
    $this->createCprEncryption();
    $case = AabenformsCase::create(['case_type' => 'merudgifter', 'status' => 'afgoerelse']);
    $case->save();
    $this->setToken('case_id', (string) $case->id());
    $this->setToken('case_number', 'S-2026-7');

    $this->enqueue(['subject_template' => 'Afgørelse i sag [case_number]']);

    $this->assertSame('queued', $this->statusToken());
    $rawPayload = $this->container->get('database')->select('advancedqueue', 'q')
      ->fields('q', ['payload'])->execute()->fetchField();
    $this->assertStringNotContainsString(self::FREJA_CPR, $rawPayload);

    $queue = $this->queue();
    $job = $queue->getBackend()->claimJob();
    $this->container->get('advancedqueue.processor')->processJob($job, $queue);

    $this->assertSame(Job::STATE_SUCCESS, $job->getState());
    $letter = $this->container->get('database')->select('aabenforms_digital_post_log', 'l')
      ->fields('l')->execute()->fetchAssoc();
    $this->assertSame(hash('sha256', 'cpr:' . self::FREJA_CPR), $letter['recipient_identifier_hash']);
    $this->assertSame('Afgørelse i sag S-2026-7', $letter['subject']);
    $this->assertSame('12345678', $letter['sender_cvr']);
    $this->assertSame('digital', $letter['channel']);
    $this->assertSame('<p>Se afgørelsen.</p>', json_decode($letter['payload'], TRUE)['body']);
    $case = $this->container->get('entity_type.manager')->getStorage('aabenforms_case')->loadUnchanged($case->id());
    $this->assertSame($letter['transaction_id'], $case->get('digital_post_tx')->value);
  }

  /**
   * Re-running a flow reuses the letter's transaction id.
   */
  public function testTransactionIdIsStablePerSubmissionAndLetter(): void {
    $this->createCprEncryption();
    Webform::create(['id' => 'ansoegning', 'title' => 'Ansøgning'])->save();
    $this->setToken('webform_submission', $this->submission());

    $first = $this->enqueueAndClaim();
    $this->assertSame($first, $this->enqueueAndClaim());
    $this->assertNotSame($first, $this->enqueueAndClaim(['result_token' => 'receipt_letter']));

    $this->setToken('webform_submission', $this->submission());
    $this->assertNotSame($first, $this->enqueueAndClaim());
  }

  /**
   * An unusable recipient or sender queues nothing and reports failed.
   */
  #[DataProvider('provideRefusedLetters')]
  public function testRefusedLetterQueuesNothing(array $configuration, string $stepStatus): void {
    $this->createCprEncryption();
    $this->setToken('short_cpr', '010190');

    $this->enqueue($configuration);

    $this->assertRefused($stepStatus);
  }

  /**
   * Data provider for testRefusedLetterQueuesNothing().
   */
  public static function provideRefusedLetters(): array {
    return [
      'recipient token is unset' => [['recipient_token' => '[no_such_token]'], 'skipped'],
      'recipient CPR is malformed' => [['recipient_token' => 'short_cpr'], 'failed'],
      'CPR given as a CVR recipient' => [['recipient_type' => 'cvr'], 'failed'],
      'sender override is malformed' => [['sender_cvr_token' => 'short_cpr'], 'failed'],
      'subject is empty' => [['subject_template' => ''], 'failed'],
    ];
  }

  /**
   * Without a CPR key the letter is refused, not queued in plain text.
   */
  public function testMissingCprKeyQueuesNothing(): void {
    $this->enqueue();
    $this->assertRefused('failed');
  }

  /**
   * A company letter needs no CPR key and can use another sender.
   */
  public function testCompanyLetterUsesSenderOverride(): void {
    $this->setToken('company_cvr', '87654321');
    $this->setToken('authority_cvr', '11223344');

    $this->enqueue([
      'recipient_token' => 'company_cvr',
      'recipient_type' => 'cvr',
      'sender_cvr_token' => 'authority_cvr',
    ]);

    $payload = $this->queue()->getBackend()->claimJob()->getPayload();
    $this->assertSame('cvr', $payload['recipient_type']);
    $this->assertSame('87654321', $payload['recipient']);
    $this->assertSame('11223344', $payload['sender_cvr']);
    $this->assertNull($payload['case_id']);
  }

  /**
   * Asserts an empty queue, a failed status token and the recorded step.
   */
  private function assertRefused(string $stepStatus): void {
    $this->assertSame(0, (int) $this->container->get('database')->select('advancedqueue')->countQuery()->execute()->fetchField());
    $this->assertSame('failed', $this->statusToken());
    $steps = $this->container->get('aabenforms_core.workflow_execution_collector')->getSteps();
    $this->assertSame([$stepStatus], array_column($steps, 'status'));
  }

  /**
   * Runs the action for the citizen in the citizen_cpr token.
   */
  private function enqueue(array $configuration = []): void {
    $this->container->get('plugin.manager.action')
      ->createInstance('aabenforms_digital_post_enqueue', $configuration + [
        'recipient_token' => 'citizen_cpr',
        'recipient_type' => 'cpr',
        'sender_cvr_token' => '',
        'subject_template' => 'Afgørelse',
        'body_template' => '<p>Se afgørelsen.</p>',
        'type' => 'Digital Post',
        'case_id_token' => 'case_id',
        'result_token' => 'digital_post_result',
      ])
      ->execute();
  }

  /**
   * Enqueues a letter and returns the transaction id of the queued job.
   */
  private function enqueueAndClaim(array $configuration = []): string {
    $this->enqueue($configuration);
    return $this->queue()->getBackend()->claimJob()->getPayload()['transaction_id'];
  }

  /**
   * Loads the Digital Post queue.
   */
  private function queue(): QueueInterface {
    return Queue::load('digital_post');
  }

  /**
   * Creates a saved submission.
   */
  private function submission(): WebformSubmission {
    $submission = WebformSubmission::create(['webform_id' => 'ansoegning']);
    $submission->save();
    return $submission;
  }

  /**
   * Sets an ECA token.
   */
  private function setToken(string $name, mixed $value): void {
    $this->container->get('eca.token_services')->addTokenData($name, $value);
  }

  /**
   * Reads the status token that flows branch on.
   */
  private function statusToken(): string {
    return $this->container->get('eca.token_services')->getTokenData('digital_post_result_status')->getString();
  }

  /**
   * Creates the default CPR encryption profile.
   */
  private function createCprEncryption(): void {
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
  }

}
