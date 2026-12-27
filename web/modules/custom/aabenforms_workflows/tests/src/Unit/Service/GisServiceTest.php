<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Unit\Service;

use Drupal\aabenforms_workflows\Service\GisService;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * Tests the zoning decision of the demo GIS service.
 *
 * @group aabenforms_workflows
 */
class GisServiceTest extends UnitTestCase {

  /**
   * Address, construction type, expected zone and decision.
   */
  public static function constructions(): array {
    return [
      'garage at home' => ['Byggegade 10, 8000 Aarhus C', 'Garage', 'residential', TRUE],
      'factory at home' => ['Byggegade 10, 8000 Aarhus C', 'industrial', 'residential', FALSE],
      'shop in business area' => ['Erhvervsvej 1, 8000 Aarhus C', 'commercial', 'commercial', TRUE],
      'garage in business area' => ['Erhvervsvej 1, 8000 Aarhus C', 'garage', 'commercial', FALSE],
      'unknown type' => ['Byggegade 10, 8000 Aarhus C', 'rumhavn', 'residential', FALSE],
    ];
  }

  /**
   * Only construction types listed for the zone are allowed.
   */
  #[DataProvider('constructions')]
  public function testZoningDecision(string $address, string $type, string $zone, bool $allowed): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $result = (new GisService($logger_factory))->validateConstructionType($address, $type);
    $this->assertSame([$zone, $allowed], [$result['zone_type'], $result['allowed']]);
  }

}
