<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel;

use Drupal\aabenforms_core\Service\ServiceplatformenClient;
use Drupal\Core\Serialization\Yaml;
use Drupal\eca\Entity\Eca;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\aabenforms_workflows\Traits\CprEncryptionProfileTrait;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Runs the exported parking, marriage and building flows on their own webforms.
 *
 * Loads the real config/sync webform and flow, saves a submission and checks
 * what the flow did. Only the CPR registry is mocked.
 *
 * @group aabenforms_workflows
 * @group aabenforms_integration
 */
class DemoWorkflowsIntegrationTest extends KernelTestBase {

  use CprEncryptionProfileTrait;

  protected const FREJA_CPR = '0101904521';
  protected const LARS_CPR = '0803755210';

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
    'eca_base',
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
   * {@inheritdoc}
   *
   * The custom action plugins ship no config schema yet (#186).
   */
  protected $strictConfigSchema = FALSE;

  /**
   * CPR numbers the flow looked up in the registry.
   */
  protected array $lookups = [];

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
    $this->config('aabenforms_digital_post.settings')
      ->set('sender_cvr', '12345678')
      ->set('sender_name', 'Test Kommune')
      ->save();
    $this->createCprEncryptionProfile();

    // Without a certificate the lookup answers with demo data by itself.
    $this->config('aabenforms_core.settings')->set('serviceplatformen.certificates.cert_path', '/unused.pem')->save();
    $registry = $this->createMock(ServiceplatformenClient::class);
    $registry->method('request')->willReturnCallback(function (string $service, string $operation, array $params): array {
      $this->lookups[] = $params['cpr'];
      return ['person' => ['full_name' => 'Test Testesen']];
    });
    $this->container->set('aabenforms_core.serviceplatformen_client', $registry);
  }

  /**
   * The flows, with form data and the CPR numbers they must look up.
   */
  public static function flows(): array {
    return [
      'parking permit' => ['parking_permit', ['cpr' => self::FREJA_CPR], [self::FREJA_CPR]],
      'marriage booking' => [
        'marriage_booking',
        ['partner1_cpr' => self::FREJA_CPR, 'partner2_cpr' => self::LARS_CPR],
        [self::FREJA_CPR, self::LARS_CPR],
      ],
      'building permit' => ['building_permit', [], [self::FREJA_CPR]],
    ];
  }

  /**
   * With a verified MitID session the application is logged and confirmed.
   */
  #[DataProvider('flows')]
  public function testVerifiedCitizenGetsConfirmation(string $id, array $data, array $expected_lookups): void {
    $this->container->get('aabenforms_mitid.session_manager')
      ->storeSession('wf_demo', ['cpr' => self::FREJA_CPR, 'name' => 'Freja', 'assurance_level' => 'substantial']);
    $this->submit($id, $data, 'wf_demo');

    $this->assertSame($expected_lookups, $this->lookups);
    $this->assertSame(['success'], $this->auditStatuses($id . '_submitted'));
    $this->assertSame([], $this->auditStatuses($id . '_denied'));
    $this->assertSame([hash('sha256', 'cpr:' . self::FREJA_CPR)], $this->letterRecipients());
  }

  /**
   * Without a MitID session nothing is looked up, logged as received or sent.
   */
  #[DataProvider('flows')]
  public function testUnverifiedCitizenIsDenied(string $id, array $data): void {
    $this->submit($id, $data, 'wf_unknown');

    $this->assertSame([], $this->lookups);
    $this->assertSame([], $this->auditStatuses($id . '_submitted'));
    $this->assertSame(['denied'], $this->auditStatuses($id . '_denied'));
    $this->assertSame([], $this->letterRecipients());
  }

  /**
   * Imports the exported webform and flow, and saves a submission.
   */
  protected function submit(string $id, array $data, string $session): void {
    $sync = dirname(DRUPAL_ROOT) . '/config/sync';
    Webform::create(Yaml::decode(file_get_contents("$sync/webform.webform.$id.yml")))->save();
    Eca::create(Yaml::decode(file_get_contents("$sync/eca.eca.{$id}_flow.yml")))->save();
    // The API controller hands the citizen's session id over like this.
    $this->container->get('request_stack')->getCurrentRequest()->attributes->set('aabenforms_workflow_id', $session);
    WebformSubmission::create(['webform_id' => $id, 'data' => $data])->save();
  }

  /**
   * Statuses of the audit rows written for an action.
   */
  protected function auditStatuses(string $action): array {
    return $this->container->get('database')->select('aabenforms_audit_log', 'a')
      ->fields('a', ['status'])
      ->condition('action', $action)
      ->execute()
      ->fetchCol();
  }

  /**
   * Recipient hashes of the letters sent.
   */
  protected function letterRecipients(): array {
    return $this->container->get('database')->select('aabenforms_digital_post_log', 'l')
      ->fields('l', ['recipient_identifier_hash'])
      ->execute()
      ->fetchCol();
  }

}
