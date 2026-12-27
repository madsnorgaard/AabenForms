<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Plugin\AabenformsDashboard;

use Drupal\aabenforms_workflows\Plugin\AabenformsDashboard\ElectionsSection;
use Drupal\KernelTests\KernelTestBase;

/**
 * @coversDefaultClass \Drupal\aabenforms_workflows\Plugin\AabenformsDashboard\ElectionsSection
 *
 * @group aabenforms_workflows
 */
class ElectionsSectionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'key',
    'encrypt',
    'domain',
    'webform',
    'modeler_api',
    'eca',
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_workflows',
  ];

  /**
   * The card appears with the first election and follows the newest one.
   *
   * @covers ::isApplicable
   * @covers ::getStatusBadge
   * @covers ::getSecondaryMetrics
   */
  public function testCardFollowsTheNewestElection(): void {
    $this->installSchema('aabenforms_workflows', ['aabenforms_election', 'aabenforms_election_ballot']);
    $elections = $this->container->get('aabenforms_workflows.election');
    $section = ElectionsSection::create($this->container, [], 'elections', []);
    $this->assertFalse($section->isApplicable());

    $elections->create('old', 'MED 2025', [], 0, 0);
    $this->container->get('database')->update('aabenforms_election')->fields(['created' => 1])->execute();
    $elections->publish('old');
    $elections->create('new', 'MED 2026', [], 0, 0);

    $this->assertTrue($section->isApplicable());
    $this->assertSame(['MED 2026', 2], array_column($section->getSecondaryMetrics(), 'value'));
    $badge = fn (): string => (string) $section->getStatusBadge()['label'];
    $this->assertSame('Pending', $badge());
    $elections->openWindow('new');
    $this->assertSame('Voting open', $badge());
    $elections->closeWindow('new');
    $this->assertSame('Awaiting publish', $badge());
    $elections->publish('new');
    $this->assertSame('Published', $badge());
  }

}
