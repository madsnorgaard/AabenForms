<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_webform\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\webform\Entity\Webform;
use Drupal\webform\WebformSubmissionForm;

/**
 * Tests CPR validation when a Drupal-rendered webform is submitted.
 *
 * @group aabenforms_webform
 */
class CprFieldValidationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'path',
    'path_alias',
    'field',
    'key',
    'encrypt',
    'domain',
    'webform',
    'aabenforms_core',
    'aabenforms_webform',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('webform_submission');
    $this->installEntitySchema('path_alias');
    $this->installSchema('webform', ['webform']);
    $this->installConfig(['system', 'webform']);
  }

  /**
   * Submits a CPR through the form's own validation.
   *
   * @return array
   *   Error messages keyed by element; empty when the submission is valid.
   */
  protected function submitCpr(string $cpr, bool $required = FALSE): array {
    $webform = Webform::create(['id' => 'cpr_validation', 'title' => 'CPR']);
    $webform->setElements([
      'cpr' => ['#type' => 'cpr_field', '#title' => 'CPR', '#required' => $required],
    ]);
    $webform->save();
    $errors = WebformSubmissionForm::submitFormValues([
      'webform_id' => 'cpr_validation',
      'data' => ['cpr' => $cpr],
    ], TRUE);
    return array_map('strval', $errors ?? []);
  }

  /**
   * An invalid CPR is refused with the message for that kind of mistake.
   *
   * @dataProvider invalidCprProvider
   */
  public function testInvalidCprIsRefused(string $cpr, string $message): void {
    $this->assertStringContainsString($message, $this->submitCpr($cpr)['cpr'] ?? '');
  }

  /**
   * Provides CPR numbers the form must refuse.
   */
  public static function invalidCprProvider(): array {
    return [
      'letters' => ['010170123A', 'exactly 10 digits'],
      'too short' => ['123456789', 'exactly 10 digits'],
      'impossible date' => ['3002701234', 'Invalid CPR number'],
      'all zeroes pass the checksum but are no date' => ['0000000000', 'Invalid CPR number'],
      'wrong check digit' => ['2403482211', 'Invalid CPR number'],
    ];
  }

  /**
   * A valid CPR passes.
   */
  public function testValidCprIsAccepted(): void {
    $this->assertSame([], $this->submitCpr('2403482210'));
  }

  /**
   * An empty optional field is fine; an empty required one is not.
   *
   * @testWith [false, []]
   *           [true, ["cpr"]]
   */
  public function testEmptyCpr(bool $required, array $fieldsWithErrors): void {
    $this->assertSame($fieldsWithErrors, array_keys($this->submitCpr('', $required)));
  }

}
