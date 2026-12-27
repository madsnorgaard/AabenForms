<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_core\Kernel;

use Drupal\aabenforms_core\Address\AddressRegisterInterface;
use Drupal\aabenforms_core\Address\AddressRegisterUnavailableException;
use Drupal\aabenforms_core\Controller\WebformApiController;
use Drupal\Core\Serialization\Yaml;
use Drupal\encrypt\Entity\EncryptionProfile;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the gates of GET /api/webform/{id} and POST /api/webform/{id}/submit.
 *
 * Runs as the anonymous citizen against real webforms, submissions, sessions
 * and an ECA flow; only the address register is replaced.
 */
#[Group('aabenforms_core')]
class WebformApiControllerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * Without aabenforms_webform: its address element class does not load with
   * the installed webform release, and the controller only reads '#type'.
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
    'aabenforms_mitid',
    'aabenforms_case',
    'aabenforms_workflows',
  ];

  /**
   * ECA ships no schema for the custom action configuration.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  protected const FREJA_CPR = '0101904521';
  protected const LARS_CPR = '0803755210';
  protected const WORKFLOW_ID = 'wf_0123456789abcdef0123456789abcdef';
  protected const ADDRESS_ID = '70865c44-d570-44e7-a6f5-6f7c90add725';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installEntitySchema('aabenforms_case');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log', 'aabenforms_trace']);
    $this->installConfig(['webform']);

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

    $this->webform('ansoegning');
  }

  /**
   * Creates a webform with an applicant CPR and a note.
   */
  protected function webform(string $id, array $elements = []): Webform {
    $webform = Webform::create([
      'id' => $id,
      'title' => 'Ansøgning',
      'elements' => Yaml::encode($elements + [
        'applicant_cpr' => ['#type' => 'cpr_field', '#title' => 'CPR'],
        'note' => ['#type' => 'textfield', '#title' => 'Note'],
      ]),
    ]);
    $webform->save();
    return $webform;
  }

  /**
   * Binds a flow with a MitID gate to a webform.
   */
  protected function mitidFlow(string $webformId, bool $enabled = TRUE): void {
    $this->container->get('entity_type.manager')->getStorage('eca')->create([
      'id' => $webformId . '_flow',
      'label' => 'Flow',
      'status' => $enabled,
      'events' => [
        'on_submission' => [
          'plugin' => 'content_entity:insert',
          'label' => 'Submitted',
          'configuration' => ['type' => 'webform_submission ' . $webformId],
          'successors' => [['id' => 'mitid', 'condition' => '']],
        ],
      ],
      'conditions' => [],
      'gateways' => [],
      'actions' => [
        'mitid' => [
          'plugin' => 'aabenforms_mitid_validate',
          'label' => 'MitID',
          'configuration' => [
            'workflow_id_token' => 'workflow_id',
            'result_token' => 'mitid_valid',
            'session_data_token' => 'mitid_session',
            'required_assurance_level' => '',
          ],
          'successors' => [],
        ],
      ],
    ])->save();
  }

  /**
   * Stores a verified MitID session for Freja.
   */
  protected function login(): void {
    $this->container->get('aabenforms_mitid.session_manager')
      ->storeSession(self::WORKFLOW_ID, ['cpr' => self::FREJA_CPR, 'assurance_level' => 'substantial']);
  }

  /**
   * Posts a body to the submit endpoint.
   *
   * @return array{int, array<string, mixed>}
   *   The status and the decoded body.
   */
  protected function submit(string $id, array|string $body, array $headers = []): array {
    $request = Request::create("/api/webform/$id/submit", 'POST', [], [], [], [], is_string($body) ? $body : json_encode($body));
    $request->headers->add($headers);
    $request->setSession($this->container->get('request_stack')->getSession());
    $this->container->get('request_stack')->push($request);
    $response = WebformApiController::create($this->container)->submitWebform($id, $request);
    $this->container->get('request_stack')->pop();
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE)];
  }

  /**
   * Wraps values the way the frontend posts them.
   */
  protected static function payload(array $values, ?string $workflowId = NULL): array {
    return ['data' => ['attributes' => ['data' => $values, 'workflow_id' => $workflowId]]];
  }

  /**
   * The data of every stored submission, keyed by id.
   */
  protected function stored(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('webform_submission');
    $storage->resetCache();
    return array_map(static fn (WebformSubmission $submission): array => $submission->getData(), $storage->loadMultiple());
  }

  /**
   * Unknown forms are 404 and forms closed to the caller 403, on both routes.
   */
  public function testUnknownAndRestrictedForms(): void {
    $restricted = $this->webform('internal');
    $restricted->setAccessRules(['create' => ['roles' => ['case_worker']]] + $restricted->getAccessRules())->save();

    foreach (['missing' => [404, 'Webform not found'], 'internal' => [403, 'Access denied']] as $id => [$status, $error]) {
      $response = WebformApiController::create($this->container)->getWebform($id);
      $this->assertSame($status, $response->getStatusCode());
      $this->assertSame(['error' => $error], json_decode((string) $response->getContent(), TRUE));
      $this->assertSame([$status, ['error' => $error]], $this->submit($id, self::payload(['note' => 'x'])));
    }
    $this->assertSame([], $this->stored());
  }

  /**
   * The requires_mitid flag follows the enabled flow bound to that form.
   */
  public function testRequiresMitidFollowsTheEnabledFlow(): void {
    $this->webform('gated');
    $this->webform('paused');
    $this->mitidFlow('gated');
    $this->mitidFlow('paused', FALSE);

    foreach (['gated' => TRUE, 'paused' => FALSE, 'ansoegning' => FALSE] as $id => $expected) {
      $response = WebformApiController::create($this->container)->getWebform($id);
      $this->assertSame(200, $response->getStatusCode());
      $attributes = json_decode((string) $response->getContent(), TRUE)['data']['attributes'];
      $this->assertSame($expected, $attributes['requires_mitid'], $id);
      $this->assertSame(['applicant_cpr', 'note'], array_keys($attributes['elements']));
    }
  }

  /**
   * Malformed bodies are refused with 400 and leave nothing behind.
   */
  #[DataProvider('malformedBodies')]
  public function testMalformedBodyIsRejected(string $body): void {
    $this->assertSame([400, ['error' => 'Invalid submission data']], $this->submit('ansoegning', $body));
    $this->assertSame([], $this->stored());
  }

  /**
   * Bodies that carry no usable submission values.
   */
  public static function malformedBodies(): array {
    return [
      'empty' => [''],
      'not json' => ['{"data":'],
      'no data member' => ['{"note":"x"}'],
      'scalar data' => ['{"data":"x"}'],
      'scalar values' => ['{"data":{"attributes":{"data":"x"}}}'],
    ];
  }

  /**
   * A browser may only post from the backend itself or the allowed frontend.
   */
  public function testForeignOriginIsRejected(): void {
    $previous = getenv('CORS_ALLOW_ORIGIN');
    putenv('CORS_ALLOW_ORIGIN=https://frontend.example');
    try {
      foreach (['https://evil.example', 'https://frontend.example.evil.example', 'null'] as $origin) {
        $this->assertSame(
          [403, ['error' => 'Cross-origin request rejected']],
          $this->submit('ansoegning', self::payload(['note' => 'x']), ['Origin' => $origin]),
          $origin,
        );
      }
      $this->assertSame([], $this->stored());
      foreach (['https://frontend.example', 'http://localhost'] as $origin) {
        $this->assertSame(201, $this->submit('ansoegning', self::payload(['note' => 'x']), ['Origin' => $origin])[0], $origin);
      }
    }
    finally {
      putenv($previous === FALSE ? 'CORS_ALLOW_ORIGIN' : 'CORS_ALLOW_ORIGIN=' . $previous);
    }
  }

  /**
   * The 31st submission in a minute is refused; other forms are unaffected.
   */
  public function testBurstIsThrottledPerForm(): void {
    $this->webform('other');
    for ($i = 0; $i < 29; $i++) {
      $this->container->get('flood')->register('aabenforms_core.webform_submit', 60, 'ansoegning:127.0.0.1');
    }

    $this->assertSame(201, $this->submit('ansoegning', self::payload(['note' => 'x']))[0]);
    $this->assertSame(429, $this->submit('ansoegning', self::payload(['note' => 'x']))[0]);
    $this->assertSame(201, $this->submit('other', self::payload(['note' => 'x']))[0]);
    $this->assertCount(2, $this->stored());
  }

  /**
   * A form behind a MitID flow takes no submission without a live session.
   */
  public function testMitidFormRejectsMissingSession(): void {
    $this->webform('gated');
    $this->mitidFlow('gated');
    $values = ['applicant_cpr' => self::FREJA_CPR];

    $payloads = [
      self::payload($values),
      self::payload($values, 'wf_unknown'),
      ['data' => ['attributes' => ['data' => $values, 'workflow_id' => [self::WORKFLOW_ID]]]],
    ];
    foreach ($payloads as $payload) {
      $this->assertSame([401, ['error' => 'MitID authentication required']], $this->submit('gated', $payload));
    }
    $this->assertSame([], $this->stored());
  }

  /**
   * The applicant is the session person, encrypted at rest, with a trace.
   */
  public function testMitidSubmissionIsBoundEncryptedAndTraced(): void {
    $this->webform('gated');
    $this->mitidFlow('gated');
    $this->login();

    [$status, $body] = $this->submit('gated', self::payload(['applicant_cpr' => '010190-XXXX', 'note' => 'Hej'], self::WORKFLOW_ID));

    $this->assertSame(201, $status);
    $sid = (int) $body['data']['id'];
    $data = $this->stored()[$sid];
    $cprAccess = $this->container->get('aabenforms_core.cpr_access');
    $this->assertTrue($cprAccess->isProtected($data['applicant_cpr']));
    $this->assertSame(self::FREJA_CPR, $cprAccess->reveal($data['applicant_cpr']));
    $this->assertSame('Hej', $data['note']);
    $this->assertStringNotContainsString(self::FREJA_CPR, json_encode($body));

    $this->assertSame('completed', $body['workflow']['status']);
    $trace = $this->container->get('aabenforms_core.trace_store')->load($sid);
    $this->assertSame('gated', $trace['webform_id']);
    $this->assertSame(1, (int) $trace['mitid_verified']);
  }

  /**
   * Another person's CPR is refused and not echoed back.
   */
  public function testForeignApplicantCprIsRejected(): void {
    $this->login();

    [$status, $body] = $this->submit('ansoegning', self::payload(['applicant_cpr' => self::LARS_CPR], self::WORKFLOW_ID));

    $this->assertSame(403, $status);
    $this->assertSame(['error' => 'Submission rejected', 'reason' => 'identity_mismatch'], $body);
    $this->assertSame([], $this->stored());
  }

  /**
   * A seeded demo session never puts its CPR on a submission.
   */
  public function testDemoSessionDoesNotFillTheApplicant(): void {
    $this->container->get('aabenforms_mitid.session_manager')
      ->storeSession(self::WORKFLOW_ID, ['cpr' => self::FREJA_CPR, 'demo_seeded' => TRUE]);

    $this->assertSame(201, $this->submit('ansoegning', self::payload(['note' => 'x'], self::WORKFLOW_ID))[0]);
    $this->assertSame([['note' => 'x']], array_values($this->stored()));
  }

  /**
   * An unknown address is a field error, an outage a retry; neither is saved.
   */
  public function testUnconfirmedAddressIsNotSaved(): void {
    $this->webform('flytning', ['home' => ['#type' => 'address', '#title' => 'Adresse']]);
    $register = $this->createMock(AddressRegisterInterface::class);
    $register->method('lookup')->willReturnOnConsecutiveCalls(
      NULL,
      $this->throwException(new AddressRegisterUnavailableException('down')),
    );
    $this->container->set('aabenforms_core.address_register', $register);
    $payload = self::payload(['home_id' => self::ADDRESS_ID, 'home_street' => 'Forfalsket 1']);

    [$status, $body] = $this->submit('flytning', $payload);
    $this->assertSame(422, $status);
    $this->assertSame('home', $body['field']);
    $this->assertSame(503, $this->submit('flytning', $payload)[0]);
    $this->assertSame([], $this->stored());
  }

  /**
   * Without a working key the CPR is not stored and the reason not disclosed.
   */
  public function testMissingEncryptionProfileFailsClosed(): void {
    EncryptionProfile::load('aabenforms_aes256')->delete();

    [$status, $body] = $this->submit('ansoegning', self::payload(['applicant_cpr' => self::FREJA_CPR]));

    $this->assertSame(500, $status);
    $this->assertSame([
      'error' => 'Submission failed',
      'message' => 'An error occurred while processing your submission. Please try again.',
    ], $body);
    $this->assertSame([], $this->stored());
    // The key is the reason: without a CPR the same form still saves.
    $this->assertSame(201, $this->submit('ansoegning', self::payload(['note' => 'x']))[0]);
  }

  /**
   * Losing the trace does not cost the citizen the submission.
   */
  public function testTraceFailureDoesNotFailTheSubmission(): void {
    $this->webform('gated');
    $this->mitidFlow('gated');
    $this->login();
    $this->container->get('database')->schema()->dropTable('aabenforms_trace');

    $this->assertSame(201, $this->submit('gated', self::payload([], self::WORKFLOW_ID))[0]);
    $this->assertCount(1, $this->stored());
  }

  /**
   * A malformed CPR or CVR is a field error and nothing is saved.
   */
  #[DataProvider('malformedNumbers')]
  public function testMalformedNumbersAreFieldErrors(string $field, mixed $value): void {
    $this->webform('erhverv', [
      'cvr' => ['#type' => 'textfield', '#title' => 'CVR'],
      'employer_cvr' => ['#type' => 'textfield', '#title' => 'CVR'],
      'company' => ['#type' => 'cvr_field', '#title' => 'CVR'],
    ]);

    [$status, $body] = $this->submit('erhverv', self::payload([$field => $value]));

    $this->assertSame(422, $status);
    $this->assertSame($field, $body['field']);
    $this->assertSame([$field], array_keys($body['errors']));
    $this->assertSame([], $this->stored());
  }

  /**
   * Values that are not a CPR or CVR number.
   */
  public static function malformedNumbers(): array {
    return [
      'text as CPR' => ['applicant_cpr', 'hello'],
      'short CPR' => ['applicant_cpr', '010190452'],
      'CPR number that lost its leading zero' => ['applicant_cpr', 101904521],
      'trailing text' => ['applicant_cpr', self::FREJA_CPR . 'x'],
      'nested CPR' => ['applicant_cpr', [self::FREJA_CPR]],
      'stored form of a CPR' => ['applicant_cpr', 'AFENC1:abcd'],
      'short CVR' => ['cvr', '1234567'],
      'text in a key ending in _cvr' => ['employer_cvr', 'hello'],
      'CVR element type' => ['company', '123456789'],
    ];
  }

  /**
   * Every accepted notation is saved, and the CPR encrypted.
   */
  #[DataProvider('acceptedNumbers')]
  public function testAcceptedNumbersAreSaved(mixed $cpr, string $revealed): void {
    $this->webform('erhverv', ['cvr' => ['#type' => 'textfield', '#title' => 'CVR']]);

    $this->assertSame(201, $this->submit('erhverv', self::payload(['applicant_cpr' => $cpr, 'cvr' => '12 34 56 78']))[0]);

    $data = current($this->stored());
    $cprAccess = $this->container->get('aabenforms_core.cpr_access');
    $this->assertTrue($cprAccess->isProtected($data['applicant_cpr']));
    $this->assertSame($revealed, $cprAccess->reveal($data['applicant_cpr']));
  }

  /**
   * CPR notations a client may send.
   */
  public static function acceptedNumbers(): array {
    return [
      'digits' => [self::FREJA_CPR, self::FREJA_CPR],
      'hyphen' => ['010190-4521', '010190-4521'],
      'masked' => ['010190-XXXX', '010190-XXXX'],
      'JSON number' => [2506924015, '2506924015'],
    ];
  }

  /**
   * Only the form's own fields are saved.
   */
  public function testFieldsOutsideTheFormAreNotSaved(): void {
    $values = ['note' => 'Hej', 'other_cpr' => self::LARS_CPR, 'case_id' => '1'];

    $this->assertSame(201, $this->submit('ansoegning', self::payload($values))[0]);
    // The body shape the contact page posts.
    $this->assertSame(201, $this->submit('ansoegning', ['data' => $values])[0]);

    $this->assertSame([['note' => 'Hej'], ['note' => 'Hej']], array_values($this->stored()));
  }

}
