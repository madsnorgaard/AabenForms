<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel;

use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the settings of every workflow action.
 *
 * Covers all actions the modules provide, so a new one is included without
 * changing this test.
 */
#[Group('aabenforms_workflows')]
class ActionSettingsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'options',
    'file',
    'key',
    'encrypt',
    'real_aes',
    'domain',
    'webform',
    'modeler_api',
    'eca',
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_webform',
    'aabenforms_case',
    'aabenforms_institution',
    'aabenforms_esdh',
    'aabenforms_kombit',
    'aabenforms_digital_post',
    'aabenforms_digital_post_eca',
    'aabenforms_digital_post_queue',
    'aabenforms_workflows',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('aabenforms_digital_post.settings')->set('test_mode', 'fake_db')->save();
  }

  /**
   * Every action plugin of the AabenForms modules, with its default settings.
   *
   * @return array<string, \Drupal\Core\Action\ActionInterface>
   *   The actions keyed by plugin id.
   */
  protected function actions(): array {
    $manager = $this->container->get('plugin.manager.eca.action')->getDecoratedActionManager();
    $ids = array_keys(array_filter($manager->getDefinitions(), static fn (array $definition): bool => str_starts_with((string) $definition['provider'], 'aabenforms_')));
    return array_combine($ids, array_map(static fn (string $id) => $manager->createInstance($id), $ids));
  }

  /**
   * Submits an action's settings form.
   *
   * @param \Drupal\Core\Plugin\PluginFormInterface $action
   *   The action.
   * @param callable $value
   *   Returns the value to enter, from the element and its key.
   *
   * @return array{array<string, mixed>, string[]}
   *   The entered values and the error messages.
   */
  protected function submitSettings(PluginFormInterface $action, callable $value): array {
    $form = new class($action) implements FormInterface {

      public function __construct(protected PluginFormInterface $action) {}

      /**
       * {@inheritdoc}
       */
      public function getFormId(): string {
        return 'action_settings_test';
      }

      /**
       * {@inheritdoc}
       */
      public function buildForm(array $form, FormStateInterface $form_state): array {
        return $this->action->buildConfigurationForm($form, $form_state);
      }

      /**
       * {@inheritdoc}
       */
      public function validateForm(array &$form, FormStateInterface $form_state): void {
        $this->action->validateConfigurationForm($form, $form_state);
      }

      /**
       * {@inheritdoc}
       */
      public function submitForm(array &$form, FormStateInterface $form_state): void {
        $this->action->submitConfigurationForm($form, $form_state);
      }

    };
    $values = [];
    foreach ($action->buildConfigurationForm([], new FormState()) as $key => $element) {
      if (is_array($element) && !str_starts_with($key, '#') && $element['#type'] !== 'details') {
        $values[$key] = $value($element, $key);
      }
    }
    $form_state = (new FormState())->setValues($values);
    $this->container->get('form_builder')->submitForm($form, $form_state);
    return [$values, array_map('strval', $form_state->getErrors())];
  }

  /**
   * What an administrator enters in the settings form is what is saved.
   */
  public function testEnteredSettingsAreSaved(): void {
    $actions = $this->actions();
    $this->assertGreaterThan(40, count($actions));
    $problems = [];
    foreach ($actions as $id => $action) {
      $this->assertInstanceOf(ConfigurableInterface::class, $action, $id);
      $this->assertInstanceOf(PluginFormInterface::class, $action, $id);
      $defaults = $action->getConfiguration();

      [$entered, $errors] = $this->submitSettings($action, static fn (array $element, string $key): mixed => match ($element['#type']) {
        'checkbox' => empty($element['#default_value']) ? 1 : NULL,
        'select', 'radios' => array_key_last($element['#options']),
        'number' => ($element['#min'] ?? 0) + 1,
        default => substr("ny_$key", 0, $element['#maxlength'] ?? NULL),
      });

      $saved = $action->getConfiguration();
      $problems[$id] = array_filter([
        'form errors' => $errors,
        'no field' => array_keys(array_diff_key($defaults, $entered)),
        'no default' => array_keys(array_diff_key($entered, $defaults)),
        'not saved' => array_keys(array_filter($entered, static fn (mixed $value, string $key): bool => ($saved[$key] ?? NULL) != $value, ARRAY_FILTER_USE_BOTH)),
      ]);
    }
    $this->assertSame([], array_filter($problems));
  }

  /**
   * The exported flows only use settings their actions have.
   */
  public function testExportedFlowsUseKnownSettings(): void {
    $actions = $this->actions();
    $files = glob(DRUPAL_ROOT . '/../config/sync/eca.eca.*.yml');
    $this->assertNotEmpty($files);
    foreach ($files as $file) {
      foreach (Yaml::decode(file_get_contents($file))['actions'] ?? [] as $name => $action) {
        if (isset($actions[$action['plugin']])) {
          $unknown = array_diff_key($action['configuration'] ?? [], $actions[$action['plugin']]->defaultConfiguration());
          $this->assertSame([], array_keys($unknown), basename($file) . ": $name");
        }
      }
    }
  }

}
