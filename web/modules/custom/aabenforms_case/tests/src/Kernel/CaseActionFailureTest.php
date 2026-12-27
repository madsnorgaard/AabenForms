<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_case\Kernel;

use Drupal\aabenforms_case\Entity\AabenformsCase;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;

/**
 * Tests that case actions report failure and leave the case alone.
 *
 * Flows branch on the recorded status and the result tokens, so an action
 * that fails silently would let a flow send a decision that never happened.
 *
 * @group aabenforms_case
 */
class CaseActionFailureTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * Every action that changes an existing case, with a valid configuration.
   */
  protected const ACTIONS = [
    'aabenforms_case_transition' => ['target_status' => 'oplyst'],
    'aabenforms_case_decide' => ['afgoerelse_type' => 'medhold'],
    'aabenforms_case_partshoering' => ['state' => 'afventer'],
    'aabenforms_case_set_klagefrist' => [],
    'aabenforms_case_appeal' => [],
    'aabenforms_case_journal' => [],
  ];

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
    'real_aes',
    'domain',
    'modeler_api',
    'eca',
    'webform',
    'aabenforms_core',
    'aabenforms_case',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installEntitySchema('aabenforms_case');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log']);
  }

  /**
   * Creates a case and points the case_id token at it.
   */
  protected function makeCase(array $values): AabenformsCase {
    $case = AabenformsCase::create($values + ['title' => 'Sag', 'case_type' => 'friplads']);
    $case->save();
    $this->setToken('case_id', (string) $case->id());
    return $case;
  }

  /**
   * Sets an ECA token.
   */
  protected function setToken(string $name, mixed $value): void {
    $this->container->get('eca.token_services')->addTokenData($name, $value);
  }

  /**
   * Runs an action and returns the status of the step it recorded last.
   */
  protected function runAction(string $id, array $configuration = []): string {
    $this->container->set('aabenforms_core.workflow_execution_collector', NULL);
    $this->container->get('plugin.manager.action')
      ->createInstance($id, $configuration + ['case_id_token' => '[case_id]'])
      ->execute();
    $steps = $this->container->get('aabenforms_core.workflow_execution_collector')->getSteps();
    $this->assertCount(1, $steps, $id);
    return $steps[0]['status'];
  }

  /**
   * Reloads a case from the database.
   */
  protected function reload(AabenformsCase $case): AabenformsCase {
    return $this->container->get('entity_type.manager')->getStorage('aabenforms_case')->loadUnchanged($case->id());
  }

  /**
   * No case id, an unknown case and a broken database are reported failures.
   */
  public function testActionsReportFailure(): void {
    foreach (self::ACTIONS as $id => $configuration) {
      $this->assertSame('failed', $this->runAction($id, $configuration), "$id without a case id");
    }
    $this->setToken('case_id', '999');
    foreach (self::ACTIONS as $id => $configuration) {
      $this->assertSame('failed', $this->runAction($id, $configuration), "$id on an unknown case");
    }

    $this->container->get('database')->schema()->dropTable('aabenforms_case');
    foreach (self::ACTIONS as $id => $configuration) {
      $this->assertSame('failed', $this->runAction($id, $configuration), "$id with a broken database");
    }
    $this->assertSame('failed', $this->runAction('aabenforms_case_open', ['case_id_token' => 'new_case']));
    $this->assertNull($this->container->get('eca.token_services')->getTokenData('new_case'));
  }

  /**
   * The result token tells a flow whether the transition happened.
   */
  public function testTransitionOutcomeToken(): void {
    $case = $this->makeCase(['status' => 'modtaget']);
    $outcome = function (string $target): string {
      $this->runAction('aabenforms_case_transition', ['target_status' => $target, 'result_token' => 'moved']);
      return (string) $this->container->get('eca.token_services')->getTokenData('moved');
    };
    $this->assertSame('success', $outcome('oplyst'));
    $this->assertSame('failed', $outcome('paaklaget'));
    $this->assertSame('failed', $outcome(''));
    $this->assertSame('oplyst', $this->reload($case)->getStatus());
  }

  /**
   * A decision needs a known type and a case that is ready for one.
   */
  public function testDecisionIsRefused(): void {
    $case = $this->makeCase(['status' => 'oplyst']);
    $this->assertSame('failed', $this->runAction('aabenforms_case_decide', ['afgoerelse_type' => 'maaske']));
    $this->assertSame('oplyst', $this->reload($case)->getStatus());

    $case = $this->makeCase(['status' => 'lukket']);
    $this->assertSame('failed', $this->runAction('aabenforms_case_decide', ['afgoerelse_type' => 'medhold']));
    $this->assertNull($this->reload($case)->get('afgoerelse_type')->value);
  }

  /**
   * A partial refusal is adverse, and the reason for no hearing is kept.
   */
  public function testPartialRefusalNeedsAndRecordsExemption(): void {
    $case = $this->makeCase(['status' => 'oplyst']);
    $decision = ['afgoerelse_type' => 'delvist', 'klagevejledning' => 'Klag til Ankestyrelsen.'];
    $this->assertSame('failed', $this->runAction('aabenforms_case_decide', $decision));
    $this->assertSame('oplyst', $this->reload($case)->getStatus());

    $this->assertSame('completed', $this->runAction('aabenforms_case_decide', $decision + ['partshoering_exemption' => 'Egne oplysninger.']));
    $log = (string) $this->reload($case)->getRevisionLogMessage();
    $this->assertStringContainsString('Klag til Ankestyrelsen.', $log);
    $this->assertStringContainsString('Egne oplysninger.', $log);
  }

  /**
   * An unknown hearing state is refused rather than stored.
   */
  public function testUnknownHearingStateIsRefused(): void {
    $case = $this->makeCase(['status' => 'oplyst']);
    $before = $case->get('partshoering_state')->value;
    $this->assertSame('failed', $this->runAction('aabenforms_case_partshoering', ['state' => 'sprunget_over']));
    $this->assertSame($before, $this->reload($case)->get('partshoering_state')->value);
  }

  /**
   * Finding a case answers for this submission only.
   */
  public function testFindCaseForSubmission(): void {
    $found = function (): array {
      $this->runAction('aabenforms_case_find', ['result_token' => 'found']);
      $tokens = $this->container->get('eca.token_services');
      return [(string) $tokens->getTokenData('found'), (string) $tokens->getTokenData('found_status')];
    };
    $this->assertSame(['', 'not_found'], $found());

    Webform::create(['id' => 'friplads', 'title' => 'Friplads'])->save();
    $submissions = [];
    foreach ([0, 1] as $i) {
      $submissions[$i] = WebformSubmission::create(['webform_id' => 'friplads']);
      $submissions[$i]->save();
    }
    $case = $this->makeCase(['submission_ref' => $submissions[0]->id()]);

    $this->setToken('webform_submission', $submissions[0]);
    $this->assertSame([(string) $case->id(), 'found'], $found());
    $this->setToken('webform_submission', $submissions[1]);
    $this->assertSame(['', 'not_found'], $found());
  }

  /**
   * Reading cases does not include changing them.
   */
  public function testCaseAccess(): void {
    $this->createUser();
    $case = $this->makeCase([]);
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('aabenforms_case');
    $expected = [
      '' => [],
      'view aabenforms_case' => ['view'],
      'administer aabenforms_case' => ['view', 'update', 'delete', 'create'],
    ];
    foreach ($expected as $permission => $operations) {
      $account = $this->createUser(array_filter([$permission]));
      foreach (['view', 'update', 'delete'] as $operation) {
        $this->assertSame(in_array($operation, $operations, TRUE), $case->access($operation, $account), "$permission: $operation");
      }
      $this->assertSame(in_array('create', $operations, TRUE), $handler->createAccess(NULL, $account), "$permission: create");
    }
  }

}
