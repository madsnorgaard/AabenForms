<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_institution\Kernel;

use ColinODell\PsrTestLogger\TestLogger;
use Drupal\aabenforms_core\Demo\DemoEnvironment;
use Drupal\aabenforms_institution\Drush\InstitutionCommands;
use Drupal\aabenforms_institution\Service\InstitutionRegistry;
use Drupal\KernelTests\KernelTestBase;
use Drush\Log\DrushLoggerManager;

/**
 * Tests the institution import and the lookup flows route review tasks by.
 *
 * @group aabenforms_institution
 */
class InstitutionImportAndLookupTest extends KernelTestBase {

  protected const HEADER = "institution_number,name,type,district,leader_name,leader_email,parent_number,active\n";

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'options',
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
    'aabenforms_institution',
  ];

  /**
   * The institution registry.
   */
  protected InstitutionRegistry $registry;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('aabenforms_institution');
    $this->registry = $this->container->get('aabenforms_institution.registry');
  }

  /**
   * Imports CSV rows and returns the messages the command logged.
   */
  protected function import(string $rows): string {
    $file = $this->siteDirectory . '/institutions.csv';
    file_put_contents($file, self::HEADER . $rows);
    $messages = new TestLogger();
    $logger = new DrushLoggerManager();
    $logger->add('test', $messages);
    $command = new InstitutionCommands($this->container->get('entity_type.manager'), $this->registry, new DemoEnvironment());
    $command->setLogger($logger);
    $command->seed(['file' => $file]);
    return implode("\n", array_column($messages->records, 'message'));
  }

  /**
   * Runs the lookup action and returns the tokens it wrote.
   */
  protected function lookup(string $number): array {
    $tokens = $this->container->get('eca.token_services');
    $tokens->addTokenData('institution_number', $number);
    $this->container->get('plugin.manager.action')->createInstance('aabenforms_institution_lookup', [
      'institution_number_token' => 'institution_number',
      'result_token' => 'institution',
    ])->execute();
    return [
      (string) $tokens->getTokenData('institution_status'),
      (string) $tokens->getTokenData('institution_leader_email'),
    ];
  }

  /**
   * A bad row is skipped with a warning; the rest is imported and linked.
   */
  public function testImportSurvivesBadRows(): void {
    $log = $this->import(<<<CSV
      751101,Skole,skole,Midt,Leder,skole@example.dk,751000,1
      751102,"Ufuldstændig række",skole

      751103,Uden nummer på forælder,skole,,,,999999,1
      751000,Forvaltning,forvaltning,,Chef,chef@example.dk,,1

      CSV);

    $this->assertSame('751000', $this->registry->findByNumber('751101')->get('parent_institution')->entity->getInstitutionNumber());
    $this->assertNull($this->registry->findByNumber('751102'));
    $this->assertTrue($this->registry->findByNumber('751103')->get('parent_institution')->isEmpty());
    $this->assertStringContainsString('Skipped ragged CSV row (3 columns, expected 8)', $log);
    $this->assertStringContainsString('Parent 999999 for institution 751103 not found', $log);
    $this->assertStringContainsString('3 created, 0 updated', $log);
  }

  /**
   * A new import replaces old leaders, parents and closed institutions.
   */
  public function testReimportUpdatesInPlace(): void {
    $this->import("751000,Forvaltning,forvaltning,,Chef,chef@example.dk,,1\n751101,Skole,skole,,Leder,skole@example.dk,751000,1\n");
    $id = $this->registry->findByNumber('751101')->id();
    $this->assertSame(['found', 'skole@example.dk'], $this->lookup('751101'));

    $log = $this->import("751101,Ny Skole,skole,,,,,1\n751000,Forvaltning,forvaltning,,Chef,chef@example.dk,,0\n");
    $school = $this->registry->findByNumber('751101');
    $this->assertSame($id, $school->id());
    $this->assertSame('Ny Skole', $school->label());
    $this->assertStringContainsString('0 created, 2 updated', $log);
    // The old leader and the old parent no longer receive review tasks.
    $this->assertSame(['found', ''], $this->lookup('751101'));
    $this->assertSame(['not_found', ''], $this->lookup('751000'));
  }

  /**
   * Without a leader the parent's gets the task; without a match nobody does.
   */
  public function testLookupRouting(): void {
    $this->import("751000,Forvaltning,forvaltning,,Chef,chef@example.dk,,1\n751101,Skole,skole,,,,751000,1\n");
    $this->assertSame(['found', 'chef@example.dk'], $this->lookup(' 751101 '));
    // Also right after a hit: an old address must not linger in the tokens.
    $this->assertSame(['not_found', ''], $this->lookup('999999'));
    $this->assertSame(['found', 'chef@example.dk'], $this->lookup('751101'));
    $this->assertSame(['skipped', ''], $this->lookup(''));
  }

}
