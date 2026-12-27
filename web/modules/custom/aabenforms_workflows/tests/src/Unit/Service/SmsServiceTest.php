<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Unit\Service;

use Drupal\aabenforms_workflows\Service\SmsService;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * Tests input checks and results of the demo SMS gateway.
 *
 * @group aabenforms_workflows
 */
class SmsServiceTest extends UnitTestCase {

  /**
   * The service under test.
   */
  protected SmsService $sms;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $this->sms = new SmsService($logger_factory);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    mt_srand();
    parent::tearDown();
  }

  /**
   * Seeds the generator so that the next message is delivered or not.
   */
  protected function seedGateway(bool $delivers): void {
    $seed = 0;
    do {
      mt_srand(++$seed);
    } while ((rand(1, 20) < 20) !== $delivers);
    mt_srand($seed);
  }

  /**
   * Messages that must never reach the gateway.
   */
  public static function refusedMessages(): array {
    return [
      'no country code' => ['12345678', 'Hej'],
      'foreign number' => ['+4612345678', 'Hej'],
      'too short' => ['+451234567', 'Hej'],
      'too long number' => ['+45123456789', 'Hej'],
      'empty message' => ['+4512345678', ''],
      'message over the limit' => ['+4512345678', str_repeat('æ', 1601)],
    ];
  }

  /**
   * An unusable number or message is refused without a message id.
   */
  #[DataProvider('refusedMessages')]
  public function testRefusedMessage(string $phone, string $message): void {
    // Were the check gone, the gateway would accept the message.
    $this->seedGateway(TRUE);
    $result = $this->sms->sendSms($phone, $message);
    $this->assertSame('failed', $result['status']);
    $this->assertArrayNotHasKey('message_id', $result);
  }

  /**
   * Segments are counted in characters, up to and including the limit.
   */
  public function testSegments(): void {
    foreach ([160 => 1, 161 => 2, 1600 => 10] as $length => $segments) {
      $this->seedGateway(TRUE);
      $result = $this->sms->sendSms('+4512345678', str_repeat('æ', $length));
      $this->assertSame(['sent', $segments], [$result['status'], $result['segments']]);
    }
  }

  /**
   * One bad recipient does not stop a bulk send, and is counted as failed.
   */
  public function testBulkCountsFailures(): void {
    $this->seedGateway(TRUE);
    $result = $this->sms->sendBulkSms(['invalid', '+4512345678'], 'Hej');
    $this->assertSame([2, 1, 1], [$result['total'], $result['sent'], $result['failed']]);
    $this->assertSame(['failed', 'sent'], array_column($result['messages'], 'status'));
  }

  /**
   * A gateway failure is reported as failed, not sent.
   */
  public function testGatewayFailure(): void {
    $this->seedGateway(FALSE);
    $result = $this->sms->sendSms('+4512345678', 'Hej');
    $this->assertSame('failed', $result['status']);
    $this->assertNotEmpty($result['error']);
    $this->assertArrayNotHasKey('message_id', $result);
  }

}
