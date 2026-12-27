<?php

namespace Drupal\aabenforms_core\Controller;

use Drupal\aabenforms_core\Address\SubmissionAddressVerifier;
use Drupal\aabenforms_core\Exception\SubmissionIntegrityException;
use Drupal\aabenforms_core\Identity\SubmissionIdentityBinder;
use Drupal\aabenforms_core\Service\CprAccess;
use Drupal\aabenforms_core\Service\TraceStore;
use Drupal\aabenforms_core\Service\WebformStructure;
use Drupal\aabenforms_core\Service\WorkflowExecutionCollector;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Controller\ControllerBase;
use Drupal\webform\Entity\Webform;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Simple REST controller for webform access (bypasses JSON:API permissions).
 */
class WebformApiController extends ControllerBase {

  /**
   * The element key of the citizen's declaration checkbox (KL component 7).
   */
  public const DECLARATION_KEY = 'erklaering';

  /**
   * The workflow execution collector.
   */
  protected WorkflowExecutionCollector $executionCollector;

  /**
   * The trace store.
   */
  protected TraceStore $traceStore;

  /**
   * Binds submissions to the verified identity and the register.
   */
  protected SubmissionIdentityBinder $identityBinder;

  /**
   * Wizard pages and GEDISA guidance of a webform.
   */
  protected WebformStructure $structure;

  /**
   * Checks submitted addresses against the address register.
   */
  protected SubmissionAddressVerifier $addressVerifier;

  /**
   * Decides which elements hold a CPR number.
   */
  protected CprAccess $cprAccess;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = parent::create($container);
    $instance->executionCollector = $container->get('aabenforms_core.workflow_execution_collector');
    $instance->traceStore = $container->get('aabenforms_core.trace_store');
    $instance->identityBinder = $container->get('aabenforms_core.submission_identity_binder');
    $instance->structure = $container->get('aabenforms_core.webform_structure');
    $instance->addressVerifier = $container->get('aabenforms_core.submission_address_verifier');
    $instance->cprAccess = $container->get('aabenforms_core.cpr_access');
    return $instance;
  }

  /**
   * Get webform by ID.
   *
   * Route: /api/webform/{id}
   *
   * @param string $id
   *   The webform machine name.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with webform data.
   */
  public function getWebform(string $id): JsonResponse {
    $webform = Webform::load($id);

    if (!$webform) {
      return new JsonResponse(['error' => 'Webform not found'], 404);
    }

    if (!$webform->access('view')) {
      return new JsonResponse(['error' => 'Access denied'], 403);
    }

    $data = [
      'data' => [
        'id' => $webform->id(),
        'type' => 'webform',
        'attributes' => [
          'id' => $webform->id(),
          'title' => $webform->label(),
          'description' => $webform->get('description'),
          'elements' => $webform->getElementsDecodedAndFlattened(),
          'pages' => $this->structure->pages($webform),
          'gedisa' => $this->structure->gedisa($webform),
          'settings' => $webform->getSettings(),
          'requires_mitid' => $this->webformRequiresMitId($webform->id()),
        ],
      ],
    ];

    return new JsonResponse($data);
  }

  /**
   * Persists the execution trace, resolving the case opened from the submission.
   *
   * Never lets a tracing failure break the submission response - the trace is
   * evidence, not part of the transaction.
   *
   * @param int $sid
   *   The submission id.
   * @param string $webform_id
   *   The webform machine name.
   * @param array $execution
   *   The collector's toArray() result.
   */
  protected function persistTrace(int $sid, string $webform_id, array $execution): void {
    try {
      $case_id = NULL;
      $case_ids = $this->entityTypeManager()->getStorage('aabenforms_case')->getQuery()
        ->accessCheck(FALSE)
        ->condition('submission_ref', $sid)
        ->range(0, 1)
        ->execute();
      if ($case_ids) {
        $case_id = (int) reset($case_ids);
      }
      $this->traceStore->save($sid, $webform_id, $case_id, $execution);
    }
    catch (\Exception $e) {
      $this->getLogger('aabenforms_core')->warning('Trace persist failed for submission @sid: @error', [
        '@sid' => $sid,
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Binds the submission to the verified MitID identity and the register.
   *
   * The session endpoint only ever hands the SPA masked CPRs (250692-XXXX).
   * The authoritative CPR lives server-side in the MitID session; the binder
   * fills the applicant from it, rejects a different applicant CPR, and takes
   * child, other parent and custody from the register (see
   * SubmissionIdentityBinder).
   *
   * @param \Drupal\webform\Entity\Webform $webform
   *   The webform.
   * @param string $workflow_id
   *   The workflow id the MitID session is stored under.
   * @param array $submission_data
   *   The submitted values.
   *
   * @return array
   *   The bound submission data.
   *
   * @throws \Drupal\aabenforms_core\Exception\SubmissionIntegrityException
   *   When a claim contradicts the session or the register.
   */
  protected function fillCprFromMitIdSession(Webform $webform, string $workflow_id, array $submission_data): array {
    if (!\Drupal::hasService('aabenforms_mitid.session_manager')) {
      return $submission_data;
    }
    $sm = \Drupal::service('aabenforms_mitid.session_manager');
    // Only a real, verified MitID session may seed a CPR into a submission. A
    // seeded demo session (demo_seeded) must not - defense in depth against a
    // fixated workflow_id becoming CPR takeover (see also the server-mint in
    // MitIdController::login()).
    $session = $sm->getSession($workflow_id);
    if (!$session || !empty($session['demo_seeded'])) {
      return $submission_data;
    }
    $cpr = $sm->getCprFromSession($workflow_id);
    if (!$cpr) {
      return $submission_data;
    }
    return $this->identityBinder->bind($webform, $cpr, $submission_data, $workflow_id, (array) ($session['representations'] ?? []));
  }

  /**
   * Rejects a submission whose required declaration checkbox is not ticked.
   *
   * Only the erklaering element is enforced here: it is the one checkbox the
   * GEDISA page structure requires on every form and it never sits behind
   * #states, so its #required can be honoured without evaluating conditions.
   *
   * @param \Drupal\webform\Entity\Webform $webform
   *   The webform.
   * @param array $submission_data
   *   The submitted values.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse|null
   *   A 422 response naming the field, or NULL when the data passes.
   */
  protected function validateDeclaration(Webform $webform, array $submission_data): ?JsonResponse {
    $element = $webform->getElement(self::DECLARATION_KEY);
    if (!$element || empty($element['#required']) || ($element['#type'] ?? '') !== 'checkbox') {
      return NULL;
    }
    $value = $submission_data[self::DECLARATION_KEY] ?? NULL;
    $ticked = $value === TRUE
      || $value === 1
      || (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], TRUE));
    if ($ticked) {
      return NULL;
    }
    $message = (string) ($element['#required_error'] ?? '');
    if ($message === '') {
      $message = 'Du skal bekræfte erklæringen, før du kan sende.';
    }
    return new JsonResponse([
      'error' => 'Validation failed',
      'field' => self::DECLARATION_KEY,
      'errors' => [self::DECLARATION_KEY => $message],
    ], 422);
  }

  /**
   * Rejects CPR and CVR values that do not have the right format.
   *
   * A masked CPR (DDMMYY-XXXX) passes: it is all the SPA holds, and the
   * identity binder replaces it from the MitID session or the register.
   *
   * @param array $elements
   *   The webform's flattened, decoded elements keyed by element key.
   * @param array $submission_data
   *   The submitted values.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse|null
   *   A 422 response naming the fields, or NULL when the data passes.
   */
  protected function validateNumbers(array $elements, array $submission_data): ?JsonResponse {
    $errors = [];
    foreach ($elements as $key => $element) {
      $key = (string) $key;
      $value = $submission_data[$key] ?? '';
      $text = is_scalar($value) ? preg_replace('/\s/', '', (string) $value) : NULL;
      if ($text === '') {
        continue;
      }
      if ($this->cprAccess->isCprElement($key, $element)) {
        if ($text === NULL || !preg_match('/^\d{6}-?(\d{4}|X{4})$/Di', $text)) {
          $errors[$key] = 'CPR-nummeret skal bestå af 10 cifre.';
        }
      }
      elseif (in_array($element['#type'] ?? '', ['cvr', 'cvr_field'], TRUE) || $key === 'cvr' || str_ends_with($key, '_cvr')) {
        if ($text === NULL || !preg_match('/^\d{8}$/D', $text)) {
          $errors[$key] = 'CVR-nummeret skal bestå af 8 cifre.';
        }
      }
    }
    if ($errors === []) {
      return NULL;
    }
    return new JsonResponse([
      'error' => 'Validation failed',
      'field' => array_key_first($errors),
      'errors' => $errors,
    ], 422);
  }

  /**
   * Whether any active ECA flow bound to this webform gates on MitID.
   *
   * The flow is the source of truth: a form requires MitID login exactly when
   * a flow listening to its submissions runs the aabenforms_mitid_validate
   * action. The SPA reads this flag and demands a MitID session before it
   * renders the form, so the identity gate is declared once (in the flow) and
   * enforced everywhere.
   *
   * @param string $webform_id
   *   The webform machine name.
   *
   * @return bool
   *   TRUE when a bound flow validates MitID.
   */
  protected function webformRequiresMitId(string $webform_id): bool {
    try {
      $storage = $this->entityTypeManager()->getStorage('eca');
    }
    catch (\Exception) {
      return FALSE;
    }
    foreach ($storage->loadMultiple() as $eca) {
      if (!$eca->status()) {
        continue;
      }
      $bound = FALSE;
      foreach ($eca->get('events') ?? [] as $event) {
        $type = $event['configuration']['type'] ?? '';
        if ($type === 'webform_submission ' . $webform_id) {
          $bound = TRUE;
          break;
        }
      }
      if (!$bound) {
        continue;
      }
      foreach ($eca->get('actions') ?? [] as $action) {
        if (($action['plugin'] ?? '') === 'aabenforms_mitid_validate') {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Submit webform data.
   *
   * Route: /api/webform/{id}/submit.
   *
   * @param string $id
   *   The webform machine name.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with submission result and workflow execution data.
   */
  public function submitWebform(string $id, Request $request): JsonResponse {
    $webform = Webform::load($id);

    if (!$webform) {
      return new JsonResponse(['error' => 'Webform not found'], 404);
    }

    if (!$webform->access('submission_create')) {
      return new JsonResponse(['error' => 'Access denied'], 403);
    }

    // CSRF for a cross-origin SPA: reject a browser request whose Origin is not
    // the trusted frontend. A cookie-bound _csrf_token cannot be used here (the
    // SPA is on a different origin and has no session cookie). curl/server
    // clients send no Origin and fall through to the MitID + flood checks.
    $origin = $request->headers->get('Origin');
    if ($origin) {
      $allowed_origins = array_filter([$request->getSchemeAndHttpHost(), getenv('CORS_ALLOW_ORIGIN') ?: '']);
      if (!in_array($origin, $allowed_origins, TRUE)) {
        return new JsonResponse(['error' => 'Cross-origin request rejected'], 403);
      }
    }

    // Flood control: every accepted submission synchronously drives the full ECA
    // flow (CPR/CVR lookups, Digital Post), so cap bursts per client + form. A
    // rolling one-minute window blunts DoS / cost amplification while staying
    // generous for legitimate use and self-clearing (no hour-long lockouts).
    $flood = \Drupal::service('flood');
    $flood_id = $id . ':' . $request->getClientIp();
    if (!$flood->isAllowed('aabenforms_core.webform_submit', 30, 60, $flood_id)) {
      return new JsonResponse(['error' => 'Too many submissions, please try again later'], 429);
    }
    $flood->register('aabenforms_core.webform_submit', 60, $flood_id);

    $content = $request->getContent();
    $data = json_decode($content, TRUE);

    if (!$data || !isset($data['data'])) {
      return new JsonResponse(['error' => 'Invalid submission data'], 400);
    }

    $submission_data = $data['data']['attributes']['data'] ?? $data['data'];
    if (!is_array($submission_data)) {
      return new JsonResponse(['error' => 'Invalid submission data'], 400);
    }

    // The declaration (KL component 7) is the citizen's signature on the
    // content: a required erklaering checkbox must be ticked, and the SPA's
    // own check is only a convenience. Cheap, so it runs before the identity
    // work.
    if ($violation = $this->validateDeclaration($webform, $submission_data)) {
      return $violation;
    }

    $elements = $webform->getElementsDecodedAndFlattened();
    if ($violation = $this->validateNumbers($elements, $submission_data)) {
      return $violation;
    }

    // An address is a claim until the register confirms it: the stored
    // street, postcode and city come from the register, keyed by the DAR id.
    $addresses = $this->addressVerifier->verify($elements, $submission_data);
    if ($addresses->errors) {
      return new JsonResponse([
        'error' => 'Validation failed',
        'field' => array_key_first($addresses->errors),
        'errors' => $addresses->errors,
      ], 422);
    }
    if ($addresses->unavailable) {
      return new JsonResponse([
        'error' => 'Address service unavailable',
        'message' => 'Vi kan ikke bekræfte adressen lige nu. Prøv igen om lidt.',
      ], 503);
    }
    $submission_data = $addresses->data;

    // The SPA POSTs from a different origin than the backend cookie domain, so
    // the MitID session cookie is not shared. The unguessable workflow_id the
    // SPA holds from login travels in the payload instead; stash it on the
    // request so MitIdValidateAction can scope the identity gate to it when the
    // ECA workflow fires synchronously inside save() below.
    $workflow_id = $data['data']['attributes']['workflow_id']
      ?? $data['data']['workflow_id']
      ?? $data['workflow_id']
      ?? NULL;
    if (is_string($workflow_id) && $workflow_id !== '') {
      $request->attributes->set('aabenforms_workflow_id', $workflow_id);
      try {
        $submission_data = $this->fillCprFromMitIdSession($webform, $workflow_id, $submission_data);
      }
      catch (SubmissionIntegrityException $e) {
        // Audited by the binder; the reason code carries no personal data.
        return new JsonResponse(['error' => 'Submission rejected', 'reason' => $e->reason], $e->httpStatus);
      }
    }

    // Server-side identity gate. If a flow behind this form validates MitID, a
    // submission without a valid MitID session is rejected here - the
    // requires_mitid flag is otherwise only advisory to the SPA, and demo-mode
    // gates must not be a bypass. This also turns the ECA-internal deny into an
    // early, cheap rejection (no synchronous external calls for an unauth POST).
    if ($this->webformRequiresMitId($id)) {
      $sm = \Drupal::hasService('aabenforms_mitid.session_manager')
        ? \Drupal::service('aabenforms_mitid.session_manager')
        : NULL;
      if (!is_string($workflow_id) || $workflow_id === '' || !$sm || !$sm->hasValidSession($workflow_id)) {
        return new JsonResponse(['error' => 'MitID authentication required'], 401);
      }
    }

    $values = [
      'webform_id' => $id,
      'entity_type' => NULL,
      'entity_id' => NULL,
      'in_draft' => FALSE,
      'uid' => $this->currentUser()->id(),
      'langcode' => $this->languageManager()->getCurrentLanguage()->getId(),
      'token' => Crypt::randomBytesBase64(),
      'uri' => $request->getRequestUri(),
      'remote_addr' => $request->getClientIp(),
      // Only the form's own fields are stored: encryption, retention and the
      // flows all work from the element definitions.
      'data' => array_intersect_key($submission_data, $elements),
    ];

    try {
      $submission = $this->entityTypeManager()
        ->getStorage('webform_submission')
        ->create($values);

      // ECA workflows fire synchronously during save().
      // The WorkflowExecutionCollector captures each step.
      $submission->save();

      $this->getLogger('aabenforms_core')->notice('Webform submission created: @sid for webform @webform', [
        '@sid' => $submission->id(),
        '@webform' => $id,
      ]);

      $response_data = [
        'data' => [
          'id' => $submission->id(),
          'type' => 'webform_submission',
          'attributes' => [
            'sid' => $submission->id(),
            'created' => $submission->getCreatedTime(),
            'completed' => $submission->getCompletedTime(),
          ],
        ],
      ];

      // Append workflow execution data if any steps were collected, and
      // persist the trace so the submission can be traced after the fact.
      if ($this->executionCollector->hasSteps()) {
        $execution = $this->executionCollector->toArray();
        $response_data['workflow'] = $execution;
        $this->persistTrace((int) $submission->id(), $id, $execution);
      }

      return new JsonResponse($response_data, 201);
    }
    catch (\Exception $e) {
      $this->getLogger('aabenforms_core')->error('Webform submission failed: @error', [
        '@error' => $e->getMessage(),
        '@trace' => $e->getTraceAsString(),
      ]);

      return new JsonResponse([
        'error' => 'Submission failed',
        'message' => 'An error occurred while processing your submission. Please try again.',
      ], 500);
    }
  }

}
