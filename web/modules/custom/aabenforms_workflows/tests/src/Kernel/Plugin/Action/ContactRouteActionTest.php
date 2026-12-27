<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Plugin\Action;

/**
 * @coversDefaultClass \Drupal\aabenforms_workflows\Plugin\Action\ContactRouteAction
 *
 * @group aabenforms_workflows
 */
class ContactRouteActionTest extends WorkflowActionKernelTestBase {

  protected const CONFIGURATION = [
    'inbox_email' => 'kontakt@example.dk',
    'name_token' => '[webform_submission:values:name:raw]',
    'email_token' => '[webform_submission:values:email:raw]',
    'message_token' => '[webform_submission:values:message:raw]',
  ];

  /**
   * The inbox gets the message and the sender a receipt without it.
   *
   * @covers ::execute
   */
  public function testMessageIsRoutedAndAcknowledged(): void {
    $this->submit([
      'name' => 'Test Borger',
      'email' => 'borger@example.dk',
      'message' => 'Gadelampen ved nr. 12 er slukket.',
    ]);
    $this->runAction('aabenforms_contact_route', self::CONFIGURATION);

    [$inbox, $receipt] = $this->getMails();
    $this->assertSame('kontakt@example.dk', $inbox['to']);
    foreach (['Test Borger', 'borger@example.dk', 'Gadelampen ved nr. 12 er slukket.'] as $expected) {
      $this->assertStringContainsString($expected, $inbox['body']);
    }
    $this->assertSame('borger@example.dk', $receipt['to']);
    $this->assertStringContainsString('Test Borger', $receipt['body']);
    $this->assertStringNotContainsString('Gadelampen', $receipt['body']);
    $this->assertSame(['contact_submitted'], array_column($this->auditRows(), 'action'));
  }

  /**
   * A message without a sender address still reaches the inbox.
   *
   * @covers ::execute
   */
  public function testMessageWithoutEmailStillReachesTheInbox(): void {
    $this->submit(['name' => '', 'email' => '', 'message' => 'Anonym besked.']);
    $this->runAction('aabenforms_contact_route', self::CONFIGURATION);

    $this->assertSame(['kontakt@example.dk'], array_column($this->getMails(), 'to'));
    $this->assertSame(['Contact routed' => 'completed', 'Acknowledgement skipped' => 'skipped'], $this->stepStatuses());
  }

}
