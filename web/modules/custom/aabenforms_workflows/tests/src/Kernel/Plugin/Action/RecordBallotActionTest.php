<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Plugin\Action;

use Drupal\aabenforms_workflows\Service\ElectionService;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Serialization\Yaml;
use Drupal\eca\Entity\Eca;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;

/**
 * @coversDefaultClass \Drupal\aabenforms_workflows\Plugin\Action\RecordBallotAction
 *
 * @group aabenforms_workflows
 */
class RecordBallotActionTest extends WorkflowActionKernelTestBase {

  /**
   * The shipped flow's action settings have no config schema.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  protected const FREJA_CPR = '0101904521';
  protected const LARS_CPR = '0803755210';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('aabenforms_workflows', ['aabenforms_election', 'aabenforms_election_ballot']);
    foreach (['med2026', 'med2027'] as $id) {
      $this->createElection($id, ElectionService::STATUS_OPEN);
    }
  }

  /**
   * One person gets one vote per election, and the CPR is not stored.
   *
   * @covers ::execute
   */
  public function testOneVotePerPersonPerElection(): void {
    $this->assertSame('recorded', $this->vote('med2026', self::FREJA_CPR, '1'));
    $this->assertSame('duplicate', $this->vote('med2026', self::FREJA_CPR, '0'));
    $this->assertSame('recorded', $this->vote('med2026', self::LARS_CPR, '0'));
    $this->assertSame('recorded', $this->vote('med2027', self::FREJA_CPR, '0'));

    $ballots = $this->ballots();
    $this->assertSame(
      [['med2026', 1], ['med2026', 0], ['med2027', 0]],
      array_map(fn (array $ballot) => [$ballot['election_id'], (int) $ballot['choice_index']], $ballots),
    );
    $this->assertStringNotContainsString(self::FREJA_CPR, json_encode($ballots));
  }

  /**
   * An election that is not open takes no ballots.
   *
   * @dataProvider closedStatuses
   * @covers ::execute
   */
  public function testElectionMustBeOpen(string $status): void {
    $this->createElection('not_open', $status);
    $this->assertSame('rejected', $this->vote('not_open', self::FREJA_CPR, '1'));
    $this->assertSame([], $this->ballots());
    $this->assertSame(['Ballot rejected' => 'failed'], $this->stepStatuses());
  }

  /**
   * Data provider for testElectionMustBeOpen().
   */
  public static function closedStatuses(): array {
    return [
      [ElectionService::STATUS_PENDING],
      [ElectionService::STATUS_CLOSED],
      [ElectionService::STATUS_PUBLISHED],
    ];
  }

  /**
   * An unknown election takes no ballots.
   *
   * @covers ::execute
   */
  public function testUnknownElectionIsRejected(): void {
    $this->assertSame('rejected', $this->vote('no_such_election', self::FREJA_CPR, '1'));
    $this->assertSame([], $this->ballots());
  }

  /**
   * A ballot without a voter, election or choice is not recorded.
   *
   * @dataProvider incompleteBallots
   * @covers ::execute
   */
  public function testIncompleteBallotIsNotRecorded(string $election, string $cpr, string $choice): void {
    $this->assertSame('skipped', $this->vote($election, $cpr, $choice));
    $this->assertSame([], $this->ballots());
  }

  /**
   * Data provider for testIncompleteBallotIsNotRecorded().
   */
  public static function incompleteBallots(): array {
    return [
      'no CPR in the session' => ['med2026', '', '1'],
      'no election' => ['', self::FREJA_CPR, '1'],
      'no choice' => ['med2026', self::FREJA_CPR, ''],
    ];
  }

  /**
   * The shipped voting flow records a ballot only for a MitID session.
   *
   * @dataProvider votingSessions
   * @covers ::execute
   */
  public function testVotingFlowRequiresMitIdSession(?string $workflow_id, array $ballots, string $step): void {
    $flow = DRUPAL_ROOT . '/../config/sync/eca.eca.med_election_voting_flow.yml';
    Eca::create(Yaml::decode(file_get_contents($flow)))->save();
    Webform::create([
      'id' => 'med_election_ballot',
      'title' => 'Ballot',
      'elements' => Yaml::encode([
        'election_id' => ['#type' => 'textfield', '#title' => 'Election'],
        'choice_index' => ['#type' => 'number', '#title' => 'Choice'],
      ]),
    ])->save();
    $this->container->get('aabenforms_mitid.session_manager')->storeSession('wf_freja', ['cpr' => self::FREJA_CPR]);
    if ($workflow_id !== NULL) {
      $this->container->get('request_stack')->getCurrentRequest()->attributes->set('aabenforms_workflow_id', $workflow_id);
    }

    WebformSubmission::create([
      'webform_id' => 'med_election_ballot',
      'data' => ['election_id' => 'med2026', 'choice_index' => '1'],
    ])->save();

    $this->assertSame($ballots, array_map('intval', array_column($this->ballots(), 'choice_index')));
    $this->assertArrayHasKey($step, $this->stepStatuses());
  }

  /**
   * Data provider for testVotingFlowRequiresMitIdSession().
   */
  public static function votingSessions(): array {
    return [
      'signed in' => ['wf_freja', [1], 'Ballot recorded'],
      'unknown session' => ['wf_unknown', [], 'Identitet ikke bekræftet'],
      'no session' => [NULL, [], 'Identitet ikke bekræftet'],
    ];
  }

  /**
   * Creates an election in the given status, inside its voting window.
   */
  protected function createElection(string $id, string $status): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->container->get('aabenforms_workflows.election')
      ->create($id, $id, [['index' => 0, 'label' => 'A'], ['index' => 1, 'label' => 'B']], $now - 3600, $now + 3600);
    $this->container->get('database')->update('aabenforms_election')
      ->fields(['status' => $status])
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Casts a ballot and returns the result status.
   */
  protected function vote(string $election, string $cpr, string $choice): string {
    $tokens = $this->container->get('eca.token_services');
    $tokens->addTokenData('election', $election);
    $tokens->addTokenData('choice', $choice);
    $tokens->addTokenData('voter_session', ['cpr' => $cpr]);
    $this->runAction('aabenforms_record_ballot', [
      'election_id_token' => 'election',
      'choice_index_token' => 'choice',
      'cpr_token' => '[voter_session:cpr]',
      'result_token' => 'ballot_result',
    ]);
    return (string) $tokens->replaceClear('[ballot_result:status]');
  }

  /**
   * The stored ballots, oldest first.
   */
  protected function ballots(): array {
    return $this->container->get('database')->select('aabenforms_election_ballot', 'b')
      ->fields('b')
      ->orderBy('id')
      ->execute()
      ->fetchAll(FetchAs::Associative);
  }

}
