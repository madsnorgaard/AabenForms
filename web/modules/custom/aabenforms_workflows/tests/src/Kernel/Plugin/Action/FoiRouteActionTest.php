<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Plugin\Action;

/**
 * @coversDefaultClass \Drupal\aabenforms_workflows\Plugin\Action\FoiRouteAction
 *
 * @group aabenforms_workflows
 */
class FoiRouteActionTest extends WorkflowActionKernelTestBase {

  protected const CONFIGURATION = [
    'caseworker_email' => 'aktindsigt@example.dk',
    'response_working_days' => 7,
    'requester_name_token' => '[webform_submission:values:requester_name:raw]',
    'requester_email_token' => '[webform_submission:values:requester_email:raw]',
    'request_text_token' => '[webform_submission:values:request_text:raw]',
    'reference_token' => '[webform_submission:sid]',
  ];

  /**
   * The case worker gets the request, the requester only a receipt.
   *
   * @covers ::execute
   */
  public function testRequestReachesCaseWorkerAndRequester(): void {
    // Friday 9 January 2026, so the deadline spans two weekends.
    $this->setRequestTime('2026-01-09 12:00');
    $submission = $this->submit([
      'requester_name' => 'Test Borger',
      'requester_email' => 'borger@example.dk',
      'request_text' => 'Alle referater om skolebyggeriet.',
    ]);
    $this->runAction('aabenforms_foi_route', self::CONFIGURATION);

    $reference = 'FOI-' . $submission->id();
    [$notification, $receipt] = $this->getMails();
    $this->assertSame('aktindsigt@example.dk', $notification['to']);
    foreach ([$reference, '2026-01-20', 'Test Borger', 'borger@example.dk', 'Alle referater om skolebyggeriet.'] as $expected) {
      $this->assertStringContainsString($expected, $notification['subject'] . $notification['body']);
    }
    $this->assertSame('borger@example.dk', $receipt['to']);
    $this->assertStringContainsString($reference, $receipt['subject']);
    $this->assertStringContainsString('2026-01-20', $receipt['body']);

    [$audit] = $this->auditRows();
    $this->assertSame('foi_request_routed', $audit['action']);
    $this->assertSame(['reference' => $reference, 'due_date' => '2026-01-20'], json_decode($audit['context'], TRUE));
  }

  /**
   * Without an e-mail address the case worker still gets the request.
   *
   * @covers ::execute
   */
  public function testRequestWithoutEmailIsStillRouted(): void {
    $this->submit(['requester_name' => '', 'requester_email' => '', 'request_text' => 'Aktindsigt i sag 42.']);
    $this->runAction('aabenforms_foi_route', self::CONFIGURATION);

    $this->assertSame(['aktindsigt@example.dk'], array_column($this->getMails(), 'to'));
    $this->assertSame([
      'FOI routed to case worker' => 'completed',
      'FOI acknowledgement skipped' => 'skipped',
    ], $this->stepStatuses());
  }

  /**
   * The deadline counts working days only.
   *
   * @dataProvider deadlines
   * @covers ::addWorkingDays
   */
  public function testDeadlineSkipsWeekends(string $received, int $days, string $due): void {
    $this->setRequestTime($received);
    $this->submit(['requester_name' => '', 'requester_email' => '', 'request_text' => '']);
    $this->runAction('aabenforms_foi_route', ['response_working_days' => $days] + self::CONFIGURATION);
    $this->assertSame($due, json_decode($this->auditRows()[0]['context'], TRUE)['due_date']);
  }

  /**
   * Data provider for testDeadlineSkipsWeekends().
   */
  public static function deadlines(): array {
    return [
      'within one week' => ['2026-01-12 12:00', 4, '2026-01-16'],
      'Friday to Monday' => ['2026-01-09 12:00', 1, '2026-01-12'],
      'received on a Saturday' => ['2026-01-10 12:00', 1, '2026-01-12'],
      'received on a Sunday' => ['2026-01-11 12:00', 7, '2026-01-20'],
    ];
  }

  /**
   * Sets the request time in the site's time zone.
   */
  protected function setRequestTime(string $time): void {
    $this->container->get('request_stack')->getCurrentRequest()->server->set('REQUEST_TIME', strtotime($time));
  }

}
