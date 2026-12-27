<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Service;

use Drupal\aabenforms_workflows\Service\ElectionService;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests ballots, tallies and voting windows against the real tables.
 *
 * @group aabenforms_workflows
 */
class ElectionServiceTest extends KernelTestBase {

  protected const FREJA_CPR = '0101904521';
  protected const LARS_CPR = '0803755210';
  protected const SOFIE_CPR = '2506924015';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'key',
    'encrypt',
    'real_aes',
    'domain',
    'modeler_api',
    'eca',
    'webform',
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_workflows',
  ];

  /**
   * The service under test.
   */
  protected ElectionService $election;

  /**
   * The request time the service sees.
   */
  protected int $now;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('aabenforms_workflows', ['aabenforms_election', 'aabenforms_election_ballot']);
    $this->election = $this->container->get('aabenforms_workflows.election');
    $this->now = $this->container->get('datetime.time')->getRequestTime();
    $this->createElection('med', -10, 1000);
  }

  /**
   * A second ballot is refused and does not change the first.
   */
  public function testVoterGetsOneBallotPerElection(): void {
    $this->createElection('other', -10, 1000);

    $this->assertFalse($this->hasCast('med', self::FREJA_CPR));
    $this->assertTrue($this->vote('med', self::FREJA_CPR, 1));
    $this->assertTrue($this->hasCast('med', self::FREJA_CPR));
    $this->assertFalse($this->hasCast('med', self::LARS_CPR));

    $this->assertFalse($this->vote('med', self::FREJA_CPR, 2));
    $this->assertSame([1, 0], array_column($this->election->tabulate('med'), 'count'));

    $this->assertFalse($this->hasCast('other', self::FREJA_CPR));
    $this->assertTrue($this->vote('other', self::FREJA_CPR, 2));
    $this->assertSame([1, 0], array_column($this->election->tabulate('med'), 'count'));
  }

  /**
   * The ballot table holds no CPR, and no key shared between elections.
   */
  public function testBallotRowHoldsNoCpr(): void {
    $this->createElection('other', -10, 1000);
    $this->vote('med', self::FREJA_CPR, 1);
    $this->vote('other', self::FREJA_CPR, 1);

    $rows = $this->container->get('database')->select('aabenforms_election_ballot', 'b')->fields('b')->execute()->fetchAll();
    $this->assertCount(2, $rows);
    $this->assertStringNotContainsString(self::FREJA_CPR, json_encode($rows));
    $this->assertNotContains(hash('sha256', self::FREJA_CPR), array_column($rows, 'voter_hash'));
    $this->assertNotSame($rows[0]->voter_hash, $rows[1]->voter_hash);
  }

  /**
   * Closing stores the tally with labels, counts and percentages.
   */
  public function testClosingStoresTheTally(): void {
    $this->election->openWindow('med');
    $this->vote('med', self::FREJA_CPR, 2);
    $this->vote('med', self::LARS_CPR, 2);
    $this->vote('med', self::SOFIE_CPR, 1);

    $tally = $this->election->closeWindow('med');

    $this->assertEquals([
      ['index' => 1, 'label' => 'Anna Ærø', 'count' => 1, 'percent' => 33.3],
      ['index' => 2, 'label' => 'Bo', 'count' => 2, 'percent' => 66.7],
    ], $tally);
    $row = $this->election->load('med');
    $this->assertSame(ElectionService::STATUS_CLOSED, $row['status']);
    $this->assertEquals($tally, json_decode($row['results'], TRUE));
  }

  /**
   * An election without ballots tallies to zero for every choice.
   */
  public function testTallyWithoutBallots(): void {
    $this->assertEquals([0, 0], array_column($this->election->tabulate('med'), 'percent'));
    $this->assertSame([], $this->election->tabulate('unknown'));
    $this->assertSame([], $this->election->closeWindow('unknown'));
  }

  /**
   * Cron finds only pending elections that are due and open ones that ended.
   */
  public function testStaleWindows(): void {
    $this->createElection('future', 1000, 2000);
    $this->createElection('ending', -1000, 0);
    $this->createElection('running', -1000, 1000);
    $this->election->openWindow('ending');
    $this->election->openWindow('running');

    $this->assertSame(['to_open' => ['med'], 'to_close' => ['ending']], $this->election->findStaleWindows());

    $this->assertTrue($this->election->openWindow('med'));
    $this->assertFalse($this->election->openWindow('med'), 'Already open');
    $this->assertFalse($this->election->openWindow('unknown'));
    $this->election->closeWindow('ending');
    $this->assertSame(['to_open' => [], 'to_close' => []], $this->election->findStaleWindows());
  }

  /**
   * Creates a pending election with choices 1 and 2.
   */
  protected function createElection(string $id, int $opens_in, int $closes_in): void {
    $choices = [['index' => 1, 'label' => 'Anna Ærø'], ['index' => 2, 'label' => 'Bo']];
    $this->election->create($id, $id, $choices, $this->now + $opens_in, $this->now + $closes_in);
  }

  /**
   * Casts a ballot the way the ECA action does.
   */
  protected function vote(string $election, string $cpr, int $choice): bool {
    return $this->election->recordBallot($election, $this->election->voterHashFor($election, $cpr), $choice);
  }

  /**
   * Whether the voter has a ballot in the election.
   */
  protected function hasCast(string $election, string $cpr): bool {
    return $this->election->voterHasCast($election, $this->election->voterHashFor($election, $cpr));
  }

}
