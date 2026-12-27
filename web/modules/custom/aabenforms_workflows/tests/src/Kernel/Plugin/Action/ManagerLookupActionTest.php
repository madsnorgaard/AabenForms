<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Plugin\Action;

/**
 * @coversDefaultClass \Drupal\aabenforms_workflows\Plugin\Action\ManagerLookupAction
 *
 * @group aabenforms_workflows
 */
class ManagerLookupActionTest extends WorkflowActionKernelTestBase {

  /**
   * Only the directory decides who the manager is, not the submitted address.
   *
   * @dataProvider employees
   * @covers ::execute
   */
  public function testManagerComesFromTheDirectory(string $employee, string $email, string $status, string $step): void {
    $this->config('aabenforms_workflows.org_chart')->set('employees', [
      'E1001' => ['name' => 'Medarbejder', 'manager_email' => 'leder@example.dk'],
      'E1002' => ['name' => 'Uden leder'],
    ])->save();
    $this->submit(['employee_id' => $employee, 'manager_email' => 'selvvalgt@example.dk']);
    $this->runAction('aabenforms_manager_lookup', [
      'employee_id_token' => '[webform_submission:values:employee_id:raw]',
      'fallback_email_token' => '[webform_submission:values:manager_email:raw]',
      'result_token' => 'manager_email',
    ]);

    $this->assertSame($email, (string) $this->token('manager_email'));
    $this->assertSame($status, (string) $this->token('manager_email_status'));
    $this->assertSame(['Manager email resolved' => $step], $this->stepStatuses());
  }

  /**
   * Data provider for testManagerComesFromTheDirectory().
   */
  public static function employees(): array {
    return [
      'known' => ['E1001', 'leder@example.dk', 'found', 'completed'],
      'no manager' => ['E1002', '', 'not_found', 'skipped'],
      'unknown' => ['E9999', '', 'not_found', 'skipped'],
      'missing' => ['', '', 'not_found', 'skipped'],
    ];
  }

}
