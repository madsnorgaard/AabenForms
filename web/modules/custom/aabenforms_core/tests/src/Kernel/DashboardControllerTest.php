<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_core\Kernel;

use Drupal\aabenforms_core\Controller\DashboardController;
use Drupal\aabenforms_core\Controller\ReadinessController;
use Drupal\aabenforms_core\Dashboard\AabenformsDashboardSectionBase;
use Drupal\aabenforms_core\Dashboard\AabenformsDashboardSectionManager;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\KernelTests\KernelTestBase;
use Drupal\webform\Entity\Webform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the figures and the activity feed of the dashboard and readiness board.
 */
#[Group('aabenforms_core')]
class DashboardControllerTest extends KernelTestBase {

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
    'eca_content',
    'webform',
    'aabenforms_core',
    'aabenforms_case',
    'aabenforms_digital_post',
  ];

  /**
   * The current request time.
   */
  protected int $now;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installEntitySchema('aabenforms_case');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('aabenforms_core', ['aabenforms_audit_log', 'aabenforms_trace']);
    $this->installSchema('aabenforms_digital_post', ['aabenforms_digital_post_log']);
    $this->now = $this->container->get('datetime.time')->getRequestTime();
  }

  /**
   * Writes an audit row.
   */
  protected function audit(string $action, string $status, int $secondsAgo): void {
    $this->container->get('database')->insert('aabenforms_audit_log')->fields([
      'uid' => 0,
      'action' => $action,
      'identifier_hash' => 'x',
      'purpose' => 'test',
      'status' => $status,
      'timestamp' => $this->now - $secondsAgo,
    ])->execute();
  }

  /**
   * Writes a Digital Post log row.
   */
  protected function letter(string $subject, string $status, int $secondsAgo): void {
    $this->container->get('database')->insert('aabenforms_digital_post_log')->fields([
      'transaction_id' => 'tx-' . $subject,
      'mode' => 'fake_db',
      'recipient_type' => 'cpr',
      'recipient_identifier_hash' => 'x',
      'sender_cvr' => '29189846',
      'subject' => $subject,
      'status' => $status,
      'payload' => '{}',
      'created' => $this->now - $secondsAgo,
    ])->execute();
  }

  /**
   * Builds the dashboard for a ?filter= value.
   */
  protected function overview(?string $filter = NULL): array {
    $request = Request::create('/admin/aabenforms', 'GET', $filter === NULL ? [] : ['filter' => $filter]);
    return DashboardController::create($this->container)->overview($request);
  }

  /**
   * The feed merges both logs newest first, and errors means the last 24h.
   */
  #[DataProvider('filters')]
  public function testActivityFilter(?string $filter, array $expected, string $active): void {
    $this->audit('login', 'success', 10);
    $this->letter('sent', 'success', 20);
    $this->audit('lookup', 'failure', 30);
    $this->letter('bounced', 'failure', 40);
    $this->audit('old lookup', 'failure', 86401);

    $activity = $this->overview($filter)['#activity'];

    $this->assertSame($expected, array_map(strval(...), array_column($activity['#rows'], 'message')));
    $this->assertFalse($activity['#pivoted']);
    $this->assertSame([$active], array_column(array_filter($activity['#filters'], static fn (array $chip): bool => $chip['active']), 'key'));
  }

  /**
   * Filter values, the rows they give and the chip shown as active.
   */
  public static function filters(): array {
    return [
      'default' => [NULL, ['lookup', 'bounced'], 'errors'],
      'unknown' => ['nonsense', ['lookup', 'bounced'], 'errors'],
      'all' => ['all', ['login', 'sent', 'lookup', 'bounced', 'old lookup'], 'all'],
      'digital post' => ['digital_post', ['sent', 'bounced'], 'digital_post'],
      'audit' => ['audit', ['login', 'lookup', 'old lookup'], 'audit'],
    ];
  }

  /**
   * Without errors the feed widens and says so, capped at 30 rows.
   */
  public function testErrorFeedWidensWhenEmpty(): void {
    for ($i = 1; $i <= 20; $i++) {
      $this->audit("audit $i", 'success', $i * 10);
      $this->letter("letter $i", 'success', $i * 10 + 5);
    }

    $activity = $this->overview()['#activity'];

    $this->assertTrue($activity['#pivoted']);
    $this->assertCount(30, $activity['#rows']);
    $this->assertSame('audit 1', $activity['#rows'][0]['message']);
    $this->assertSame('letter 15', $activity['#rows'][29]['message']);
  }

  /**
   * The audit card counts events and failures of the last 24 hours.
   */
  public function testAuditCardCountsTheLastDay(): void {
    $this->audit('a', 'success', 10);
    $this->audit('b', 'failure', 86400);
    $this->audit('c', 'failure', 86401);

    $card = $this->overview()['#sections']['audit_log'];

    $this->assertSame(2, $card['#hero_metric']['value']);
    $this->assertSame(1, $card['#secondary_metrics'][0]['value']);
  }

  /**
   * A section that throws is marked unavailable; the page still renders.
   */
  public function testBrokenSectionDoesNotTakeDownTheDashboard(): void {
    $broken = new class([], 'broken', []) extends AabenformsDashboardSectionBase {

      /**
       * {@inheritdoc}
       */
      public function getLabel(): TranslatableMarkup {
        throw new \RuntimeException('broken');
      }

      /**
       * {@inheritdoc}
       */
      public function getHeroMetric(): ?array {
        throw new \RuntimeException('broken');
      }

      /**
       * {@inheritdoc}
       */
      public function getMainLink(): array {
        throw new \RuntimeException('broken');
      }

    };
    $manager = $this->createMock(AabenformsDashboardSectionManager::class);
    $manager->method('getApplicableSections')->willReturn(['broken' => $broken]);
    $this->container->set('plugin.manager.aabenforms_dashboard_section', $manager);
    $this->audit('lookup', 'failure', 10);

    $build = $this->overview();

    $this->assertSame('Unavailable', (string) $build['#sections']['broken']['#status_badge']['label']);
    $this->assertSame(['lookup'], array_column($build['#activity']['#rows'], 'message'));
  }

  /**
   * The readiness board shows real row counts and flags unbound flows.
   */
  public function testReadinessFiguresComeFromTheDatabase(): void {
    Webform::create(['id' => 'known', 'title' => 'Known'])->save();
    foreach (['known' => TRUE, 'gone' => FALSE] as $webformId => $enabled) {
      $this->container->get('entity_type.manager')->getStorage('eca')->create([
        'id' => $webformId . '_flow',
        'label' => 'Flow',
        'status' => $enabled,
        'events' => [
          'start' => [
            'plugin' => 'content_entity:insert',
            'label' => 'Submitted',
            'configuration' => ['type' => 'webform_submission ' . $webformId],
            'successors' => [],
          ],
        ],
        'conditions' => [],
        'gateways' => [],
        'actions' => [],
      ])->save();
    }
    $this->config('aabenforms_case.settings')
      ->set('frister', ['default' => ['unit' => 'hverdage', 'amount' => 28]])
      ->save();
    $this->container->get('entity_type.manager')->getStorage('aabenforms_case')
      ->create(['title' => 'Sag', 'case_type' => 'merudgifter'])->save();
    $this->audit('a', 'success', 10);
    $this->audit('b', 'success', 99999);
    $this->audit('c', 'success', 10);
    $this->container->get('database')->schema()->dropTable('aabenforms_trace');

    $build = ReadinessController::create($this->container)->board();

    $metrics = [];
    foreach ($build['metrics']['items'] as $item) {
      $metrics[(string) $item['label']['#value']] = $item['value']['#value'];
    }
    $this->assertSame([
      'Submissions traced' => 0,
      'Cases opened' => 1,
      'Audit events' => 3,
      'Deployed flows' => 2,
    ], $metrics);
    $this->assertStringContainsString(
      '2 flows (1 enabled), 2 webform bindings, 1 targeting missing webforms (gone)',
      $build['capabilities']['table']['#rows'][0][2],
    );
  }

}
