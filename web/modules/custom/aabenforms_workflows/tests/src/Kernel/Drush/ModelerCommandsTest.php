<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Drush;

use Composer\InstalledVersions;
use Drupal\aabenforms_workflows\Drush\ModelerCommands;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\aabenforms_core\Traits\DemoEnvironmentTrait;
use Drupal\eca\Entity\Eca;

/**
 * @coversDefaultClass \Drupal\aabenforms_workflows\Drush\ModelerCommands
 *
 * @group aabenforms_workflows
 */
class ModelerCommandsTest extends KernelTestBase {

  use DemoEnvironmentTrait;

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
   * Regressed flows are adopted with their label; owned flows are not saved.
   *
   * @covers ::adopt
   */
  public function testAdoptRepairsOnlyRegressedFlows(): void {
    // The command formats its output with Drush's dt().
    require_once InstalledVersions::getInstallPath('drush/drush') . '/includes/output.inc';
    $this->createFlow('owned', ['modeler_id' => 'workflow_modeler', 'label' => 'Owned']);
    $this->createFlow('regressed', ['modeler_id' => 'fallback', 'label' => 'Aktindsigt']);
    $this->createFlow('stripped', []);

    $command = new ModelerCommands($this->container->get('entity_type.manager'));
    $output = $this->bufferCommandOutput($command);
    $this->assertSame(ModelerCommands::EXIT_SUCCESS, $command->adopt());

    $this->assertMatchesRegularExpression('/\* regressed\s+\* stripped/', $output->fetch());
    $expected = ['owned' => 'Owned', 'regressed' => 'Aktindsigt', 'stripped' => 'stripped'];
    foreach ($expected as $id => $label) {
      $settings = $this->config("eca.eca.$id")->get('third_party_settings.modeler_api');
      $this->assertSame('workflow_modeler', $settings['modeler_id'], $id);
      $this->assertSame($label, $settings['label'], $id);
    }

    $this->assertSame(ModelerCommands::EXIT_SUCCESS, $command->adopt());
    $this->assertStringContainsString('All 3 flows already use', $output->fetch());
  }

  /**
   * Creates a bare flow with modeler_api settings.
   */
  protected function createFlow(string $id, array $settings): void {
    $flow = Eca::create([
      'id' => $id,
      'label' => $id,
      'events' => [],
      'conditions' => [],
      'gateways' => [],
      'actions' => [],
    ]);
    foreach ($settings as $key => $value) {
      $flow->setThirdPartySetting('modeler_api', $key, $value);
    }
    $flow->save();
  }

}
