<?php

namespace Drupal\Tests\aabenforms_workflows\Unit\Plugin\Action;

use Drupal\aabenforms_core\Address\AddressRegisterInterface;
use Drupal\aabenforms_core\Address\AddressRegisterUnavailableException;
use Drupal\aabenforms_core\Address\VerifiedAddress;
use Drupal\aabenforms_core\Property\PropertyLookupInterface;
use Drupal\aabenforms_core\Property\PropertyLookupUnavailableException;
use Drupal\aabenforms_core\Property\PropertyRecord;
use Drupal\aabenforms_core\Service\WorkflowExecutionCollector;
use Drupal\aabenforms_workflows\Plugin\Action\PropertyLookupAction;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\eca\EcaState;
use Drupal\eca\Token\TokenInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\webform\WebformSubmissionInterface;

/**
 * Tests the property lookup flow action.
 *
 * @group aabenforms_workflows
 * @coversDefaultClass \Drupal\aabenforms_workflows\Plugin\Action\PropertyLookupAction
 */
class PropertyLookupActionTest extends UnitTestCase {

  private const ADRESSE_ID = '70865c44-d570-44e7-a6f5-6f7c90add725';

  private const HUSNUMMER_ID = '0a3f507a-ec01-32b8-e044-0003ba298018';

  /**
   * The address register.
   *
   * @var \Drupal\aabenforms_core\Address\AddressRegisterInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $addressRegister;

  /**
   * The property lookup.
   *
   * @var \Drupal\aabenforms_core\Property\PropertyLookupInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $propertyLookup;

  /**
   * Tokens the action wrote.
   *
   * @var array<string, mixed>
   */
  protected array $tokens = [];

  /**
   * Steps the action recorded as [description, status].
   *
   * @var array<int, string[]>
   */
  protected array $steps = [];

  /**
   * Builds the action for a submission holding the given address value.
   */
  protected function action(mixed $addressValue): PropertyLookupAction {
    $this->tokens = [];
    $this->steps = [];
    $this->addressRegister = $this->createMock(AddressRegisterInterface::class);
    $this->propertyLookup = $this->createMock(PropertyLookupInterface::class);

    $submission = $this->createMock(WebformSubmissionInterface::class);
    $submission->method('getElementData')->with('property_address')->willReturn($addressValue);

    $tokenService = $this->createMock(TokenInterface::class);
    $tokenService->method('getTokenData')->with('webform_submission')->willReturn($submission);
    $tokenService->method('addTokenData')->willReturnCallback(function (string $name, mixed $value) use ($tokenService) {
      $this->tokens[$name] = $value;
      return $tokenService;
    });

    $collector = $this->createMock(WorkflowExecutionCollector::class);
    $collector->method('addStep')->willReturnCallback(function (string $id, string $label, string $description, string $status): void {
      $this->steps[] = [$description, $status];
    });

    $action = new PropertyLookupAction(
      ['address_field' => 'property_address', 'result_token' => 'property_data'],
      'aabenforms_property_lookup',
      ['provider' => 'aabenforms_workflows'],
      $this->createMock(EntityTypeManagerInterface::class),
      $tokenService,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(TimeInterface::class),
      $this->createMock(EcaState::class),
      $this->createMock(LoggerChannelInterface::class),
    );
    $action->setExecutionCollector($collector);
    $action->setRegisters($this->addressRegister, $this->propertyLookup);
    return $action;
  }

  /**
   * The address the register holds.
   */
  protected static function address(): VerifiedAddress {
    return new VerifiedAddress(self::ADRESSE_ID, self::HUSNUMMER_ID, 'Rådhuspladsen 1', '1550', 'København V', '0101', 724434.93, 6175755.61);
  }

  /**
   * @covers ::execute
   */
  public function testFreeTextIsResolvedAndPropertyFetched(): void {
    $action = $this->action('Rådhuspladsen 1, 1550 København V');
    $this->addressRegister->expects($this->once())->method('resolve')->with('Rådhuspladsen 1, 1550 København V')->willReturn(self::address());
    $this->addressRegister->expects($this->never())->method('lookup');
    $this->propertyLookup->expects($this->once())->method('forHusnummer')->with(self::HUSNUMMER_ID)
      ->willReturn(new PropertyRecord(
        self::HUSNUMMER_ID,
        '2534589',
        '53',
        '2000174',
        'Udenbys Vester Kvarter, København',
        100063828,
        614,
        [['id_lokalId' => 'b1']],
      ));

    $action->execute();

    $this->assertSame('found', $this->tokens['property_data_status']);
    $this->assertSame('53', $this->tokens['property_data']['matrikelnummer']);
    $this->assertSame(100063828, $this->tokens['property_data']['bfe_nummer']);
    $this->assertSame('Rådhuspladsen 1, 1550 København V', $this->tokens['property_data']['address']['label']);
    $this->assertSame(
      'Address confirmed in DAR: Rådhuspladsen 1, 1550 København V. '
      . 'Matr.nr. 53, Udenbys Vester Kvarter, København, 1 building(s) in BBR.',
      $this->steps[0][0],
    );
    $this->assertSame('completed', $this->steps[0][1]);
  }

  /**
   * A stored husnummer_id is not trusted: the address id is looked up again.
   *
   * @covers ::execute
   */
  public function testCompositeIsLookedUpByItsAddressId(): void {
    $action = $this->action(['address_id' => self::ADRESSE_ID, 'husnummer_id' => 'forged', 'street' => 'Amalienborg 1']);
    $this->addressRegister->expects($this->once())->method('lookup')->with(self::ADRESSE_ID)->willReturn(self::address());
    $this->addressRegister->expects($this->never())->method('resolve');
    $this->propertyLookup->expects($this->once())->method('forHusnummer')->with(self::HUSNUMMER_ID)
      ->willReturn(new PropertyRecord(self::HUSNUMMER_ID, '2534589', '53'));

    $action->execute();

    $this->assertSame('found', $this->tokens['property_data_status']);
    $this->assertStringContainsString('BBR not available', $this->steps[0][0]);
  }

  /**
   * @covers ::execute
   */
  public function testDemoDataIsLabelledInTheStep(): void {
    $action = $this->action('Rådhuspladsen 1, 1550 København V');
    $this->addressRegister->method('resolve')->willReturn(self::address());
    $this->propertyLookup->method('forHusnummer')
      ->willReturn(new PropertyRecord(self::HUSNUMMER_ID, 'demo-1', '7a', demo: TRUE));

    $action->execute();

    $this->assertSame('found', $this->tokens['property_data_status']);
    $this->assertTrue($this->tokens['property_data']['demo']);
    $this->assertStringContainsString('Demo:', $this->steps[0][0]);
    $this->assertStringNotContainsString('Matr.nr.', $this->steps[0][0]);
  }

  /**
   * @covers ::execute
   */
  public function testUnresolvableTextDoesNotFailTheFlow(): void {
    $action = $this->action('Et sted i Aarhus');
    $this->addressRegister->method('resolve')->willReturn(NULL);
    $this->propertyLookup->expects($this->never())->method('forHusnummer');

    $action->execute();

    $this->assertSame('not_found', $this->tokens['property_data_status']);
    $this->assertNull($this->tokens['property_data']);
    $this->assertSame('skipped', $this->steps[0][1]);
  }

  /**
   * @covers ::execute
   */
  public function testAddressIsKeptWhenDatafordelerIsUnavailable(): void {
    $action = $this->action('Rådhuspladsen 1, 1550 København V');
    $this->addressRegister->method('resolve')->willReturn(self::address());
    $this->propertyLookup->method('forHusnummer')->willThrowException(new PropertyLookupUnavailableException('No Datafordeler API key configured.'));

    $action->execute();

    $this->assertSame('address_only', $this->tokens['property_data_status']);
    $this->assertSame(self::HUSNUMMER_ID, $this->tokens['property_data']['address']['husnummer_id']);
    $this->assertArrayNotHasKey('matrikelnummer', $this->tokens['property_data']);
    $this->assertSame('completed', $this->steps[0][1]);
  }

  /**
   * @covers ::execute
   */
  public function testAddressRegisterOutageIsAnError(): void {
    $action = $this->action('Rådhuspladsen 1, 1550 København V');
    $this->addressRegister->method('resolve')->willThrowException(new AddressRegisterUnavailableException('down'));

    $action->execute();

    $this->assertSame('error', $this->tokens['property_data_status']);
    $this->assertSame('failed', $this->steps[0][1]);
  }

  /**
   * @covers ::execute
   * @dataProvider emptyAddresses
   */
  public function testEmptyAddressIsSkipped(mixed $value): void {
    $action = $this->action($value);
    $this->addressRegister->expects($this->never())->method('resolve');
    $this->addressRegister->expects($this->never())->method('lookup');

    $action->execute();

    $this->assertSame('skipped', $this->tokens['property_data_status']);
  }

  /**
   * Values that hold no address.
   */
  public static function emptyAddresses(): array {
    return [
      'missing' => [NULL],
      'blank text' => ['  '],
      'composite without id' => [['street' => 'Rådhuspladsen 1', 'address_id' => '']],
    ];
  }

}
