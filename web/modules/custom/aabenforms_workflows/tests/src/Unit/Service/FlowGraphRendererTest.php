<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Unit\Service;

use Drupal\aabenforms_workflows\Service\EcaGraphBuilder;
use Drupal\aabenforms_workflows\Service\FlowGraphRenderer;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\UnitTestCase;

/**
 * Tests that text from a flow cannot become markup in the diagram.
 *
 * @group aabenforms_workflows
 */
class FlowGraphRendererTest extends UnitTestCase {

  /**
   * Flow, step and condition names are escaped, and the SVG stays well-formed.
   */
  public function testNamesAreEscaped(): void {
    $evil = '"><script>x</script>';
    $builder = new EcaGraphBuilder($this->createMock(EntityTypeManagerInterface::class));
    $graph = $builder->fromConfig([
      'label' => $evil,
      'events' => ['start' => ['label' => $evil, 'successors' => [['id' => 'step', 'condition' => 'gate']]]],
      'conditions' => ['gate' => ['configuration' => ['right' => $evil]]],
      'actions' => ['step' => ['label' => $evil, 'plugin' => 'aabenforms_log']],
    ]);

    $svg = (new FlowGraphRenderer($builder))->render($graph);

    $this->assertStringNotContainsString('<script', $svg);
    $xml = simplexml_load_string($svg);
    $this->assertSame($evil . ' flow diagram', (string) $xml['aria-label']);
    $this->assertCount(2, $xml->g);
    $this->assertSame('= ' . $evil, (string) $xml->text);
  }

}
