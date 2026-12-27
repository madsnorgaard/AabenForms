<?php

namespace Drupal\Tests\aabenforms_workflows\Kernel;

use Symfony\Component\Yaml\Yaml;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests aabenforms_workflows module integration.
 *
 * @group aabenforms_workflows
 */
class WorkflowsModuleTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'file',
    'key',
    'encrypt',
    'real_aes',
    'domain',
    'webform',
    'modeler_api',
    'eca',
    'eca_base',
    'eca_content',
    'eca_user',
    'aabenforms_core',
    // Hard dep declared in aabenforms_workflows.info.yml; needed since the
    // parent_cpr_verifier service injects aabenforms_mitid.session_manager.
    'aabenforms_mitid',
    'aabenforms_workflows',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('system', ['sequences']);
    // Don't install config to avoid schema validation issues in tests.
  }

  /**
   * Every plugin an exported flow or a BPMN template uses can be created.
   */
  public function testEcaActionsRegistered(): void {
    $this->enableModules([
      'options',
      'aabenforms_case',
      'aabenforms_digital_post',
      'aabenforms_digital_post_eca',
      'aabenforms_esdh',
      'aabenforms_institution',
      'aabenforms_kombit',
    ]);
    $this->installConfig(['aabenforms_digital_post']);
    $used = ['actions' => [], 'conditions' => [], 'events' => []];
    foreach (glob(dirname(DRUPAL_ROOT) . '/config/sync/eca.eca.*.yml') as $file) {
      $flow = Yaml::parseFile($file);
      foreach (array_keys($used) as $part) {
        foreach ($flow[$part] as $component) {
          $used[$part][$component['plugin']][] = basename($file);
        }
      }
    }
    foreach (glob(dirname(__DIR__, 3) . '/workflows/*.bpmn') as $file) {
      preg_match_all('/(?:ecaAction plugin|eca:action)="([^"]+)"/', file_get_contents($file), $matches);
      foreach ($matches[1] as $plugin) {
        $used['actions'][$plugin][] = basename($file);
      }
    }
    $managers = [
      'actions' => 'plugin.manager.action',
      'conditions' => 'plugin.manager.eca.condition',
      'events' => 'plugin.manager.eca.event',
    ];
    foreach ($managers as $part => $manager) {
      $this->assertNotEmpty($used[$part]);
      foreach ($used[$part] as $plugin => $files) {
        $this->assertTrue(\Drupal::service($manager)->hasDefinition($plugin), "$plugin, used in " . implode(', ', $files));
        \Drupal::service($manager)->createInstance($plugin);
      }
    }
  }

  /**
   * Tests BPMN templates are discoverable.
   */
  public function testBpmnTemplatesDiscoverable(): void {
    $template_manager = \Drupal::service('aabenforms_workflows.bpmn_template_manager');
    $templates = $template_manager->getAvailableTemplates();

    $this->assertIsArray($templates);
    // 13 templates ship in workflows/ today (the original 5 plus 8 added
    // in Phase B/C). Assert >= 5 to preserve the historical floor without
    // hard-coding a count that breaks whenever a new template is added.
    $this->assertGreaterThanOrEqual(5, count($templates), 'Should discover at least 5 BPMN templates');

    // Verify the historical 5 still exist.
    $this->assertArrayHasKey('building_permit', $templates, 'Building permit template should exist');
    $this->assertArrayHasKey('contact_form', $templates, 'Contact form template should exist');
    $this->assertArrayHasKey('company_verification', $templates, 'Company verification template should exist');
    $this->assertArrayHasKey('address_change', $templates, 'Address change template should exist');
    $this->assertArrayHasKey('foi_request', $templates, 'FOI request template should exist');

    // Verify template structure.
    $building_permit = $templates['building_permit'];
    $this->assertArrayHasKey('id', $building_permit);
    $this->assertArrayHasKey('name', $building_permit);
    $this->assertArrayHasKey('file', $building_permit);
    $this->assertArrayHasKey('description', $building_permit);
    $this->assertArrayHasKey('category', $building_permit);

    // Verify category is correctly parsed.
    $this->assertEquals('municipal', $building_permit['category']);
  }

  /**
   * Tests workflow services are available.
   */
  public function testWorkflowServicesAvailable(): void {
    // Test BpmnTemplateManager service.
    $bpmn_manager = \Drupal::service('aabenforms_workflows.bpmn_template_manager');
    $this->assertNotNull($bpmn_manager);
    $this->assertInstanceOf(
      'Drupal\aabenforms_workflows\Service\BpmnTemplateManager',
      $bpmn_manager,
      'BpmnTemplateManager service should be available'
    );

    // Test TemplateMetadata service.
    $metadata_service = \Drupal::service('aabenforms_workflows.template_metadata');
    $this->assertNotNull($metadata_service);
    $this->assertInstanceOf(
      'Drupal\aabenforms_workflows\Service\WorkflowTemplateMetadata',
      $metadata_service,
      'TemplateMetadata service should be available'
    );

    // Test TemplateInstantiator service.
    $instantiator = \Drupal::service('aabenforms_workflows.template_instantiator');
    $this->assertNotNull($instantiator);
    $this->assertInstanceOf(
      'Drupal\aabenforms_workflows\Service\WorkflowTemplateInstantiator',
      $instantiator,
      'TemplateInstantiator service should be available'
    );

    // Test ApprovalToken service.
    $token_service = \Drupal::service('aabenforms_workflows.approval_token');
    $this->assertNotNull($token_service);
    $this->assertInstanceOf(
      'Drupal\aabenforms_workflows\Service\ApprovalTokenService',
      $token_service,
      'ApprovalToken service should be available'
    );
  }

  /**
   * Tests ECA entity storage is available for workflows.
   */
  public function testEcaEntityStorageAvailable(): void {
    $entity_type_manager = \Drupal::entityTypeManager();

    // Verify ECA entity type exists.
    $this->assertTrue($entity_type_manager->hasDefinition('eca'), 'ECA entity type should be defined');

    // Get ECA storage.
    $eca_storage = $entity_type_manager->getStorage('eca');
    $this->assertNotNull($eca_storage, 'ECA storage should be available');
  }

  /**
   * Tests webform entity storage is available.
   */
  public function testWebformEntityStorageAvailable(): void {
    $entity_type_manager = \Drupal::entityTypeManager();

    // Verify webform entity type exists.
    $this->assertTrue($entity_type_manager->hasDefinition('webform'), 'Webform entity type should be defined');

    // Get webform storage.
    $webform_storage = $entity_type_manager->getStorage('webform');
    $this->assertNotNull($webform_storage, 'Webform storage should be available');
  }

  /**
   * Tests approval token service functionality.
   */
  public function testApprovalTokenService(): void {
    $token_service = \Drupal::service('aabenforms_workflows.approval_token');

    $submission_id = 123;
    $parent_number = 1;

    // Generate token.
    $token = $token_service->generateToken($submission_id, $parent_number);
    $this->assertNotEmpty($token, 'Token should be generated');
    $this->assertIsString($token);
    $this->assertGreaterThan(20, strlen($token), 'Token should be at least 20 characters');

    // Valid token should validate.
    $is_valid = $token_service->validateToken($submission_id, $parent_number, $token);
    $this->assertTrue($is_valid, 'Valid token should validate');

    // Invalid tokens should fail.
    $is_valid_invalid = $token_service->validateToken($submission_id, $parent_number, 'invalid_token');
    $this->assertFalse($is_valid_invalid, 'Invalid token should not validate');

    // Wrong submission ID should fail.
    $is_valid_wrong_sid = $token_service->validateToken(456, $parent_number, $token);
    $this->assertFalse($is_valid_wrong_sid, 'Token with wrong submission ID should not validate');

    // Wrong parent number should fail.
    $is_valid_wrong_parent = $token_service->validateToken($submission_id, 2, $token);
    $this->assertFalse($is_valid_wrong_parent, 'Token with wrong parent number should not validate');

    // Tokens for different submissions should be unique.
    $token2 = $token_service->generateToken(124, $parent_number);
    $this->assertNotEquals($token, $token2, 'Tokens for different submissions should be unique');
  }

  /**
   * Tests routes are registered.
   */
  public function testRoutesRegistered(): void {
    // Verify routing file exists.
    $module_handler = \Drupal::moduleHandler();
    $module_path = $module_handler->getModule('aabenforms_workflows')->getPath();
    $routing_file = DRUPAL_ROOT . '/' . $module_path . '/aabenforms_workflows.routing.yml';

    $this->assertFileExists($routing_file, 'Routing file should exist');

    // Parse routing file to verify routes are defined.
    $routes = Yaml::parseFile($routing_file);
    $this->assertIsArray($routes, 'Routes should be defined');

    // Verify key routes exist in routing file.
    $this->assertArrayHasKey('aabenforms_workflows.parent_approval', $routes, 'Parent approval route should be defined');
    $this->assertArrayHasKey('aabenforms_workflows.template_browser', $routes, 'Template browser route should be defined');
    $this->assertArrayHasKey('aabenforms_workflows.template_wizard', $routes, 'Template wizard route should be defined');
  }

  /**
   * Tests module hooks are implemented.
   */
  public function testModuleHooksImplemented(): void {
    $module_handler = \Drupal::moduleHandler();

    // Verify module has .module file with hook implementations.
    $module_path = $module_handler->getModule('aabenforms_workflows')->getPath();
    $this->assertFileExists(DRUPAL_ROOT . '/' . $module_path . '/aabenforms_workflows.module', 'Module file should exist');

    // Verify hook functions exist.
    $this->assertTrue(
      function_exists('aabenforms_workflows_help'),
      'hook_help should be implemented'
    );
    $this->assertTrue(
      function_exists('aabenforms_workflows_mail'),
      'hook_mail should be implemented'
    );
    $this->assertTrue(
      function_exists('aabenforms_workflows_theme'),
      'hook_theme should be implemented'
    );
  }

  /**
   * Tests BPMN template loading and validation.
   */
  public function testBpmnTemplateLoading(): void {
    $template_manager = \Drupal::service('aabenforms_workflows.bpmn_template_manager');

    // Load building permit template.
    $xml = $template_manager->loadTemplate('building_permit');
    $this->assertNotNull($xml, 'Should load building permit template');
    $this->assertInstanceOf(\SimpleXMLElement::class, $xml);

    // Verify BPMN structure.
    $namespaces = $xml->getNamespaces(TRUE);
    $this->assertArrayHasKey('bpmn', $namespaces, 'BPMN namespace should be present');

    // Validate template. validateTemplate() returns bool; errors are
    // surfaced separately via getValidationErrors().
    $validation = $template_manager->validateTemplate('building_permit');
    $this->assertTrue($validation, 'Building permit template should be valid');
    $this->assertEmpty($template_manager->getValidationErrors(), 'Valid template should have no errors');
  }

  /**
   * Tests module dependencies are met.
   */
  public function testModuleDependencies(): void {
    $module_handler = \Drupal::moduleHandler();

    // Verify required dependencies are enabled.
    $this->assertTrue($module_handler->moduleExists('eca'), 'ECA module should be enabled');
    $this->assertTrue($module_handler->moduleExists('webform'), 'Webform module should be enabled');
    $this->assertTrue($module_handler->moduleExists('aabenforms_core'), 'ÅbenForms Core module should be enabled');

    // Verify aabenforms_workflows is enabled.
    $this->assertTrue($module_handler->moduleExists('aabenforms_workflows'), 'ÅbenForms Workflows module should be enabled');
  }

  /**
   * Tests action plugin files exist.
   */
  public function testActionPluginFilesExist(): void {
    $module_handler = \Drupal::moduleHandler();
    $module_path = $module_handler->getModule('aabenforms_workflows')->getPath();
    $plugin_path = DRUPAL_ROOT . '/' . $module_path . '/src/Plugin/Action';

    // Verify action plugin files exist.
    $this->assertFileExists($plugin_path . '/MitIdValidateAction.php', 'MitID validate action file should exist');
    $this->assertFileExists($plugin_path . '/CprLookupAction.php', 'CPR lookup action file should exist');
    $this->assertFileExists($plugin_path . '/CvrLookupAction.php', 'CVR lookup action file should exist');
    $this->assertFileExists($plugin_path . '/AuditLogAction.php', 'Audit log action file should exist');
    $this->assertFileExists($plugin_path . '/SendApprovalEmailAction.php', 'Send approval email action file should exist');
    $this->assertFileExists($plugin_path . '/AabenFormsActionBase.php', 'Action base class should exist');
  }

}
