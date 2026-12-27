<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_digital_post_eca\Kernel;

use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Serialization\Yaml;
use Drupal\encrypt\Entity\EncryptionProfile;
use Drupal\KernelTests\KernelTestBase;
use Drupal\key\Entity\Key;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests letters to custody holders with the family registry and stored CPRs.
 */
#[Group('aabenforms_digital_post')]
class GuardianLetterTest extends KernelTestBase {

  private const FREJA_CPR = '0101904521';
  private const LARS_CPR = '0803755210';
  private const SOFIE_CPR = '2506924015';
  private const EMIL_CPR = '0109182345';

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
    'aabenforms_core',
    'aabenforms_webform',
    'aabenforms_mitid',
    'aabenforms_workflows',
    'aabenforms_digital_post',
    'aabenforms_digital_post_eca',
  ];

  /**
   * The recipient and approval link of each email sent.
   */
  private array $mails = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    $this->installSchema('aabenforms_digital_post', ['aabenforms_digital_post_log']);
    $this->installConfig(['aabenforms_digital_post']);
    $this->config('aabenforms_digital_post.settings')->set('sender_cvr', '12345678')->save();
    $mailManager = $this->createMock(MailManagerInterface::class);
    $mailManager->method('mail')->willReturnCallback(function ($module, $key, $to, $langcode, $params): array {
      $this->mails[] = [$to, $params['approval_url']];
      return ['result' => TRUE];
    });
    $this->container->set('plugin.manager.mail', $mailManager);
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
    Webform::create([
      'id' => 'samtykke',
      'title' => 'Samtykke',
      'elements' => Yaml::encode([
        'child_name' => ['#type' => 'textfield'],
        'child_cpr' => ['#type' => 'cpr_field'],
        'parent2_cpr' => ['#type' => 'cpr_field'],
        'parent2_email' => ['#type' => 'email'],
        'recipient_count' => ['#type' => 'hidden'],
      ]),
    ])->save();
  }

  /**
   * The other custody holder gets a letter whose link opens only their slot.
   */
  public function testCoSignerGetsWorkingLink(): void {
    $submission = $this->submit(['parent2_cpr' => self::LARS_CPR]);

    $this->invite();

    $letters = $this->letters();
    $this->assertCount(1, $letters);
    $this->assertSame(hash('sha256', 'cpr:' . self::LARS_CPR), $letters[0]->recipient_identifier_hash);
    $body = json_decode($letters[0]->payload, TRUE)['body'];
    $this->assertStringContainsString('Emil &lt;b&gt;', $body);
    $this->assertLinkOpensSecondSlot($submission, $body);
    $this->assertSame([], $this->mails);
  }

  /**
   * Without confirmed custody there is neither a letter nor an email.
   */
  #[DataProvider('provideUnconfirmedCustody')]
  public function testUnconfirmedCustodyGetsNothing(array $data): void {
    $this->submit($data + ['parent2_email' => 'parent2@example.dk']);

    $this->invite();

    $this->assertSame([], $this->letters());
    $this->assertSame([], $this->mails);
    $this->assertSame(['failed'], $this->stepStatuses());
  }

  /**
   * Data provider for testUnconfirmedCustodyGetsNothing().
   */
  public static function provideUnconfirmedCustody(): array {
    return [
      'not a custody holder' => [['parent2_cpr' => self::SOFIE_CPR]],
      'no child CPR' => [['parent2_cpr' => self::LARS_CPR, 'child_cpr' => '']],
    ];
  }

  /**
   * A letter that cannot be sent is replaced by an email with the link.
   */
  public function testEmailCarriesTheLinkWhenTheLetterFails(): void {
    $this->config('aabenforms_digital_post.settings')->set('sender_cvr', '')->save();
    $submission = $this->submit(['parent2_cpr' => self::LARS_CPR, 'parent2_email' => 'lars@example.dk']);

    $this->invite();

    $this->assertSame([], $this->letters());
    $this->assertCount(1, $this->mails);
    [$to, $link] = $this->mails[0];
    $this->assertSame('lars@example.dk', $to);
    $this->assertLinkOpensSecondSlot($submission, $link);
    $this->assertSame(['completed'], $this->stepStatuses());
  }

  /**
   * The number of recipients found by the registry is stored for later events.
   */
  public function testRecipientCountIsStored(): void {
    $submission = $this->submit([]);
    $this->resolveRecipientsOf(self::EMIL_CPR);

    $tokens = $this->container->get('eca.token_services');
    $this->assertSame(self::FREJA_CPR, $tokens->getTokenData('post_recipients_1')->getString());
    $this->assertSame(self::LARS_CPR, $tokens->getTokenData('post_recipients_2')->getString());
    $this->assertSame('2', $this->storedCount($submission));

    $this->resolveRecipientsOf('1111111118');
    $this->assertSame('0', $this->storedCount($submission));
  }

  /**
   * Asserts that the link in a text is valid for co-signer slot 2 only.
   */
  private function assertLinkOpensSecondSlot(WebformSubmission $submission, string $text): void {
    $pattern = '#/parent-approval/2/' . $submission->id() . '/([^"/\s]+)#';
    $this->assertSame(1, preg_match($pattern, $text, $match));
    $token = rawurldecode(html_entity_decode($match[1]));
    $approvalToken = $this->container->get('aabenforms_workflows.approval_token');
    $this->assertTrue($approvalToken->validateToken((int) $submission->id(), 2, $token));
    $this->assertFalse($approvalToken->validateToken((int) $submission->id(), 1, $token));
  }

  /**
   * Saves a submission about Emil and makes it the current one.
   */
  private function submit(array $data): WebformSubmission {
    $submission = WebformSubmission::create([
      'webform_id' => 'samtykke',
      'data' => $data + ['child_name' => 'Emil <b>', 'child_cpr' => self::EMIL_CPR],
    ]);
    $submission->save();
    $this->container->get('eca.token_services')->addTokenData('webform_submission', $submission);
    return $submission;
  }

  /**
   * Runs the co-sign invitation for the second parent.
   */
  private function invite(): void {
    $this->container->get('plugin.manager.action')
      ->createInstance('aabenforms_send_cosign_invitation', [
        'parent_number' => '2',
        'cpr_field' => 'parent2_cpr',
        'email_field' => 'parent2_email',
        'child_name_field' => 'child_name',
        'child_cpr_field' => 'child_cpr',
        'subject_template' => 'Anmodning om medunderskrift',
      ])
      ->execute();
  }

  /**
   * Resolves who receives post about a child and stores the count.
   */
  private function resolveRecipientsOf(string $childCpr): void {
    $this->container->get('eca.token_services')->addTokenData('child_cpr', $childCpr);
    $this->container->get('plugin.manager.action')
      ->createInstance('aabenforms_resolve_guardians', [
        'child_cpr_token' => 'child_cpr',
        'result_token' => 'post_recipients',
        'persist_count_field' => 'recipient_count',
      ])
      ->execute();
  }

  /**
   * The recipient count stored on the submission.
   */
  private function storedCount(WebformSubmission $submission): string {
    $storage = $this->container->get('entity_type.manager')->getStorage('webform_submission');
    $storage->resetCache();
    return $storage->load($submission->id())->getElementData('recipient_count');
  }

  /**
   * The digital letters sent.
   */
  private function letters(): array {
    return $this->container->get('database')->select('aabenforms_digital_post_log', 'l')
      ->fields('l')
      ->condition('channel', 'digital')
      ->execute()->fetchAll();
  }

  /**
   * The statuses of the recorded workflow steps.
   */
  private function stepStatuses(): array {
    return array_column($this->container->get('aabenforms_core.workflow_execution_collector')->getSteps(), 'status');
  }

}
