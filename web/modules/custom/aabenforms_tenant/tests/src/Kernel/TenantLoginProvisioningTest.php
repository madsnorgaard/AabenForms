<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_tenant\Kernel;

use Drupal\aabenforms_tenant\Form\TenantSettingsForm;
use Drupal\Core\Form\FormState;
use Drupal\domain\Entity\Domain;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests what a login grants, from the settings form to the user account.
 *
 * @group aabenforms_tenant
 */
class TenantLoginProvisioningTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'options', 'node',
    'key', 'encrypt',
    'domain', 'domain_access',
    'aabenforms_core', 'aabenforms_mitid', 'aabenforms_tenant',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('domain');
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    $this->installConfig(['system', 'aabenforms_tenant']);
    Domain::create(['id' => 'aarhus', 'hostname' => 'aarhus.test', 'name' => 'Aarhus'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_domain_access',
      'entity_type' => 'user',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'domain'],
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_domain_access',
      'entity_type' => 'user',
      'bundle' => 'user',
    ])->save();

    $request = Request::create('/');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Saves the settings through the administration form.
   */
  protected function saveSettings(array $values): void {
    $formState = (new FormState())->setValues($values);
    $this->container->get('form_builder')->submitForm(TenantSettingsForm::class, $formState);
    $this->assertSame([], $formState->getErrors());
  }

  /**
   * Logs a user in, with claims from a verified session when given.
   */
  protected function logIn(?array $claims): UserInterface {
    if ($claims !== NULL) {
      $this->container->get('aabenforms_mitid.session_manager')->storeSession('wf_test', $claims);
      $this->container->get('request_stack')->getCurrentRequest()->getSession()->set('mitid_workflow_id', 'wf_test');
    }
    $user = $this->createUser();
    user_login_finalize($user);
    return $this->container->get('entity_type.manager')->getStorage('user')->loadUnchanged($user->id());
  }

  /**
   * Only a matching claim makes someone an employee.
   *
   * @dataProvider employeeClaimProvider
   */
  public function testEmployeeRole(string $rule, string $expected, ?array $claims, bool $granted): void {
    $this->saveSettings([
      'employee_claim_field' => 'email',
      'employee_claim_match' => $rule,
      'employee_claim_value' => $expected,
    ]);
    $this->assertSame($granted, $this->logIn($claims)->hasRole('aabenforms_employee'));
  }

  /**
   * Provides match rules and claims.
   */
  public static function employeeClaimProvider(): array {
    return [
      'equal' => ['equals', 'hr@kommune.example', ['email' => 'hr@kommune.example'], TRUE],
      'only a prefix of the claim' => ['equals', 'hr@', ['email' => 'hr@kommune.example'], FALSE],
      'starts with' => ['starts_with', 'hr@', ['email' => 'hr@kommune.example'], TRUE],
      'prefix later in the claim' => ['starts_with', 'hr@', ['email' => 'x-hr@kommune.example'], FALSE],
      'empty prefix matches nobody' => ['starts_with', '', ['email' => 'hr@kommune.example'], FALSE],
      'claim missing' => ['equals', 'hr@kommune.example', ['name' => 'Test'], FALSE],
      'claim is a list' => ['equals', 'hr@kommune.example', ['email' => ['hr@kommune.example']], FALSE],
      'no verified session' => ['equals', 'hr@kommune.example', NULL, FALSE],
    ];
  }

  /**
   * Without a configured claim nobody becomes an employee.
   */
  public function testEmployeeRoleIsOffByDefault(): void {
    $this->assertFalse($this->logIn(['email' => ''])->hasRole('aabenforms_employee'));
  }

  /**
   * The mapping typed in the form binds matching users to their tenant.
   */
  public function testTenantBindingFromForm(): void {
    $this->saveSettings([
      'claim_field' => 'cvr',
      'binding_map' => "20016175 | aarhus\r\nno separator\n|aarhus\n10150817|\n10150817|not_a_tenant",
    ]);
    $this->assertSame([
      ['claim_value' => '20016175', 'tenant_id' => 'aarhus'],
      ['claim_value' => '10150817', 'tenant_id' => 'not_a_tenant'],
    ], $this->config('aabenforms_tenant.settings')->get('tenant_binding.map'));

    $bound = static fn (UserInterface $user): array => array_column($user->get('field_domain_access')->getValue(), 'target_id');
    $this->assertSame(['aarhus'], $bound($this->logIn(['cvr' => '20016175'])));
    $this->assertSame([], $bound($this->logIn(['cvr' => '10150817'])));
  }

}
