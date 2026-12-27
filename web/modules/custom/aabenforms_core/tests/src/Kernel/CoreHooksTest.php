<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_core\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Tests route access, the login redirects and the audit log purge on cron.
 */
#[Group('aabenforms_core')]
class CoreHooksTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'key',
    'encrypt',
    'domain',
    'webform',
    'aabenforms_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    $this->installConfig(['aabenforms_core']);
    // Uid 1 bypasses permissions; the accounts below must not be it.
    $this->createUser();
  }

  /**
   * Each route opens for its own permission only.
   */
  #[DataProvider('protectedRoutes')]
  public function testRouteAccess(string $route, array $parameters, string $permission): void {
    $url = Url::fromRoute($route, $parameters);
    $others = array_diff(['access aabenforms admin', 'access webform api', 'access content'], [$permission]);

    $this->assertTrue($url->access($this->createUser([$permission])));
    $this->assertFalse($url->access($this->createUser($others)));
  }

  /**
   * Routes that expose cases, traces or citizen data.
   */
  public static function protectedRoutes(): array {
    $admin = 'access aabenforms admin';
    $api = 'access webform api';
    return [
      'dashboard' => ['aabenforms_core.dashboard', [], $admin],
      'trace list' => ['aabenforms_core.trace_list', [], $admin],
      'trace' => ['aabenforms_core.trace', ['sid' => 1], $admin],
      'readiness' => ['aabenforms_core.readiness', [], $admin],
      'webform' => ['aabenforms_core.webform_api', ['id' => 'x'], $api],
      'submit' => ['aabenforms_core.webform_submit', ['id' => 'x'], $api],
      'prefill' => ['aabenforms_core.prefill', ['webform_id' => 'x'], $api],
    ];
  }

  /**
   * Cron deletes audit rows past the period, keeps the rest, and 0 keeps all.
   */
  public function testCronPurgesOnlyExpiredAuditRows(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    foreach (['expired' => 31, 'kept' => 29] as $action => $days) {
      $this->container->get('database')->insert('aabenforms_audit_log')->fields([
        'uid' => 0,
        'action' => $action,
        'identifier_hash' => hash('sha256', $action),
        'purpose' => 'test',
        'status' => 'success',
        'timestamp' => $now - $days * 86400,
      ])->execute();
    }
    $actions = fn (): array => $this->container->get('database')->select('aabenforms_audit_log', 'a')
      ->fields('a', ['action'])->orderBy('id')->execute()->fetchCol();
    $settings = $this->config('aabenforms_core.settings');

    $settings->set('audit.retention_days', 0)->save();
    aabenforms_core_cron();
    $this->assertSame(['expired', 'kept'], $actions());

    $settings->set('audit.retention_days', 30)->save();
    aabenforms_core_cron();
    $this->assertSame(['kept'], $actions());
  }

  /**
   * Only dashboard users without an explicit destination land on it.
   */
  public function testLoginRedirect(): void {
    $admin = $this->createUser(['access aabenforms admin']);
    $citizen = $this->createUser(['access content']);

    $cases = [
      [$admin, [], TRUE],
      [$admin, ['destination' => '/x'], FALSE],
      [$citizen, [], FALSE],
    ];
    foreach ($cases as [$account, $query, $expected]) {
      $request = Request::create('/user/login', 'GET', $query);
      $this->container->get('request_stack')->push($request);

      $state = (new FormState())->set('uid', $account->id());
      $form = [];
      aabenforms_core_user_login_form_redirect($form, $state);
      $redirect = $state->getRedirect();
      $this->assertSame($expected, $redirect instanceof Url && $redirect->getRouteName() === 'aabenforms_core.dashboard');

      aabenforms_core_user_login($account);
      $this->assertSame($expected ? '/admin/aabenforms' : ($query['destination'] ?? NULL), $request->query->get('destination'));
      $this->container->get('request_stack')->pop();
    }

    // A password reset must reach its own form, not the dashboard.
    $request = Request::create('/user/reset/2/1/x/login');
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'user.reset.login');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/user/reset/{uid}/{timestamp}/{hash}/login'));
    $this->container->get('request_stack')->push($request);
    aabenforms_core_user_login($admin);
    $this->container->get('request_stack')->pop();
    $this->assertFalse($request->query->has('destination'));
  }

}
