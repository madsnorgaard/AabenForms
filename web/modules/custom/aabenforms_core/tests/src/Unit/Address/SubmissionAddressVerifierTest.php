<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_core\Unit\Address;

use Drupal\aabenforms_core\Address\AddressRegisterInterface;
use Drupal\aabenforms_core\Address\AddressRegisterUnavailableException;
use Drupal\aabenforms_core\Address\SubmissionAddressVerifier;
use Drupal\aabenforms_core\Address\VerifiedAddress;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;

/**
 * Tests that submitted addresses are replaced by the register's values.
 *
 * @group aabenforms_core
 * @coversDefaultClass \Drupal\aabenforms_core\Address\SubmissionAddressVerifier
 */
class SubmissionAddressVerifierTest extends UnitTestCase {

  private const ID = '70865c44-d570-44e7-a6f5-6f7c90add725';

  private const ELEMENTS = [
    'name' => ['#type' => 'textfield'],
    'home' => ['#type' => 'address', '#required' => TRUE],
  ];

  /**
   * The address register.
   *
   * @var \Drupal\aabenforms_core\Address\AddressRegisterInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $register;

  /**
   * The verifier under test.
   */
  protected SubmissionAddressVerifier $verifier;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->register = $this->createMock(AddressRegisterInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $this->verifier = new SubmissionAddressVerifier($this->register, $loggerFactory);
  }

  /**
   * The address the register holds for self::ID.
   */
  protected static function registered(): VerifiedAddress {
    return new VerifiedAddress(self::ID, '0a3f507a-ec01-32b8-e044-0003ba298018', 'Rådhuspladsen 1', '1550', 'København V', '0101', 724434.93, 6175755.61);
  }

  /**
   * @covers ::verify
   */
  public function testForgedPartsAreReplacedByTheRegister(): void {
    $this->register->expects($this->once())->method('lookup')->with(self::ID)->willReturn(self::registered());

    $result = $this->verifier->verify(self::ELEMENTS, [
      'name' => 'Freja',
      'home_id' => self::ID,
      'home_street' => 'Amalienborg 1',
      'home_postal_code' => '9999',
      'home_city' => 'Andeby',
    ]);

    $this->assertTrue($result->passed());
    $this->assertSame('Freja', $result->data['name']);
    $this->assertSame('Rådhuspladsen 1', $result->data['home']['street']);
    $this->assertSame('1550', $result->data['home']['postal_code']);
    $this->assertSame('København V', $result->data['home']['city']);
    $this->assertSame(self::ID, $result->data['home']['address_id']);
    $this->assertSame('0101', $result->data['home']['kommunekode']);
    $this->assertArrayNotHasKey('home_street', $result->data);
    $this->assertArrayNotHasKey('home_id', $result->data);
  }

  /**
   * @covers ::verify
   */
  public function testCompositeShapeIsVerifiedToo(): void {
    $this->register->method('lookup')->with(self::ID)->willReturn(self::registered());

    $result = $this->verifier->verify(self::ELEMENTS, [
      'home' => ['address_id' => self::ID, 'street' => 'Amalienborg 1', 'husnummer_id' => 'forged'],
    ]);

    $this->assertTrue($result->passed());
    $this->assertSame('Rådhuspladsen 1', $result->data['home']['street']);
    $this->assertSame('0a3f507a-ec01-32b8-e044-0003ba298018', $result->data['home']['husnummer_id']);
  }

  /**
   * @covers ::verify
   */
  public function testUnknownIdIsRejectedOnTheField(): void {
    $this->register->method('lookup')->willReturn(NULL);

    $result = $this->verifier->verify(self::ELEMENTS, ['home_id' => self::ID, 'home_street' => 'Rådhuspladsen 1']);

    $this->assertFalse($result->passed());
    $this->assertSame(['home' => SubmissionAddressVerifier::MESSAGE_UNKNOWN], $result->errors);
  }

  /**
   * @covers ::verify
   */
  public function testFreeTextWithoutAnIdIsRejected(): void {
    $this->register->expects($this->never())->method('lookup');
    $elements = ['home' => ['#type' => 'address']];

    $result = $this->verifier->verify($elements, ['home_street' => 'Rådhuspladsen 1', 'home_postal_code' => '1550']);

    $this->assertSame(['home' => SubmissionAddressVerifier::MESSAGE_SELECT], $result->errors);
  }

  /**
   * @covers ::verify
   */
  public function testRequiredAddressMustBePresent(): void {
    $result = $this->verifier->verify(self::ELEMENTS, ['name' => 'Freja']);

    $this->assertSame(['home' => SubmissionAddressVerifier::MESSAGE_SELECT], $result->errors);
  }

  /**
   * @covers ::verify
   */
  public function testOptionalEmptyAddressPasses(): void {
    $this->register->expects($this->never())->method('lookup');

    $result = $this->verifier->verify(['home' => ['#type' => 'address']], ['name' => 'Freja', 'home_street' => '']);

    $this->assertTrue($result->passed());
    $this->assertSame(['name' => 'Freja'], $result->data);
  }

  /**
   * An outage must not turn an unverified address into an accepted one.
   *
   * @covers ::verify
   */
  public function testOutageBlocksStrictAddress(): void {
    $this->register->method('lookup')->willThrowException(new AddressRegisterUnavailableException('down'));

    $result = $this->verifier->verify(self::ELEMENTS, ['home_id' => self::ID, 'home_street' => 'Rådhuspladsen 1']);

    $this->assertFalse($result->passed());
    $this->assertTrue($result->unavailable);
    $this->assertSame([], $result->errors);
  }

  /**
   * @covers ::verify
   */
  public function testOutageKeepsLenientAddressButDropsTheUnverifiedId(): void {
    $this->register->method('lookup')->willThrowException(new AddressRegisterUnavailableException('down'));
    $elements = ['home' => ['#type' => 'address', '#require_valid_address' => FALSE]];

    $result = $this->verifier->verify($elements, [
      'home_id' => self::ID,
      'home_street' => 'Rådhuspladsen 1',
      'home_postal_code' => '1550',
      'home_city' => 'København V',
    ]);

    $this->assertTrue($result->passed());
    $this->assertSame('Rådhuspladsen 1', $result->data['home']['street']);
    $this->assertSame('', $result->data['home']['address_id']);
  }

  /**
   * @covers ::verify
   */
  public function testFormsWithoutAddressElementsAreUntouched(): void {
    $this->register->expects($this->never())->method('lookup');
    $data = ['property_address' => 'Vestergade 5, 8000 Aarhus C', 'x_id' => '1'];

    $result = $this->verifier->verify(['property_address' => ['#type' => 'textfield']], $data);

    $this->assertTrue($result->passed());
    $this->assertSame($data, $result->data);
  }

}
