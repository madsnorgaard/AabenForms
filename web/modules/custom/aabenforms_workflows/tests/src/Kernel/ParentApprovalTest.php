<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\eca_content\Event\ContentEntityCustomEvent;
use Drupal\eca_content\Event\ContentEntityEvents;
use Drupal\encrypt\Entity\EncryptionProfile;
use Drupal\key\Entity\Key;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests the parent approval link, its MitID gate and the recorded decision.
 */
#[Group('aabenforms_workflows')]
#[RunTestsInSeparateProcesses]
class ParentApprovalTest extends KernelTestBase {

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
  ];

  protected const FREJA_CPR = '0101904521';
  protected const LARS_CPR = '0803755210';
  protected const EMIL_CPR = '0109182345';

  protected const LOGIN_PAGE = 'Login with MitID';
  protected const DECISION_FORM = 'Do you approve this request?';

  /**
   * The request both parents must approve.
   */
  protected WebformSubmission $submission;

  /**
   * The browser session of the visiting parent.
   */
  protected Session $browser;

  /**
   * The approval events fired, by event id.
   */
  protected array $approvals = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    $this->installConfig(['system', 'user']);
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('access content')->save();

    // CPRs are encrypted at rest; the gate must compare the decrypted value.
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
      'id' => 'parent_request_form',
      'title' => 'Parent request',
      'elements' => Yaml::encode([
        'child_name' => ['#type' => 'textfield', '#title' => 'Child'],
        'child_cpr' => ['#type' => 'cpr_field', '#title' => 'Child CPR'],
        'request_details' => ['#type' => 'textarea', '#title' => 'Details'],
        'parent1_cpr' => ['#type' => 'cpr_field', '#title' => 'Parent 1'],
        'parent2_cpr' => ['#type' => 'cpr_field', '#title' => 'Parent 2'],
        'parent1_status' => ['#type' => 'hidden'],
        'parent2_status' => ['#type' => 'hidden'],
        'parent1_comments' => ['#type' => 'hidden'],
        'parent2_comments' => ['#type' => 'hidden'],
      ]),
    ])->save();
    $this->submission = $this->createRequest();
    $this->browser = new Session(new MockArraySessionStorage());

    $this->container->get('event_dispatcher')->addListener(
      ContentEntityEvents::CUSTOM,
      function (ContentEntityCustomEvent $event): void {
        $this->approvals[] = $event->getEventId() . ':' . $event->getEntity()->id();
      },
    );
  }

  /**
   * Creates a pending request.
   */
  protected function createRequest(array $data = []): WebformSubmission {
    $submission = WebformSubmission::create([
      'webform_id' => 'parent_request_form',
      'data' => $data + [
        'child_name' => 'Emil <script>alert(1)</script>',
        'child_cpr' => self::EMIL_CPR,
        'request_details' => 'Skift af institution',
        'parent1_cpr' => self::FREJA_CPR,
        'parent2_cpr' => self::LARS_CPR,
        'parent1_status' => 'pending',
        'parent2_status' => 'pending',
      ],
    ]);
    $submission->save();
    return $submission;
  }

  /**
   * The approval link mailed to a parent.
   */
  protected function link(int $parent = 1, ?int $sid = NULL, ?string $token = NULL): string {
    $sid ??= (int) $this->submission->id();
    $token ??= $this->container->get('aabenforms_workflows.approval_token')->generateToken($sid, $parent);
    return "/parent-approval/$parent/$sid/$token";
  }

  /**
   * Sends a request in the parent's browser session.
   */
  protected function visit(string $path, array $post = []): Response {
    $request = Request::create($path, $post ? 'POST' : 'GET', $post);
    $request->setSession($this->browser);
    // The "any form has errors" flag is static and outlives a request here.
    (new FormState())->clearErrors();
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Returns from MitID to the approval link with the given identity.
   */
  protected function returnFromMitId(string $link, array $identity): Response {
    $this->container->get('aabenforms_mitid.session_manager')->storeSession('wf_minted', $identity);
    $this->browser->set('mitid_workflow_id', 'wf_minted');
    return $this->visit("$link/mitid/complete");
  }

  /**
   * Submits the decision form.
   */
  protected function decide(string $link, ?string $action, string $comments = ''): Response {
    return $this->visit($link, array_filter([
      'form_id' => 'aabenforms_parent_approval_form',
      'action' => $action,
      'comments' => $comments,
      'op' => 'Submit Decision',
    ], static fn ($value) => $value !== NULL));
  }

  /**
   * The stored value of one element.
   */
  protected function stored(string $key, ?int $sid = NULL): mixed {
    $sid ??= (int) $this->submission->id();
    $storage = $this->container->get('entity_type.manager')->getStorage('webform_submission');
    $storage->resetCache([$sid]);
    return $storage->load($sid)->getElementData($key);
  }

  /**
   * A link that is not valid for this parent and request shows no case data.
   */
  #[DataProvider('invalidLinks')]
  public function testInvalidLink(string $case, int $status, string $text): void {
    $tokens = $this->container->get('aabenforms_workflows.approval_token');
    $sid = (int) $this->submission->id();
    $link = $this->link(token: match ($case) {
      'expired' => $tokens->generateToken($sid, 1, time() - $tokens::TOKEN_EXPIRATION - 60),
      'truncated' => substr($tokens->generateToken($sid, 1), 0, 40),
      'forged signature' => base64_encode(str_repeat('0', 64) . ':' . time()),
      'renewed timestamp' => base64_encode(explode(':', base64_decode($tokens->generateToken($sid, 1, time() - 60)))[0] . ':' . time()),
      'other parent' => $tokens->generateToken($sid, 2),
      'other request' => $tokens->generateToken($sid + 1, 1),
    });

    $response = $this->visit($link);
    $this->assertSame($status, $response->getStatusCode());
    $this->assertStringContainsString($text, $response->getContent());
    $this->assertStringNotContainsString('Emil', $response->getContent());

    $this->assertSame(403, $this->visit("$link/mitid")->getStatusCode());
    $this->assertSame(403, $this->returnFromMitId($link, ['cpr' => self::FREJA_CPR])->getStatusCode());
  }

  /**
   * Links that must not open the request.
   */
  public static function invalidLinks(): array {
    return [
      ['expired', 200, 'This approval link has expired'],
      ['truncated', 200, 'This approval link is invalid'],
      ['forged signature', 403, ''],
      ['renewed timestamp', 403, ''],
      ['other parent', 403, ''],
      ['other request', 403, ''],
    ];
  }

  /**
   * A valid link for a deleted request is a 404, before and after MitID.
   */
  public function testDeletedRequest(): void {
    $link = $this->link();
    $this->submission->delete();
    $this->assertSame(404, $this->visit($link)->getStatusCode());
    $this->assertSame(404, $this->returnFromMitId($link, ['cpr' => self::FREJA_CPR])->getStatusCode());
  }

  /**
   * The MitID handoff returns to this parent's own link.
   */
  public function testMitIdHandoff(): void {
    $link = $this->link(2);
    $this->assertStringContainsString("$link/mitid", $this->visit($link)->getContent());

    $location = $this->visit("$link/mitid")->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $this->assertStringEndsWith('/mitid/login', (string) parse_url($location, PHP_URL_PATH));
    $this->assertSame('parent_approval_' . $this->submission->id() . '_p2', $query['workflow_id']);
    $this->assertStringEndsWith("$link/mitid/complete", $query['return_url']);
  }

  /**
   * An identity that is not the expected parent never reaches the form.
   */
  #[DataProvider('refusedIdentities')]
  public function testRefusedIdentity(array $identity, array $data, int $status, string $text): void {
    $sid = (int) $this->createRequest($data)->id();
    $link = $this->link(1, $sid);

    $response = $this->returnFromMitId($link, $identity);
    $this->assertSame($status, $response->getStatusCode());
    $this->assertStringContainsString($text, $response->getContent());
    foreach (['Emil', self::FREJA_CPR, self::LARS_CPR] as $private) {
      $this->assertStringNotContainsString($private, $response->getContent());
    }

    // Neither the page nor a hand-made POST gets past the login page.
    $this->assertStringContainsString(self::LOGIN_PAGE, $this->visit($link)->getContent());
    $this->decide($link, 'approve');
    $this->assertSame('pending', $this->stored('parent1_status', $sid));
    $this->assertSame([], $this->approvals);

    // The refused login is spent: returning again needs a new MitID login.
    $this->assertSame(403, $this->visit("$link/mitid/complete")->getStatusCode());
    $this->assertFalse($this->browser->has('mitid_workflow_id'));
  }

  /**
   * MitID identities the gate must refuse.
   */
  public static function refusedIdentities(): array {
    return [
      'the other parent' => [['cpr' => self::LARS_CPR], [], 403, 'Du er ikke den ventede forælder'],
      'no CPR from MitID' => [['name' => 'Freja'], [], 502, 'MitID returnerede ikke et CPR-nummer'],
      'request without a parent CPR' => [
        ['cpr' => self::FREJA_CPR],
        ['parent1_cpr' => ''],
        403,
        'Sagen mangler det forventede CPR-nummer',
      ],
    ];
  }

  /**
   * Returning without a MitID login is refused.
   */
  public function testReturnWithoutLogin(): void {
    $link = $this->link();
    $this->assertSame(403, $this->visit("$link/mitid/complete")->getStatusCode());
    $this->assertStringContainsString(self::LOGIN_PAGE, $this->visit($link)->getContent());
  }

  /**
   * A request without a parent CPR is only allowed when the setting is off.
   */
  public function testMissingParentCprAllowedBySetting(): void {
    $this->config('aabenforms_workflows.settings')->set('require_parent_cpr_match', FALSE)->save();
    $sid = (int) $this->createRequest(['parent1_cpr' => ''])->id();
    $link = $this->link(1, $sid);

    $this->assertSame(302, $this->returnFromMitId($link, ['cpr' => self::FREJA_CPR])->getStatusCode());
    $this->decide($link, 'approve');
    $this->assertSame('complete', $this->stored('parent1_status', $sid));

    // Switching it back on also stops a parent who is already logged in.
    $sid = (int) $this->createRequest(['parent1_cpr' => ''])->id();
    $link = $this->link(1, $sid);
    $this->assertSame(302, $this->returnFromMitId($link, ['cpr' => self::FREJA_CPR])->getStatusCode());
    $this->config('aabenforms_workflows.settings')->set('require_parent_cpr_match', TRUE)->save();
    $this->assertStringContainsString('Security verification failed', $this->decide($link, 'approve')->getContent());
    $this->assertSame('pending', $this->stored('parent1_status', $sid));

    // The setting never excuses an actual mismatch.
    $this->config('aabenforms_workflows.settings')->set('require_parent_cpr_match', FALSE)->save();
    $this->assertSame(403, $this->returnFromMitId($this->link(), ['cpr' => self::LARS_CPR])->getStatusCode());
  }

  /**
   * The verified parent sees the request with the child's CPR masked.
   */
  public function testVerifiedParentSeesTheForm(): void {
    $link = $this->link();
    $response = $this->returnFromMitId($link, ['cpr' => self::FREJA_CPR]);
    $this->assertSame(302, $response->getStatusCode());
    $this->assertStringEndsWith($link, $response->headers->get('Location'));

    $page = $this->visit($link)->getContent();
    $this->assertStringContainsString(self::DECISION_FORM, $page);
    $this->assertStringContainsString('010918-XXXX', $page);
    $this->assertStringNotContainsString(self::EMIL_CPR, $page);
    $this->assertStringContainsString('Emil &lt;script&gt;alert(1)&lt;/script&gt;', $page);
    $this->assertStringNotContainsString('<script>alert(1)', $page);
  }

  /**
   * A login for one parent and request opens nothing else in that browser.
   */
  public function testLoginIsScopedToOneParentAndRequest(): void {
    $other = (int) $this->createRequest()->id();
    $this->returnFromMitId($this->link(), ['cpr' => self::FREJA_CPR]);
    $this->assertStringContainsString(self::DECISION_FORM, $this->visit($this->link())->getContent());
    foreach ([$this->link(2), $this->link(1, $other)] as $link) {
      $this->assertStringContainsString(self::LOGIN_PAGE, $this->visit($link)->getContent());
    }
  }

  /**
   * A decision is stored for that parent once and cannot be changed.
   */
  #[DataProvider('decisions')]
  public function testDecisionIsRecordedOnce(int $parent, string $cpr, string $action, string $status, string $opposite): void {
    $link = $this->link($parent);
    $this->returnFromMitId($link, ['cpr' => $cpr]);

    $response = $this->decide($link, $action, 'Min kommentar');
    $this->assertStringEndsWith("/parent-approval/complete/$action", (string) $response->headers->get('Location'));
    $this->assertSame($status, $this->stored("parent{$parent}_status"));
    $this->assertSame('Min kommentar', $this->stored("parent{$parent}_comments"));
    $this->assertSame('pending', $this->stored('parent' . (3 - $parent) . '_status'));
    $approvals = $action === 'approve' ? ["parent{$parent}_approved:" . $this->submission->id()] : [];
    $this->assertSame($approvals, $this->approvals);

    $page = $this->decide($link, $opposite, 'Fortrudt')->getContent();
    $decided = $action === 'approve' ? 'approved' : 'rejected';
    $this->assertStringContainsString("You have already $decided this request", $page);
    $this->assertStringNotContainsString(self::DECISION_FORM, $page);
    $this->assertSame($status, $this->stored("parent{$parent}_status"));
    $this->assertSame('Min kommentar', $this->stored("parent{$parent}_comments"));
    $this->assertSame($approvals, $this->approvals);
  }

  /**
   * The decisions the parents can make.
   */
  public static function decisions(): array {
    return [
      'parent 1 approves' => [1, self::FREJA_CPR, 'approve', 'complete', 'reject'],
      'parent 2 approves' => [2, self::LARS_CPR, 'approve', 'complete', 'reject'],
      'parent 1 rejects' => [1, self::FREJA_CPR, 'reject', 'rejected', 'approve'],
    ];
  }

  /**
   * Submitting without a choice records nothing.
   */
  public function testDecisionIsRequired(): void {
    $link = $this->link();
    $this->returnFromMitId($link, ['cpr' => self::FREJA_CPR]);
    // A browser sends no value at all when neither option is chosen.
    foreach ([NULL, '', 'maybe'] as $action) {
      $this->assertStringContainsString(self::DECISION_FORM, $this->decide($link, $action)->getContent());
      $this->assertSame('pending', $this->stored('parent1_status'));
    }
    $this->assertSame([], $this->approvals);
  }

  /**
   * The identity is checked again when the decision is submitted.
   */
  public function testIdentityIsRecheckedAtSubmit(): void {
    $link = $this->link();
    $this->returnFromMitId($link, ['cpr' => self::FREJA_CPR]);
    $sessions = $this->container->get('aabenforms_mitid.session_manager');

    $sessions->storeSession('wf_minted', ['cpr' => self::LARS_CPR]);
    $this->assertStringContainsString('Security verification failed', $this->decide($link, 'approve')->getContent());
    $this->assertSame('pending', $this->stored('parent1_status'));

    $sessions->deleteSession('wf_minted');
    $this->assertStringContainsString('Your MitID session has expired', $this->decide($link, 'approve')->getContent());
    $this->assertSame('pending', $this->stored('parent1_status'));
    $this->assertSame([], $this->approvals);
  }

}
