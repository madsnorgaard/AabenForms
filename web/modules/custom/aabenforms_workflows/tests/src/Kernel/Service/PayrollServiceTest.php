<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Service;

use Drupal\aabenforms_workflows\Service\PayrollService;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests the payroll log written for each forwarded claim.
 *
 * @group aabenforms_workflows
 */
class PayrollServiceTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'key',
    'encrypt',
    'real_aes',
    'domain',
    'modeler_api',
    'eca',
    'webform',
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_workflows',
  ];

  /**
   * A claim is logged with its receipt id and a hashed employee id.
   */
  public function testForwardLogsTheClaim(): void {
    $this->installSchema('aabenforms_workflows', ['aabenforms_payroll_log']);
    $payroll = $this->container->get('aabenforms_workflows.payroll');

    $result = $payroll->forward('E1001', 'mileage', 38150, ['rute' => 'Århus']);

    $this->assertSame(PayrollService::STATUS_SUCCESS, $result['status']);
    $rows = $this->container->get('database')->select('aabenforms_payroll_log', 'l')->fields('l')->execute()->fetchAll();
    $this->assertCount(1, $rows);
    $this->assertSame($result['transaction_id'], $rows[0]->transaction_id);
    $this->assertSame(hash('sha256', 'E1001'), $rows[0]->employee_id_hash);
    $this->assertEquals(38150, $rows[0]->amount_cents);
    $this->assertSame('mileage', $rows[0]->claim_type);
    $this->assertSame(['rute' => 'Århus'], json_decode($rows[0]->payload, TRUE));

    $this->assertNotSame($result['transaction_id'], $payroll->forward('E1001', 'mileage', 100)['transaction_id']);
    $this->assertSame(2, $payroll->recentCount(60));

    $refused = $payroll->forward('', 'mileage', 100);
    $this->assertSame(PayrollService::REASON_VALIDATION, $refused['reason_code']);
    $this->assertSame(2, $payroll->recentCount(60), 'A claim without an employee is not logged');
  }

  /**
   * A claim that could not be stored is reported as failed.
   */
  public function testForwardReportsFailedWrite(): void {
    $result = $this->container->get('aabenforms_workflows.payroll')->forward('E1001', 'mileage', 100);
    $this->assertSame(PayrollService::STATUS_FAILURE, $result['status']);
    $this->assertSame(PayrollService::REASON_TRANSPORT, $result['reason_code']);
  }

}
