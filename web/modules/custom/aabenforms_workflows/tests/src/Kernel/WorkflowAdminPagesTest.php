<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel;

use Drupal\Core\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\HttpKernelUiHelperTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\webform\Entity\Webform;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests access to the workflow admin pages and what they show and delete.
 */
#[Group('aabenforms_workflows')]
#[RunTestsInSeparateProcesses]
class WorkflowAdminPagesTest extends KernelTestBase {

  use HttpKernelUiHelperTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'file',
    'key',
    'encrypt',
    'real_aes',
    'domain',
    'webform',
    'modeler_api',
    'bpmn_io',
    'eca',
    'eca_base',
    'eca_content',
    'eca_user',
    'eca_ui',
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_workflows',
  ];

  /**
   * {@inheritdoc}
   *
   * The custom ECA actions ship no config schema (#186).
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('aabenforms_workflows', ['aabenforms_election', 'aabenforms_election_ballot']);
    $this->installConfig(['system', 'user', 'webform']);
    Webform::create([
      'id' => 'borgerhenvendelse',
      'title' => 'Borgerhenvendelse',
      'elements' => Yaml::encode(['email' => ['#type' => 'email', '#title' => 'E-mail']]),
    ])->save();
    // Uid 1 would pass every permission check.
    $this->createUser();
    $this->container->get('aabenforms_workflows.election')->create('med_2026', 'MED-valg <2026>', [
      ['index' => 0, 'label' => 'Freja'],
      ['index' => 1, 'label' => 'Lars'],
    ], 1000, 2000);
  }

  /**
   * Builds a flow from the contact form template.
   */
  protected function createWorkflow(string $label, bool $status = TRUE): string {
    $result = $this->container->get('aabenforms_workflows.template_instantiator')->instantiate('contact_form', [
      'label' => $label,
      'webform_id' => 'borgerhenvendelse',
      'status' => $status,
      'parameters' => [
        'workflow_label' => $label,
        'submitter_email_field' => 'email',
        'recipient_email' => 'kontakt@example.dk',
      ],
    ]);
    $this->assertTrue($result['success'], implode(' ', $result['errors']));
    return $result['workflow_id'];
  }

  /**
   * The status code a path returns.
   */
  protected function statusOf(string $path): int {
    $this->drupalGet($path);
    return $this->getSession()->getStatusCode();
  }

  /**
   * Posts to a BPMN editor endpoint.
   */
  protected function post(string $endpoint, array $data): string {
    $this->getSession()->getDriver()->getClient()->request('POST', "/admin/aabenforms/workflow-templates/wizard/$endpoint", $data);
    return $this->getSession()->getPage()->getContent();
  }

  /**
   * Each page opens for its own permission and for nobody else.
   */
  public function testAccess(): void {
    $flow = $this->createWorkflow('Henvendelser');
    $templates = '/admin/aabenforms/workflow-templates';
    $pages = [
      'administer workflows' => [
        $templates,
        "$templates/wizard",
        "$templates/preview/contact_form",
        "$templates/delete/$flow",
        '/admin/config/workflow/aabenforms/templates',
        '/admin/aabenforms/flows',
        "/admin/aabenforms/flow/$flow/graph",
        "/admin/aabenforms/flow/$flow/graph.json",
      ],
      'access aabenforms admin' => [
        '/admin/aabenforms/elections',
        '/admin/aabenforms/elections/med_2026/results',
      ],
    ];
    foreach (['access content', ...array_keys($pages)] as $permission) {
      $this->setUpCurrentUser(permissions: [$permission]);
      foreach ($pages as $required => $paths) {
        foreach ($paths as $path) {
          $this->assertSame($permission === $required ? 200 : 403, $this->statusOf($path), "$path with '$permission'");
        }
      }
      foreach (['autosave', 'validate', 'export', 'generate-svg'] as $endpoint) {
        $this->post($endpoint, ['bpmn_xml' => '<a/>']);
        $this->assertSame($permission === 'administer workflows' ? 200 : 403, $this->getSession()->getStatusCode(), "$endpoint with '$permission'");
      }
    }
  }

  /**
   * Deleting a workflow asks first, then removes only that flow.
   */
  public function testDeleteWorkflow(): void {
    $this->setUpCurrentUser(permissions: ['administer workflows']);
    $doomed = $this->createWorkflow('Slettes');
    $kept = $this->createWorkflow('Bevares');
    $flows = $this->container->get('entity_type.manager')->getStorage('eca');

    // Form actions point at the main request, so the one the test kernel
    // starts with has to go.
    $this->container->get('request_stack')->pop();
    $this->drupalGet("/admin/aabenforms/workflow-templates/delete/$doomed");
    $this->assertSession()->pageTextContains("delete the workflow instance $doomed?");
    $this->assertNotNull($flows->load($doomed));

    $this->getSession()->getPage()->pressButton('Delete Workflow');
    $flows->resetCache();
    $this->assertNull($flows->load($doomed));
    $this->assertNotNull($flows->load($kept));

    $this->drupalGet('/admin/aabenforms/workflow-templates');
    $this->assertSession()->pageTextContains('Bevares');
    $this->assertSession()->pageTextNotContains('Slettes');
  }

  /**
   * The lists tell running flows from switched-off ones.
   */
  public function testFlowStatusIsShown(): void {
    $this->setUpCurrentUser(permissions: ['administer workflows']);
    $this->createWorkflow('Kører');
    $this->createWorkflow('Slukket', FALSE);

    $this->drupalGet('/admin/aabenforms/workflow-templates');
    foreach (['Kører' => 'Active', 'Slukket' => 'Inactive'] as $label => $status) {
      $rows = $this->getNodeElementsByXpath('//tr[td[1]=:label and td[4]=:status]', [
        ':label' => $label,
        ':status' => $status,
      ]);
      $this->assertCount(1, $rows);
    }
    $this->drupalGet('/admin/aabenforms/flows');
    $this->assertSession()->pageTextContains('1 enabled of 2 flows in 1 journeys.');
  }

  /**
   * The flow diagram follows the saved flow; an unknown flow is a 404.
   */
  public function testFlowGraph(): void {
    $this->setUpCurrentUser(permissions: ['administer workflows']);
    $flow = $this->createWorkflow('Henvendelser');

    $graph = json_decode($this->drupalGet("/admin/aabenforms/flow/$flow/graph.json"), TRUE);
    $this->assertContains('action_Task_SendConfirmation', array_column($graph['nodes'], 'id'));
    $this->drupalGet("/admin/aabenforms/flow/$flow/graph");
    $this->assertSession()->responseContains('Send Confirmation');

    $this->assertSame(404, $this->statusOf('/admin/aabenforms/flow/findes_ikke/graph'));
    $this->assertSame(404, $this->statusOf('/admin/aabenforms/flow/findes_ikke/graph.json'));
  }

  /**
   * The editor is told what is wrong with a diagram.
   */
  public function testValidateDiagram(): void {
    $this->setUpCurrentUser(permissions: ['administer workflows']);
    $xml = file_get_contents(dirname(__DIR__, 3) . '/workflows/contact_form.bpmn');

    $valid = json_decode($this->post('validate', ['bpmn_xml' => $xml]), TRUE);
    $this->assertSame([TRUE, []], [$valid['valid'], $valid['errors']]);

    $broken = str_replace('targetRef="EndEvent_1"', 'targetRef="Findes_Ikke"', $xml);
    $invalid = json_decode($this->post('validate', ['bpmn_xml' => $broken]), TRUE);
    $this->assertFalse($invalid['valid']);
    $this->assertSame(['Sequence flow references invalid target: Findes_Ikke'], $invalid['errors']);

    foreach (['autosave', 'validate', 'export', 'generate-svg'] as $endpoint) {
      $this->post($endpoint, []);
      $this->assertSame(400, $this->getSession()->getStatusCode(), $endpoint);
    }
  }

  /**
   * The results page counts each ballot for the right candidate.
   */
  public function testElectionResults(): void {
    $this->setUpCurrentUser(permissions: ['access aabenforms admin']);
    $election = $this->container->get('aabenforms_workflows.election');
    $election->create('another', 'Andet valg', [['index' => 0, 'label' => 'Emil']], 1000, 2000);
    foreach (['a' => 1, 'b' => 1, 'c' => 0, 'd' => 1] as $voter => $choice) {
      $election->recordBallot('med_2026', $voter, $choice);
    }
    $election->recordBallot('another', 'a', 0);

    $this->drupalGet('/admin/aabenforms/elections');
    $this->clickLink('Results', $this->rowOf('MED-valg <2026>'));
    $this->assertSession()->pageTextContains('4 ballots');
    $rows = array_map(static fn ($row) => preg_replace('/\s+/', ' ', trim($row->getText())), $this->getNodeElementsByXpath('//tbody/tr'));
    $this->assertSame(['Freja 1 25%', 'Lars 3 75%'], $rows);
    $this->assertSession()->responseContains('MED-valg &lt;2026&gt;');

    $this->assertSame(404, $this->statusOf('/admin/aabenforms/elections/findes_ikke/results'));
  }

  /**
   * The position of an election in the list.
   */
  protected function rowOf(string $label): int {
    $labels = array_map(static fn ($cell) => $cell->getText(), $this->getNodeElementsByXpath('//tbody/tr/td[1]'));
    return (int) array_search($label, $labels, TRUE);
  }

}
