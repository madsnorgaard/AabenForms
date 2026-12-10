<?php

namespace Drupal\aabenforms_nemlogin\Controller;

use Drupal\aabenforms_core\Identity\LoginHandoff;
use Drupal\aabenforms_nemlogin\Service\NemloginSamlAuthenticator;
use Drupal\aabenforms_nemlogin\Service\NemloginSettingsBuilder;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Routing\TrustedRedirectResponse;
use OneLogin\Saml2\Auth as SamlAuth;
use OneLogin\Saml2\Settings as SamlSettings;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * NemLog-in OIOSAML 3 Service Provider endpoints.
 *
 * Mirrors MitIdController's security posture on the SAML rail: the workflow_id
 * bearer handle is always server-minted, the post-login return target is
 * origin-validated, and the RelayState only ever carries an opaque lookup token
 * (never the return URL directly). Both rails terminate in the same session
 * store, so the frontend consumes the result identically.
 */
class NemloginController extends ControllerBase {

  /**
   * The SAML authenticator.
   *
   * @var \Drupal\aabenforms_nemlogin\Service\NemloginSamlAuthenticator
   */
  protected NemloginSamlAuthenticator $authenticator;

  /**
   * The php-saml settings builder.
   *
   * @var \Drupal\aabenforms_nemlogin\Service\NemloginSettingsBuilder
   */
  protected NemloginSettingsBuilder $settingsBuilder;

  /**
   * One-time code handoff to the SPA (#156).
   */
  protected LoginHandoff $loginHandoff;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $instance = parent::create($container);
    $instance->authenticator = $container->get('aabenforms_nemlogin.authenticator');
    $instance->settingsBuilder = $container->get('aabenforms_nemlogin.settings_builder');
    $instance->loginHandoff = $container->get('aabenforms_core.login_handoff');
    return $instance;
  }

  /**
   * Whether the NemLog-in rail is configured and enabled.
   *
   * @return bool
   *   TRUE when enabled.
   */
  protected function enabled(): bool {
    return (bool) $this->config('aabenforms_nemlogin.settings')->get('enabled');
  }

  /**
   * Initiates a NemLog-in login (builds a signed AuthnRequest).
   *
   * Route: /nemlogin/login.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   A redirect to NemLog-in, or a 503 when the rail is not enabled.
   */
  public function login(Request $request): Response {
    if (!$this->enabled()) {
      return new JsonResponse(['error' => 'NemLog-in is not enabled'], 503);
    }

    // Server-mint the bearer handle; a client must never choose the session key.
    $workflowId = 'wf_' . bin2hex(random_bytes(16));
    $returnUrl = $this->safeReturnUrl($request);

    // A return to another origin (the SPA) gets the session through a
    // one-time code bound to this challenge (see LoginHandoff), never the
    // session id in the URL. Backend pages use the Drupal session.
    $challenge = '';
    if (preg_match('#^https?://#i', $returnUrl) && strtolower((string) parse_url($returnUrl, PHP_URL_HOST)) !== strtolower($request->getHost())) {
      $challenge = $request->query->get('client_challenge');
      if (!LoginHandoff::isValidChallenge($challenge)) {
        return new JsonResponse(['error' => 'client_challenge required'], 400);
      }
    }

    // RelayState is an opaque 128-bit token; the sensitive values live
    // server-side keyed by it. It is held in a keyvalue-expirable store (NOT a
    // session-bound PrivateTempStore): the ACS is a cross-site top-level POST
    // from nemlog-in.dk, so with a SameSite=Lax cookie the session is not sent
    // and a session-bound store would always miss. The token is the sole key
    // and is unguessable, so this is safe. TTL 10 minutes.
    $relayState = bin2hex(random_bytes(16));
    $this->relayStore()->setWithExpire('relay_' . $relayState, [
      'workflow_id' => $workflowId,
      'return_url' => $returnUrl,
      'client_challenge' => $challenge,
      'created' => time(),
    ], 600);

    try {
      $auth = new SamlAuth($this->settingsBuilder->buildSettings());
      // $stay = TRUE returns the redirect URL instead of exiting.
      $ssoUrl = $auth->login($relayState, [], FALSE, FALSE, TRUE);
      return new TrustedRedirectResponse($ssoUrl);
    }
    catch (\Exception $e) {
      $this->getLogger('aabenforms_nemlogin')->error('NemLog-in AuthnRequest failed: @e', ['@e' => $e->getMessage()]);
      return new JsonResponse(['error' => 'Could not start NemLog-in login'], 500);
    }
  }

  /**
   * Assertion Consumer Service: validates the assertion and mints a session.
   *
   * Route: /nemlogin/acs.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   A redirect to the return target with the session handle appended.
   */
  public function acs(Request $request): Response {
    if (!$this->enabled()) {
      return new JsonResponse(['error' => 'NemLog-in is not enabled'], 503);
    }

    $relayState = (string) $request->request->get('RelayState', '');
    $stateData = $relayState !== '' ? $this->relayStore()->get('relay_' . $relayState) : NULL;
    if (!$stateData) {
      $this->getLogger('aabenforms_nemlogin')->error('NemLog-in ACS: unknown or missing RelayState.');
      return new JsonResponse(['error' => 'Invalid or expired login state'], 400);
    }
    $this->relayStore()->delete('relay_' . $relayState);

    $samlResponse = (string) $request->request->get('SAMLResponse', '');
    if ($samlResponse === '') {
      return new JsonResponse(['error' => 'Missing SAMLResponse'], 400);
    }

    try {
      $this->authenticator->authenticateResponse($samlResponse, $stateData['workflow_id']);
    }
    catch (\Exception $e) {
      $this->getLogger('aabenforms_nemlogin')->warning('NemLog-in ACS rejected: @e', ['@e' => $e->getMessage()]);
      $this->messenger()->addError($this->t('Login could not be completed.'));
      return new RedirectResponse('/');
    }

    // Bind the handle to the browser session (same-origin path). The SPA gets
    // a one-time code instead of the handle, exactly as the MitID rail does.
    $request->getSession()->set('mitid_workflow_id', $stateData['workflow_id']);
    $request->getSession()->set('mitid_authenticated', TRUE);

    $returnUrl = $stateData['return_url'];
    $challenge = (string) ($stateData['client_challenge'] ?? '');
    $redirectUrl = $challenge !== ''
      ? LoginHandoff::appendCode($returnUrl, $this->loginHandoff->issue($stateData['workflow_id'], $challenge))
      : $returnUrl;
    if (preg_match('#^https?://#i', $redirectUrl)) {
      return new TrustedRedirectResponse($redirectUrl);
    }
    return new RedirectResponse($redirectUrl);
  }

  /**
   * Single Logout Service endpoint.
   *
   * Route: /nemlogin/slo.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   A redirect to the homepage.
   */
  public function slo(Request $request): Response {
    $request->getSession()->remove('mitid_workflow_id');
    $request->getSession()->remove('mitid_authenticated');
    if ($this->enabled()) {
      try {
        $auth = new SamlAuth($this->settingsBuilder->buildSettings());
        $auth->processSLO();
      }
      catch (\Exception $e) {
        $this->getLogger('aabenforms_nemlogin')->warning('NemLog-in SLO: @e', ['@e' => $e->getMessage()]);
      }
    }
    return new RedirectResponse('/');
  }

  /**
   * Publishes the SP metadata (for the NemLog-in registration exchange).
   *
   * Route: /nemlogin/metadata.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The SP metadata XML, or a 500 when it cannot be built or is invalid.
   */
  public function metadata(): Response {
    try {
      $settings = new SamlSettings($this->settingsBuilder->buildSettings(), TRUE);
      $metadata = $settings->getSPMetadata();
      $errors = $settings->validateMetadata($metadata);
      if (!empty($errors)) {
        $this->getLogger('aabenforms_nemlogin')->error('Invalid SP metadata: @e', ['@e' => implode(', ', $errors)]);
        return new JsonResponse(['error' => 'Invalid SP metadata'], 500);
      }
      return new Response($metadata, 200, ['Content-Type' => 'text/xml']);
    }
    catch (\Exception $e) {
      $this->getLogger('aabenforms_nemlogin')->error('SP metadata failed: @e', ['@e' => $e->getMessage()]);
      return new JsonResponse(['error' => 'Could not build SP metadata'], 500);
    }
  }

  /**
   * Returns the token-keyed RelayState store (NOT session-bound).
   *
   * A keyvalue-expirable collection, so the cross-site ACS POST can read the
   * state by its opaque RelayState token without the browser sending a session
   * cookie.
   *
   * @return \Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface
   *   The expirable store.
   */
  protected function relayStore() {
    return \Drupal::service('keyvalue.expirable')->get('aabenforms_nemlogin_relay');
  }

  /**
   * Validates the return_url against open-redirect, matching the MitID guard.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return string
   *   A safe local path or trusted-origin URL; defaults to '/'.
   */
  protected function safeReturnUrl(Request $request): string {
    $returnUrl = (string) ($request->query->get('return_url') ?? '/');
    // Browsers normalise backslashes to '//', so a "/\evil.com" would escape.
    if (str_contains($returnUrl, '\\')) {
      return '/';
    }
    // They also drop tabs and newlines, which turns "/<TAB>/evil.com" into
    // a protocol-relative URL after the "//" check below has passed.
    if (preg_match('/[\x00-\x20\x7f]/', $returnUrl)) {
      return '/';
    }
    if (preg_match('#^https?://#i', $returnUrl)) {
      $currentHost = $request->getSchemeAndHttpHost();
      $host = parse_url($returnUrl, PHP_URL_SCHEME) . '://' . parse_url($returnUrl, PHP_URL_HOST);
      $port = parse_url($returnUrl, PHP_URL_PORT);
      $hostWithPort = $port ? $host . ':' . $port : $host;
      $allowed = array_filter([$currentHost, getenv('CORS_ALLOW_ORIGIN') ?: '']);
      if (!in_array($host, $allowed, TRUE) && !in_array($hostWithPort, $allowed, TRUE)) {
        return '/';
      }
      return $returnUrl;
    }
    if (str_starts_with($returnUrl, '//')) {
      return '/';
    }
    if (!str_starts_with($returnUrl, '/')) {
      $returnUrl = '/' . $returnUrl;
    }
    return $returnUrl;
  }

}
