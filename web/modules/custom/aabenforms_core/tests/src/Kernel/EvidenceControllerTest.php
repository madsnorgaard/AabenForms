<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_core\Kernel;

use Drupal\aabenforms_core\Controller\EvidenceController;
use Drupal\Core\Render\Element;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what the evidence trace shows staff about a submission.
 */
#[Group('aabenforms_core')]
class EvidenceControllerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'options',
    'key',
    'encrypt',
    'domain',
    'modeler_api',
    'eca',
    'webform',
    'aabenforms_core',
    'aabenforms_case',
    'aabenforms_digital_post',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installEntitySchema('aabenforms_case');
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log', 'aabenforms_trace']);
    $this->installSchema('aabenforms_digital_post', ['aabenforms_digital_post_log']);
    $this->installConfig(['system']);
    $this->config('aabenforms_case.settings')
      ->set('frister', ['default' => ['unit' => 'hverdage', 'amount' => 28]])
      ->save();
  }

  /**
   * Builds the trace page; not rendered, as Xdebug coverage crashes on that.
   */
  protected function page(int $sid): array {
    return EvidenceController::create($this->container)->trace($sid);
  }

  /**
   * The text of every element with a class, in document order.
   */
  protected function texts(array $build, string $class): array {
    $texts = [];
    if (in_array($class, $build['#attributes']['class'] ?? [], TRUE)) {
      $texts[] = (string) ($build['#value'] ?? '');
    }
    foreach (Element::children($build) as $key) {
      $texts = array_merge($texts, $this->texts($build[$key], $class));
    }
    return $texts;
  }

  /**
   * Stores a trace.
   */
  protected function trace(int $sid, ?int $caseId, array $steps, string $status = 'completed'): void {
    $this->container->get('aabenforms_core.trace_store')
      ->save($sid, 'merudgifter', $caseId, ['status' => $status, 'steps' => $steps, 'step_count' => count($steps)]);
  }

  /**
   * One step as the execution collector stores it.
   */
  protected static function step(string $id, string $description, string $status = 'completed'): array {
    return ['id' => $id, 'name' => 'Trin ' . $id, 'description' => $description, 'status' => $status];
  }

  /**
   * The list tells a verified identity from a demo one and shows failures.
   */
  public function testListShowsResultAndIdentity(): void {
    $this->trace(1, NULL, [self::step('aabenforms_mitid_validate', 'Identity verified')]);
    $this->trace(2, 77, [self::step('aabenforms_mitid_validate', 'Demo mode: identity was NOT verified')], 'failed');

    $rows = [];
    foreach (EvidenceController::create($this->container)->list()['table']['#rows'] as ['data' => $cells]) {
      $rows[$cells[0]['data']['#title']] = [
        $cells[1],
        $cells[2],
        $cells[3]['data']['#value'],
        $cells[4]['data']['#value'],
      ];
    }
    ksort($rows);

    $this->assertSame([
      '#1' => ['merudgifter', '-', 'completed', 'Verificeret'],
      '#2' => ['merudgifter', 'Sag #77', 'failed', 'Demo / ingen'],
    ], $rows);
  }

  /**
   * An unknown submission says so instead of showing an empty success.
   */
  public function testUnknownSubmission(): void {
    $build = $this->page(404);

    $this->assertSame('No trace found for submission #404.', (string) $build['empty']['#value']);
    $this->assertSame([], $this->texts($build, 'af-trace-badge'));
  }

  /**
   * Demo and failed calls are never labelled as live government calls.
   */
  public function testTimelineLabelsDemoAndFailure(): void {
    $this->trace(1, NULL, [
      self::step('aabenforms_mitid_validate', 'Identity was NOT verified'),
      self::step('aabenforms_cpr_lookup', 'Demo data'),
      self::step('aabenforms_case_income_lookup', 'Simuleret svar'),
      self::step('aabenforms_cvr_lookup', 'Demo: timeout', 'failed'),
      self::step('aabenforms_case_open', 'Sag oprettet'),
    ], 'failed');

    $build = $this->page(1);

    $this->assertSame(['DEMO', 'DEMO', 'DEMO', 'FEJL', 'LIVE'], $this->texts($build['timeline'], 'af-trace-pill'));
    $this->assertSame(['OIDC', 'SF1520', 'eIndkomst', 'SF1530', 'Intern'], $this->texts($build['timeline'], 'af-trace-node__contract'));
    $badges = $this->texts($build, 'af-trace-badge');
    $this->assertContains('Flow failed', $badges);
    $this->assertContains('MitID demo / not verified', $badges);
    $this->assertStringContainsString('did not open a case', (string) $build['summary']['note']['#value']);
  }

  /**
   * The case panel and audit trail belong to the traced case only.
   */
  public function testCaseAndAuditTrail(): void {
    $case = $this->container->get('entity_type.manager')->getStorage('aabenforms_case')
      ->create(['title' => 'Sag', 'case_type' => 'merudgifter', 'submission_ref' => 1, 'journal_ref' => 'SF1470-42']);
    $case->save();
    $caseId = (int) $case->id();
    $this->trace(1, $caseId, [self::step('aabenforms_case_sf2900_distribute', 'Fordelt')]);
    $audit = $this->container->get('aabenforms_core.audit_logger');
    $audit->log('case_open', 'merudgifter', 'opened_from_submission', 'success', ['submission_id' => 1]);
    $audit->log('case_sf2900_distribute', (string) $caseId, 'own_distribution', 'success', ['transaction_id' => 'TX-OWN']);
    $audit->log('case_sf2900_distribute', (string) ($caseId + 1), 'foreign_distribution', 'success', ['transaction_id' => 'TX-FOREIGN']);

    $build = $this->page(1);

    $this->assertContains('SF1470-42', array_column($build['summary']['table']['#rows'], 1));
    $purposes = array_column($build['audit']['table']['#rows'], 2);
    sort($purposes);
    $this->assertSame(['opened_from_submission', 'own_distribution'], $purposes);
    $this->assertContains('SF2900: TX-OWN', $this->texts($build, 'af-trace-badge'));
    $this->assertSame(['Fordelt · Transaktion: TX-OWN'], $this->texts($build, 'af-trace-node__desc'));
  }

  /**
   * A letter's subject and XML are shown as text, never run as markup.
   */
  public function testLetterMarkupIsEscaped(): void {
    $payload = '<script>alert(1)</script>';
    $this->trace(1, NULL, []);
    $this->container->get('database')->insert('aabenforms_digital_post_log')->fields([
      'transaction_id' => 'tx-1',
      'mode' => 'fake_db',
      'recipient_type' => 'cpr',
      'recipient_identifier_hash' => 'x',
      'sender_cvr' => '29189846',
      'subject' => $payload,
      'status' => 'success',
      'payload' => json_encode(['memo_xml' => '<Message><script>alert(2)</script></Message>']),
      'created' => $this->container->get('datetime.time')->getRequestTime(),
    ])->execute();

    $item = $this->page(1)['digitalpost']['items'][0];
    $xml = $this->container->get('twig')->renderInline($item['xml']['#template'], $item['xml']['#context']);

    foreach ([(string) $item['meta']['#value'], (string) $xml] as $markup) {
      $this->assertStringNotContainsString('<script>', $markup);
      $this->assertStringContainsString('&lt;script&gt;', $markup);
    }
  }

}
