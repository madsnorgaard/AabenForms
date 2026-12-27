<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Kernel\Plugin\Action;

use Drupal\Core\Mail\MailManager;

/**
 * The core mail manager without the render-context fiber around doMail().
 *
 * Xdebug 3.4.4 crashes PHP when it collects coverage inside that fiber.
 */
class FiberlessMailManager extends MailManager {

  /**
   * {@inheritdoc}
   */
  public function mail($module, $key, $to, $langcode, $params = [], $reply = NULL, $send = TRUE) {
    return $this->doMail($module, $key, $to, $langcode, $params, $reply, $send);
  }

}
