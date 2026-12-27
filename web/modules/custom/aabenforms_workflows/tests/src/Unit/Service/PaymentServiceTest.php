<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Unit\Service;

use Drupal\aabenforms_workflows\Service\PaymentService;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests the result contract of the demo payment gateway.
 *
 * @coversDefaultClass \Drupal\aabenforms_workflows\Service\PaymentService
 * @group aabenforms_workflows
 */
class PaymentServiceTest extends UnitTestCase {

  /**
   * The service under test.
   */
  protected PaymentService $payment;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $this->payment = new PaymentService($logger_factory);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    mt_srand();
    parent::tearDown();
  }

  /**
   * Seeds the generator so that the gateway's next draw has a known outcome.
   */
  protected function seedGateway(bool $succeeds, int $sides): void {
    $seed = 0;
    do {
      mt_srand(++$seed);
    } while ((rand(1, $sides) < $sides) !== $succeeds);
    mt_srand($seed);
  }

  /**
   * An accepted payment returns the charged amount and a new payment id.
   *
   * @covers ::processPayment
   */
  public function testAcceptedPayment(): void {
    $this->seedGateway(TRUE, 10);
    $first = $this->payment->processPayment(['amount' => 38000, 'order_id' => 'WF-1']);
    $this->seedGateway(TRUE, 10);
    $second = $this->payment->processPayment(['amount' => 500, 'order_id' => 'WF-2', 'currency' => 'EUR']);

    $this->assertSame(['success', 38000, 'DKK'], [$first['status'], $first['amount'], $first['currency']]);
    $this->assertSame([500, 'EUR'], [$second['amount'], $second['currency']]);
    $this->assertNotSame($first['payment_id'], $second['payment_id']);
  }

  /**
   * A declined payment or refund carries an error and no receipt id.
   *
   * @covers ::processPayment
   * @covers ::refundPayment
   */
  public function testDeclined(): void {
    $this->seedGateway(FALSE, 10);
    $payment = $this->payment->processPayment(['amount' => 38000, 'order_id' => 'WF-1']);
    $this->assertSame(['failed', 'WF-1'], [$payment['status'], $payment['order_id']]);
    $this->assertNotEmpty($payment['error']);
    $this->assertArrayNotHasKey('payment_id', $payment);

    $this->seedGateway(FALSE, 20);
    $refund = $this->payment->refundPayment('PAY-1', 100);
    $this->assertSame('failed', $refund['status']);
    $this->assertArrayNotHasKey('refund_id', $refund);
  }

  /**
   * A payment without an amount or order is refused.
   *
   * @covers ::processPayment
   */
  public function testIncompletePaymentIsRefused(): void {
    foreach ([['order_id' => 'WF-1'], ['order_id' => 'WF-1', 'amount' => 0], ['amount' => 100]] as $data) {
      $this->seedGateway(TRUE, 10);
      $this->assertSame('failed', $this->payment->processPayment($data)['status']);
    }
  }

}
