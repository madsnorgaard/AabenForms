<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\HttpKernelUiHelperTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\webform\Entity\Webform;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the workflow wizard saves the flow the admin configured.
 */
#[Group('aabenforms_workflows')]
#[RunTestsInSeparateProcesses]
class WorkflowTemplateWizardTest extends KernelTestBase {

  use HttpKernelUiHelperTrait;
  use UserCreationTrait;

  protected const WIZARD = '/admin/aabenforms/workflow-templates/wizard';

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
    'bpmn_io',
    'eca',
    'eca_base',
    'eca_content',
    'eca_user',
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_workflows',
  ];

  /**
   * {@inheritdoc}
   *
   * The custom ECA actions ship no config schema (#186).
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    $this->installConfig(['system', 'user', 'webform']);
    foreach (['a_first_form', 'borgerhenvendelse'] as $id) {
      Webform::create([
        'id' => $id,
        'title' => $id,
        'elements' => Yaml::encode([
          'name' => ['#type' => 'textfield', '#title' => 'Navn'],
          'kontakt_mail' => ['#type' => 'email', '#title' => 'E-mail'],
        ]),
      ])->save();
    }
    $this->setUpCurrentUser(permissions: ['administer workflows']);
    // Form actions point at the main request, so the one the test kernel
    // starts with has to go.
    $this->container->get('request_stack')->pop();
  }

  /**
   * Fills in the current step and presses a button.
   */
  protected function press(string $button, array $values = []): void {
    $page = $this->getSession()->getPage();
    foreach ($values as $field => $value) {
      $page->fillField($field, $value);
    }
    // The "any form has errors" flag is static and outlives a request here.
    (new FormState())->clearErrors();
    $page->pressButton($button);
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Walks the contact form template up to the given step.
   */
  protected function walkTo(int $step, array $actions = []): void {
    $this->drupalGet(self::WIZARD . '?template_id=contact_form');
    $this->press('Next');
    $this->press('Next');
    // The field mapping is built from the saved form choice, so without
    // JavaScript it appears when the admin comes back to the step.
    $this->press('Next', ['webform_id' => 'borgerhenvendelse']);
    $this->press('Back');
    if ($step === 3) {
      return;
    }
    $this->press('Next', ['submitter_email_field' => 'kontakt_mail']);
    if ($step === 4) {
      return;
    }
    $this->press('Next', $actions + $this->actionValues());
    $this->press('Next');
    $this->assertSession()->pageTextContains('Step 6');
  }

  /**
   * Valid input for step 4.
   */
  protected function actionValues(): array {
    return [
      'workflow_label' => 'Kladde',
      'recipient_email' => 'kontakt@example.dk',
      'action_config[Task_SendConfirmation][subject]' => 'Tak for din henvendelse',
      'action_config[Task_SendConfirmation][body]' => 'Vi svarer snart.',
      'action_config[Task_SendConfirmation][recipient]' => '[email]',
    ];
  }

  /**
   * The template instances saved so far.
   */
  protected function instances(): array {
    return $this->container->get('aabenforms_workflows.template_instantiator')->getInstances();
  }

  /**
   * Every step's input ends up in the saved instance and the live flow.
   */
  public function testWizardSavesEveryStep(): void {
    $this->walkTo(6);
    $this->press('Create Workflow', ['workflow_label' => 'Borgerhenvendelser']);
    $this->assertSession()->pageTextContains('Borgerhenvendelser');

    $this->assertCount(1, $instances = $this->instances());
    $instance = $instances[0];
    $this->assertSame('Borgerhenvendelser', $instance['label']);
    $this->assertSame('contact_form', $instance['template_id']);
    $this->assertSame('borgerhenvendelse', $instance['webform_id']);
    $this->assertSame('kontakt_mail', $instance['configuration']['parameters']['submitter_email_field']);
    $this->assertSame('kontakt@example.dk', $instance['configuration']['parameters']['recipient_email']);
    $this->assertSame([
      'subject' => 'Tak for din henvendelse',
      'body' => 'Vi svarer snart.',
      'recipient' => '[email]',
    ], $instance['email_templates']['Task_SendConfirmation']);

    $flow = $this->container->get('entity_type.manager')->getStorage('eca')->load($instance['id']);
    $this->assertTrue($flow->status());
    $this->assertSame('webform_submission borgerhenvendelse', $flow->get('events')['webform_submit']['configuration']['type']);
    $this->assertArrayHasKey('action_Task_SendConfirmation', $flow->get('actions'));
  }

  /**
   * Unticking "activate" creates a flow that does not run.
   */
  public function testInactiveWorkflow(): void {
    $this->walkTo(6);
    $this->getSession()->getPage()->uncheckField('status');
    $this->press('Create Workflow');

    $this->assertCount(1, $instances = $this->instances());
    $this->assertFalse($this->container->get('entity_type.manager')->getStorage('eca')->load($instances[0]['id'])->status());
  }

  /**
   * No template or webform is chosen for the admin (#197).
   */
  public function testChoicesAreNeverPreselected(): void {
    $this->drupalGet(self::WIZARD);
    $this->press('Next');
    $this->assertSession()->pageTextContains('Available Templates field is required');

    $this->press('Next', ['template_id' => 'contact_form']);
    $this->press('Next');
    $this->assertSame('', $this->getSession()->getPage()->findField('webform_id')->getValue());
    $this->press('Next');
    $this->assertSession()->pageTextContains('Select Webform field is required');
    $this->assertSession()->pageTextContains('Step 3');
  }

  /**
   * Invalid settings keep the admin on the step.
   */
  public function testInvalidSettingsAreRefused(): void {
    $this->walkTo(4);
    $this->press('Next', ['recipient_email' => 'ikke-en-mail'] + $this->actionValues());
    $this->assertSession()->pageTextContains('ikke-en-mail is not valid');
    $this->press('Next', [
      'recipient_email' => 'kontakt@example.dk',
      'action_config[Task_SendConfirmation][subject]' => '',
    ]);
    $this->assertSession()->pageTextContains('Email Subject field is required');
    $this->assertSession()->pageTextContains('Step 4');
  }

  /**
   * Going back shows the values entered earlier.
   */
  public function testBackKeepsEnteredValues(): void {
    $this->walkTo(6);
    $this->press('Back');
    $this->press('Back');
    foreach ($this->actionValues() as $field => $value) {
      $this->assertSession()->fieldValueEquals($field, $value);
    }
    $this->press('Back');
    $this->assertSession()->fieldValueEquals('webform_id', 'borgerhenvendelse');
    $this->assertSession()->fieldValueEquals('submitter_email_field', 'kontakt_mail');
  }

  /**
   * A refused configuration creates nothing and keeps the admin's input.
   */
  public function testFailedCreationKeepsTheWizardOpen(): void {
    $this->drupalGet(self::WIZARD . '?template_id=contact_form');
    $this->press('Next');
    $this->press('Next');
    $this->press('Next', ['webform_id' => 'borgerhenvendelse']);
    $this->press('Next', $this->actionValues());
    $this->press('Next');
    $this->press('Create Workflow', ['workflow_label' => 'Uden e-mailfelt']);

    $this->assertSession()->pageTextContains('Required parameter missing: Submitter Email Field');
    $this->assertSession()->pageTextContains('Step 6');
    $this->assertSession()->fieldValueEquals('workflow_label', 'Uden e-mailfelt');
    $this->assertSame([], $this->instances());

    // The missing choice can be made without starting over.
    $this->press('Back');
    $this->press('Back');
    $this->press('Back');
    $this->press('Next', ['submitter_email_field' => 'kontakt_mail']);
    $this->press('Next');
    $this->press('Next');
    $this->press('Create Workflow', ['workflow_label' => 'Med e-mailfelt']);
    $this->assertSame(['Med e-mailfelt'], array_column($this->instances(), 'label'));
  }

  /**
   * Choosing another template starts over with that template's diagram.
   */
  public function testChangingTemplateReplacesTheDiagram(): void {
    $this->walkTo(3);
    $this->press('Back');
    $this->press('Back');
    $this->press('Next', ['template_id' => 'building_permit']);
    $diagram = $this->getSession()->getPage()->find('css', '#bpmn-xml-data')->getValue();
    $this->assertStringContainsString('aabenforms_mitid_validate', $diagram);
    $this->press('Next');
    $this->assertSession()->fieldValueEquals('webform_id', '');
    $this->press('Next', ['webform_id' => 'borgerhenvendelse']);
    $this->press('Back');
    $this->press('Next', ['applicant_email_field' => 'kontakt_mail', 'cpr_field' => 'name']);
    $settings = ['workflow_label' => 'Byggetilladelse', 'caseworker_email' => 'sagsbehandler@example.dk'];
    foreach (['Task_SendApproval', 'Task_SendRejection'] as $task) {
      $settings["action_config[$task][subject]"] = 'Din ansøgning';
      $settings["action_config[$task][body]"] = 'Vi har behandlet sagen.';
      $settings["action_config[$task][recipient]"] = '[email]';
    }
    $settings['action_config[Task_CaseWorkerReview][page_title]'] = 'Byggesag';
    $settings['action_config[Task_CaseWorkerReview][instructions]'] = 'Vurder sagen.';
    $this->press('Next', $settings);
    $this->press('Next');
    $this->press('Create Workflow');

    $this->assertCount(1, $instances = $this->instances());
    $this->assertSame('building_permit', $instances[0]['template_id']);
    $flow = $this->container->get('entity_type.manager')->getStorage('eca')->load($instances[0]['id']);
    $this->assertContains('aabenforms_mitid_validate', array_column($flow->get('actions'), 'plugin'));
  }

}
