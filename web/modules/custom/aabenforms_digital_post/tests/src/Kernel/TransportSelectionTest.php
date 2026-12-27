<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_digital_post\Kernel;

use Drupal\aabenforms_digital_post\DigitalPost\DigitalPost;
use Drupal\aabenforms_digital_post\DigitalPost\Recipient;
use Drupal\aabenforms_digital_post\DigitalPost\Result;
use Drupal\aabenforms_digital_post\DigitalPost\Sender;
use Drupal\aabenforms_digital_post\Exception\DigitalPostException;
use Drupal\aabenforms_digital_post\Service\Sf1601ClientInterface;
use Drupal\KernelTests\KernelTestBase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the transport chosen by test_mode and the WireMock transport.
 */
#[Group('aabenforms_digital_post')]
class TransportSelectionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'key',
    'encrypt',
    'real_aes',
    'domain',
    'aabenforms_core',
    'aabenforms_digital_post',
  ];

  /**
   * The queued HTTP responses.
   */
  private MockHandler $http;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['aabenforms_digital_post']);
    $this->http = new MockHandler();
    $this->container->set('http_client', new Client(['handler' => HandlerStack::create($this->http)]));
  }

  /**
   * Each mode selects its own transport.
   */
  #[DataProvider('provideModes')]
  public function testModeSelectsTransport(string $mode): void {
    $this->assertSame($mode, $this->transport($mode)->modeLabel());
  }

  /**
   * Data provider for testModeSelectsTransport().
   */
  public static function provideModes(): array {
    return [['fake_db'], ['wiremock'], ['live_test'], ['live']];
  }

  /**
   * A missing or unknown mode never falls back to a pretend delivery.
   */
  #[DataProvider('provideUnusableModes')]
  public function testUnusableModeIsRefused(?string $mode): void {
    $this->expectException(DigitalPostException::class);
    $this->transport($mode);
  }

  /**
   * Data provider for testUnusableModeIsRefused().
   */
  public static function provideUnusableModes(): array {
    return ['unset' => [NULL], 'empty' => [''], 'unknown' => ['production']];
  }

  /**
   * The answer decides whether the letter is sent, retried or given up on.
   */
  #[DataProvider('provideAnswers')]
  public function testWireMockAnswerMapping(Response|ConnectException $answer, string $status, ?string $reason): void {
    $this->http->append($answer);

    $result = $this->transport('wiremock')->send($this->letter(), 'tx-1');

    $this->assertSame($status, $result->status);
    $this->assertSame($reason, $result->reasonCode);
    $request = $this->http->getLastRequest();
    $this->assertSame('http://wiremock:8080/service/KombiPostAfsend_1/kombi', (string) $request->getUri());
    $this->assertSame('tx-1', $request->getHeaderLine('X-Transaction-Id'));
    $this->assertStringContainsString('Afgørelse i din sag', (string) $request->getBody());
  }

  /**
   * Data provider for testWireMockAnswerMapping().
   */
  public static function provideAnswers(): array {
    return [
      'accepted' => [new Response(202), Result::SUCCESS, NULL],
      'rejected' => [new Response(413), Result::FAILURE, Result::REASON_VALIDATION],
      'server error' => [new Response(500), Result::FAILURE, Result::REASON_TRANSPORT],
      'no connection' => [
        new ConnectException('refused', new Request('POST', '/')),
        Result::FAILURE,
        Result::REASON_TRANSPORT,
      ],
    ];
  }

  /**
   * Sets the mode and builds its transport.
   */
  private function transport(?string $mode): Sf1601ClientInterface {
    // Unusable modes are not valid configuration, so skip the schema check.
    $this->config('aabenforms_digital_post.settings')->set('test_mode', $mode)->save(TRUE);
    return $this->container->get('aabenforms_digital_post.sf1601_client_factory')->create();
  }

  /**
   * A valid letter.
   */
  private function letter(): DigitalPost {
    return new DigitalPost(Recipient::cpr('2512489996'), new Sender('12345678', 'Test Kommune'), 'Afgørelse i din sag', '<p>Afgørelse.</p>');
  }

}
