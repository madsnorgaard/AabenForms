<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Plugin\Action;

use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Serialization\Yaml;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use Drupal\webform\WebformSubmissionInterface;

/**
 * Runs workflow actions with the real token, mail and audit services.
 */
abstract class WorkflowActionKernelTestBase extends KernelTestBase {

  use AssertMailTrait;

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
    'domain',
    'modeler_api',
    'eca',
    'eca_base',
    'eca_content',
    'webform',
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_case',
    'aabenforms_workflows',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('plugin.manager.mail')->setClass(FiberlessMailManager::class);
  }

  /**
   * Saves a submission with one textfield per value and exposes its tokens.
   */
  protected function submit(array $values): WebformSubmissionInterface {
    Webform::create([
      'id' => 'test_form',
      'title' => 'Test form',
      'elements' => Yaml::encode(array_map(fn () => ['#type' => 'textfield', '#title' => 'Field'], $values)),
    ])->save();
    $submission = WebformSubmission::create(['webform_id' => 'test_form', 'data' => $values]);
    $submission->save();
    $this->container->get('eca.token_services')->addTokenData('webform_submission', $submission);
    return $submission;
  }

  /**
   * Executes an action plugin with the given configuration.
   */
  protected function runAction(string $plugin_id, array $configuration = []): void {
    $this->container->get('plugin.manager.action')->createInstance($plugin_id, $configuration)->execute();
  }

  /**
   * Reads a token the action wrote.
   */
  protected function token(string $name): mixed {
    return $this->container->get('eca.token_services')->getTokenData($name);
  }

  /**
   * The recorded workflow steps as name => status.
   */
  protected function stepStatuses(): array {
    return array_column($this->container->get('aabenforms_core.workflow_execution_collector')->getSteps(), 'status', 'name');
  }

  /**
   * The audit log rows, oldest first.
   */
  protected function auditRows(): array {
    return $this->container->get('database')->select('aabenforms_audit_log', 'a')
      ->fields('a')
      ->orderBy('id')
      ->execute()
      ->fetchAll(FetchAs::Associative);
  }

}
