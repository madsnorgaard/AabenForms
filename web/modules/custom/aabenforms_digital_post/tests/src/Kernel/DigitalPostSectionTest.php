<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_digital_post\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the dashboard card shows whether letters are really sent.
 */
#[Group('aabenforms_digital_post')]
class DigitalPostSectionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'key',
    'encrypt',
    'real_aes',
    'domain',
    'aabenforms_core',
    'aabenforms_digital_post',
  ];

  /**
   * Live is green only with a sender; test modes never look live.
   */
  #[DataProvider('provideModes')]
  public function testBadgeReflectsMode(string $mode, string $cvr, string $label, string $tone): void {
    $this->config('aabenforms_digital_post.settings')
      ->set('test_mode', $mode)
      ->set('sender_cvr', $cvr)
      ->save();

    $badge = $this->container->get('plugin.manager.aabenforms_dashboard_section')
      ->createInstance('digital_post')->getStatusBadge();

    $this->assertSame([$label, $tone], [(string) $badge['label'], $badge['tone']]);
  }

  /**
   * Data provider for testBadgeReflectsMode().
   */
  public static function provideModes(): array {
    return [
      'live' => ['live', '12345678', 'Live', 'success'],
      'live without a sender' => ['live', '', 'Live · CVR missing', 'danger'],
      'live test' => ['live_test', '12345678', 'Live test', 'brand'],
      'fake' => ['fake_db', '12345678', 'Fake DB', 'neutral'],
    ];
  }

}
