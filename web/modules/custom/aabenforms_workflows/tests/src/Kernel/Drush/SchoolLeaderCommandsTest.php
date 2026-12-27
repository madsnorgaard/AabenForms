<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Drush;

use Composer\InstalledVersions;
use Drupal\aabenforms_core\Demo\DemoEnvironment;
use Drupal\aabenforms_workflows\Drush\SchoolLeaderCommands;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\aabenforms_core\Traits\DemoEnvironmentTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * @coversDefaultClass \Drupal\aabenforms_workflows\Drush\SchoolLeaderCommands
 *
 * @group aabenforms_workflows
 */
class SchoolLeaderCommandsTest extends KernelTestBase {

  use DemoEnvironmentTrait;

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
    'language',
    'modeler_api',
    'eca',
    'aabenforms_core',
    'aabenforms_mitid',
    'aabenforms_workflows',
  ];

  /**
   * The output of the last command.
   */
  protected BufferedOutput $output;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    // The command formats its output with Drush's dt().
    require_once InstalledVersions::getInstallPath('drush/drush') . '/includes/output.inc';
    $this->setDemoEnvironment('ddev');
    $this->config('aabenforms_workflows.org_chart')->set('employees', [
      'E1003' => ['account_name' => 'skoleleder', 'institution_numbers' => ['751104']],
      'E1005' => ['account_name' => 'uden_skole'],
    ])->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->restoreDemoEnvironment();
    parent::tearDown();
  }

  /**
   * A new leader gets a working generated password and a minimal role.
   *
   * @covers ::ensureSkoleleder
   */
  public function testCreatesLeaderWithMinimalRole(): void {
    Role::create([
      'id' => SchoolLeaderCommands::ROLE,
      'label' => 'Skoleleder',
      'permissions' => ['administer users'],
    ])->save();

    $this->assertSame(SchoolLeaderCommands::EXIT_SUCCESS, $this->ensure('skoleleder'));

    $this->assertSame(['decide school transfer'], Role::load(SchoolLeaderCommands::ROLE)->getPermissions());
    $user = user_load_by_name('skoleleder');
    $this->assertTrue($user->isActive());
    $this->assertTrue($user->hasRole(SchoolLeaderCommands::ROLE));
    $this->assertSame(1, preg_match('/skoleleder: ([0-9a-f]{24})/', $this->output->fetch(), $match));
    $this->assertTrue($this->container->get('password')->check($match[1], $user->getPassword()));
  }

  /**
   * An existing account keeps its password unless a new one is given.
   *
   * @covers ::ensureSkoleleder
   */
  public function testExistingAccountKeepsItsPassword(): void {
    User::create(['name' => 'skoleleder', 'pass' => 'original', 'status' => 0])->save();
    $this->assertSame(SchoolLeaderCommands::EXIT_SUCCESS, $this->ensure('skoleleder'));
    $user = user_load_by_name('skoleleder');
    $this->assertTrue($user->isActive());
    $this->assertTrue($this->container->get('password')->check('original', $user->getPassword()));

    $this->ensure('skoleleder', 'changed');
    $this->assertTrue($this->container->get('password')->check('changed', user_load_by_name('skoleleder')->getPassword()));
    $this->assertCount(1, User::loadMultiple());
  }

  /**
   * The command fails when the account could not decide any case.
   *
   * @dataProvider unusableAccounts
   * @covers ::ensureSkoleleder
   */
  public function testReportsAccountThatCannotDecide(string $name, string $reason): void {
    $this->assertSame(SchoolLeaderCommands::EXIT_FAILURE, $this->ensure($name));
    $this->assertStringContainsString($reason, $this->output->fetch());
  }

  /**
   * Data provider for testReportsAccountThatCannotDecide().
   */
  public static function unusableAccounts(): array {
    return [
      'not an employee' => ['ukendt', 'is not in the org chart'],
      'no school' => ['uden_skole', 'has no institution_numbers'],
    ];
  }

  /**
   * Runs the command for an account name.
   */
  protected function ensure(string $name, ?string $password = NULL): int {
    $command = new SchoolLeaderCommands(
      $this->container->get('entity_type.manager'),
      $this->container->get('aabenforms_workflows.org_chart'),
      new DemoEnvironment(),
    );
    $this->output = $this->bufferCommandOutput($command);
    return $command->ensureSkoleleder(['name' => $name, 'mail' => 'skoleleder@example.dk', 'password' => $password]);
  }

}
