<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Plugin\Action;

use Drupal\aabenforms_workflows\Service\ElectionService;

/**
 * Tests the election window actions: open, close with a tally, and publish.
 *
 * @coversDefaultClass \Drupal\aabenforms_workflows\Plugin\Action\TabulateElectionAction
 *
 * @group aabenforms_workflows
 */
class TabulateElectionActionTest extends WorkflowActionKernelTestBase {

  protected const CHOICES = [['index' => 0, 'label' => 'A'], ['index' => 1, 'label' => 'B']];

  /**
   * The election service.
   */
  protected ElectionService $election;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('aabenforms_workflows', ['aabenforms_election', 'aabenforms_election_ballot']);
    $this->election = $this->container->get('aabenforms_workflows.election');
  }

  /**
   * An election opens and closes when its window says so, and not before.
   *
   * @covers ::execute
   */
  public function testWindowsFollowTheSchedule(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->election->create('future', 'Future', self::CHOICES, $now + 60, $now + 120);
    $this->election->create('due', 'Due', self::CHOICES, $now - 60, $now + 60);
    $this->election->create('running', 'Running', self::CHOICES, $now - 120, $now + 60);
    $this->election->create('lapsed', 'Lapsed', self::CHOICES, $now - 120, $now - 60);
    $this->election->create('published', 'Published', self::CHOICES, $now - 120, $now - 60);
    $this->election->openWindow('running');
    $this->election->openWindow('lapsed');
    $this->election->publish('published');
    foreach (['v1' => 1, 'v2' => 1, 'v3' => 0, 'v4' => 1] as $voter => $choice) {
      $this->election->recordBallot('lapsed', $voter, $choice);
    }
    $this->election->recordBallot('running', 'v1', 0);

    $this->runAction('aabenforms_tabulate_election');

    $this->assertSame([
      'future' => 'pending',
      'due' => 'open',
      'running' => 'open',
      'lapsed' => 'closed',
      'published' => 'published',
    ], array_map(fn (string $id) => $this->election->load($id)['status'], [
      'future' => 'future',
      'due' => 'due',
      'running' => 'running',
      'lapsed' => 'lapsed',
      'published' => 'published',
    ]));
    $this->assertSame(['A' => 1, 'B' => 3], array_column(json_decode($this->election->load('lapsed')['results'], TRUE), 'count', 'label'));
    $this->assertSame(['Election windows transitioned' => 'completed'], $this->stepStatuses());
  }

  /**
   * Publishing changes the named election only, and nothing without a name.
   *
   * @covers \Drupal\aabenforms_workflows\Plugin\Action\PublishResultsAction::execute
   */
  public function testPublishTargetsOneElection(): void {
    foreach (['med2026', 'med2027'] as $id) {
      $this->election->create($id, $id, self::CHOICES, 0, 0);
      $this->election->closeWindow($id);
    }
    $this->runAction('aabenforms_publish_results', ['election_id_token' => '[election_id]']);
    $this->assertSame(['Publish skipped' => 'skipped'], $this->stepStatuses());
    $this->assertSame('closed', $this->election->load('med2026')['status']);

    $this->container->get('eca.token_services')->addTokenData('election_id', 'med2026');
    $this->runAction('aabenforms_publish_results', ['election_id_token' => '[election_id]']);
    $this->assertSame('published', $this->election->load('med2026')['status']);
    $this->assertSame('closed', $this->election->load('med2027')['status']);
  }

}
