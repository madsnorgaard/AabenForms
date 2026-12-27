<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel;

use Drupal\Core\Session\UserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\eca\Entity\Eca;
use Drupal\user\Entity\Role;

/**
 * Tests the cron, entity and operation hooks in aabenforms_workflows.module.
 *
 * @group aabenforms_workflows
 */
class WorkflowsModuleHooksTest extends KernelTestBase {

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
    'modeler_api',
    'eca',
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_workflows',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
  }

  /**
   * Cron switches off an abandoned replay capture, but not a running one.
   *
   * @dataProvider replayCaptures
   */
  public function testCronDisarmsAbandonedReplayCapture(?int $age, bool $still_armed): void {
    $state = $this->container->get('state');
    $state->set('_eca_internal_debug_mode', TRUE);
    if ($age !== NULL) {
      $state->set('_eca_internal_debug_test_started', $this->container->get('datetime.time')->getRequestTime() - $age);
    }
    aabenforms_workflows_cron();
    $this->assertSame($still_armed, $state->get('_eca_internal_debug_mode'));
    $this->assertSame($still_armed, $state->get('_eca_internal_debug_test_started') !== NULL);
  }

  /**
   * Data provider for testCronDisarmsAbandonedReplayCapture().
   */
  public static function replayCaptures(): array {
    return [
      'running test' => [900, TRUE],
      'abandoned test' => [901, FALSE],
      'unknown start' => [NULL, FALSE],
    ];
  }

  /**
   * Deleting a flow removes its wizard instance, except during a config sync.
   */
  public function testDeletingFlowRemovesItsWizardInstance(): void {
    foreach (['deleted', 'synced', 'other'] as $id) {
      $this->createFlow($id);
      $this->config("aabenforms_workflows.template_instance.$id")->set('id', $id)->save();
    }
    Eca::load('deleted')->delete();
    Eca::load('synced')->setSyncing(TRUE)->delete();

    $this->assertSame(
      ['aabenforms_workflows.template_instance.other', 'aabenforms_workflows.template_instance.synced'],
      $this->container->get('config.factory')->listAll('aabenforms_workflows.template_instance.'),
    );
  }

  /**
   * The flow diagram link needs the permission its route needs.
   */
  public function testFlowDiagramLinkNeedsPermission(): void {
    $flow = $this->createFlow('flow');
    $operations = fn (): array => $this->container->get('module_handler')->invoke('aabenforms_workflows', 'entity_operation', [$flow]);

    foreach (['viewer' => 'access content', 'editor' => 'administer workflows'] as $role => $permission) {
      Role::create(['id' => $role, 'label' => $role, 'permissions' => [$permission]])->save();
    }

    $this->container->get('current_user')->setAccount(new UserSession(['uid' => 2, 'roles' => ['viewer']]));
    $this->assertSame([], $operations());

    $this->container->get('current_user')->setAccount(new UserSession(['uid' => 3, 'roles' => ['editor']]));
    $url = $operations()['flow_diagram']['url'];
    $this->assertSame(['eca' => 'flow'], $url->getRouteParameters());
    $this->assertTrue($url->access());
  }

  /**
   * Creates a bare ECA flow.
   */
  protected function createFlow(string $id): Eca {
    $flow = Eca::create([
      'id' => $id,
      'label' => $id,
      'events' => [],
      'conditions' => [],
      'gateways' => [],
      'actions' => [],
    ]);
    $flow->save();
    return $flow;
  }

}
