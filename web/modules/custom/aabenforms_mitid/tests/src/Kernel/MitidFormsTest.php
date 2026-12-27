<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_mitid\Kernel;

use Drupal\aabenforms_mitid\Form\DemoSessionForm;
use Drupal\aabenforms_mitid\Form\MitidSettingsForm;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\aabenforms_core\Traits\DemoEnvironmentTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests the MitID settings form and the demo identity form.
 *
 * @group aabenforms_mitid
 */
class MitidFormsTest extends KernelTestBase {

  use DemoEnvironmentTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'node',
    'domain',
    'key',
    'encrypt',
    'aabenforms_core',
    'aabenforms_mitid',
  ];

  /**
   * The administrator's browser session.
   */
  protected Session $browser;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    $this->browser = new Session(new MockArraySessionStorage());
    $request = Request::create('/');
    $request->setSession($this->browser);
    $this->container->get('request_stack')->push($request);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->restoreDemoEnvironment();
    parent::tearDown();
  }

  /**
   * Submits a form and asserts that it validates.
   */
  protected function submit(string $form, array $values, string $button = ''): void {
    $formState = (new FormState())->setValues($values + ($button === '' ? [] : ['op' => $button]));
    $this->container->get('form_builder')->submitForm($form, $formState);
    $this->assertSame([], $formState->getErrors());
  }

  /**
   * A demo identity can be tried under DDEV, and cleared again.
   */
  public function testDemoIdentityUnderLocalDevelopment(): void {
    $this->setDemoEnvironment('ddev');
    $sessions = $this->container->get('aabenforms_mitid.session_manager');

    $this->submit(DemoSessionForm::class, ['persona' => 'birthe']);
    $workflowId = $this->browser->get('mitid_workflow_id');
    $this->assertTrue($sessions->getSession($workflowId)['demo_seeded']);

    $this->submit(DemoSessionForm::class, [], 'Clear demo identity');
    $this->assertFalse($this->browser->has('mitid_workflow_id'));
    $this->assertNull($sessions->getSession($workflowId));
  }

  /**
   * No public site hands out an identity, not even the demo site.
   *
   * @testWith ["production"]
   *           ["demo_site"]
   */
  public function testDemoIdentityRefusedOnPublicSite(string $environment): void {
    $this->setDemoEnvironment($environment);
    $this->submit(DemoSessionForm::class, ['persona' => 'birthe']);
    $this->assertFalse($this->browser->has('mitid_workflow_id'));
    $this->assertCount(1, $this->container->get('messenger')->messagesByType('error'));
  }

  /**
   * Saving with an empty secret field keeps the secret and never shows it.
   */
  public function testBlankSecretKeepsStoredSecret(): void {
    $config = $this->config('aabenforms_mitid.settings');
    $config->set('client_secret', 'stored-secret')->save();
    $form = $this->container->get('form_builder')->getForm(MitidSettingsForm::class);
    array_walk_recursive($form, function (mixed $value, string|int $key): void {
      if (is_scalar($value) || $value instanceof \Stringable) {
        $this->assertStringNotContainsString('stored-secret', (string) $value, (string) $key);
      }
    });

    $values = [
      'issuer' => 'https://idp.example',
      'authorization_endpoint' => 'https://idp.example/auth',
      'token_endpoint' => 'https://idp.example/token',
      'userinfo_endpoint' => 'https://idp.example/userinfo',
      'client_id' => 'kommune',
      'client_secret' => '',
      'required_assurance_level' => 'high',
      'pkce_enabled' => TRUE,
      'scopes' => "openid\n\n mitid \n",
    ];
    $this->submit(MitidSettingsForm::class, $values);
    $saved = $this->config('aabenforms_mitid.settings');
    $this->assertSame('stored-secret', $saved->get('client_secret'));
    $this->assertSame('high', $saved->get('security.required_assurance_level'));
    $this->assertSame(['openid', 'mitid'], $saved->get('scopes'));

    $this->submit(MitidSettingsForm::class, ['client_secret' => 'new-secret'] + $values);
    $this->assertSame('new-secret', $this->config('aabenforms_mitid.settings')->get('client_secret'));
  }

}
