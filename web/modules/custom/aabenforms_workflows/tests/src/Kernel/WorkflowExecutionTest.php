<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;

/**
 * Runs a wizard-built flow through the ECA engine.
 *
 * @group aabenforms_workflows
 * @group aabenforms_eca
 */
class WorkflowExecutionTest extends KernelTestBase {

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
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_workflows',
  ];

  /**
   * {@inheritdoc}
   *
   * The custom action plugins ship no config schema yet (#186).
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
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
    foreach (['wizard_form', 'other_form'] as $id) {
      Webform::create(['id' => $id, 'title' => $id])->save();
    }

    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<bpmn:definitions xmlns:bpmn="http://www.omg.org/spec/BPMN/20100524/MODEL" xmlns:aabenforms="http://aabenforms.dk/bpmn/eca" id="d" targetNamespace="http://aabenforms.dk/bpmn">
  <bpmn:process id="p" isExecutable="true">
    <bpmn:startEvent id="Start"/>
    <bpmn:serviceTask id="Identity" name="Identity">
      <bpmn:extensionElements>
        <aabenforms:ecaAction plugin="aabenforms_mitid_validate">
          <aabenforms:config key="workflow_id_token">workflow_id</aabenforms:config>
          <aabenforms:config key="result_token">mitid_valid</aabenforms:config>
          <aabenforms:config key="session_data_token">mitid_session</aabenforms:config>
        </aabenforms:ecaAction>
      </bpmn:extensionElements>
    </bpmn:serviceTask>
    <bpmn:serviceTask id="Received" name="Received">
      <bpmn:extensionElements>
        <aabenforms:ecaAction plugin="aabenforms_audit_log">
          <aabenforms:config key="event_type">test_received</aabenforms:config>
          <aabenforms:config key="cpr_token">[mitid_session:cpr]</aabenforms:config>
        </aabenforms:ecaAction>
      </bpmn:extensionElements>
    </bpmn:serviceTask>
    <bpmn:endEvent id="End"/>
    <bpmn:sequenceFlow id="F1" sourceRef="Start" targetRef="Identity"/>
    <bpmn:sequenceFlow id="F2" sourceRef="Identity" targetRef="Received"/>
    <bpmn:sequenceFlow id="F3" sourceRef="Received" targetRef="End"/>
  </bpmn:process>
</bpmn:definitions>
XML;
    $result = $this->container->get('aabenforms_workflows.template_instantiator')->instantiate('contact_form', [
      'label' => 'Wizard flow',
      'webform_id' => 'wizard_form',
      'parameters' => [
        'workflow_label' => 'Wizard flow',
        'submitter_email_field' => 'email',
        'recipient_email' => 'team@example.test',
      ],
    ], $xml);
    $this->assertTrue($result['success'], $result['message']);
  }

  /**
   * The task after the identity check runs only for a verified citizen.
   */
  public function testWizardFlowStopsWithoutVerifiedIdentity(): void {
    $this->submit('wizard_form', 'wf_unknown');
    $this->assertSame([], $this->auditRows('test_received'));
    $this->assertCount(1, $this->auditRows('identity_denied'));

    \Drupal::service('aabenforms_mitid.session_manager')->storeSession('wf_known', ['cpr' => '0101904521']);
    $this->submit('wizard_form', 'wf_known');
    $this->assertSame([hash('sha256', '0101904521')], $this->auditRows('test_received'), 'Audited under the session CPR, hashed');
    $this->assertCount(1, $this->auditRows('identity_denied'));
  }

  /**
   * A wizard flow is bound to its own webform.
   */
  public function testWizardFlowIgnoresOtherWebforms(): void {
    $this->submit('other_form', 'wf_unknown');
    $this->assertSame([], $this->auditRows('identity_denied'));
  }

  /**
   * Saves a submission that carries a MitID session id.
   */
  protected function submit(string $webform_id, string $session): void {
    \Drupal::request()->attributes->set('aabenforms_workflow_id', $session);
    WebformSubmission::create(['webform_id' => $webform_id])->save();
  }

  /**
   * Identifier hashes of the audit rows written for an action.
   */
  protected function auditRows(string $action): array {
    return \Drupal::database()->select('aabenforms_audit_log', 'a')
      ->fields('a', ['identifier_hash'])
      ->condition('action', $action)
      ->execute()
      ->fetchCol();
  }

}
