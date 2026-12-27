<?php

declare(strict_types=1);

namespace Drupal\Tests\aabenforms_workflows\Unit\Service;

use Drupal\aabenforms_workflows\Service\CalendarService;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests slot generation and the booking rules.
 *
 * @coversDefaultClass \Drupal\aabenforms_workflows\Service\CalendarService
 * @group aabenforms_workflows
 */
class CalendarServiceTest extends UnitTestCase {

  protected const FRIDAY_10 = 'SLOT-20260612-1000';
  protected const FRIDAY_11 = 'SLOT-20260612-1100';

  /**
   * The service under test.
   */
  protected CalendarService $calendar;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $this->calendar = new CalendarService($logger_factory);
    // Bookings are static, so they outlive the service object.
    $this->calendar->clearAllBookings();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->calendar->clearAllBookings();
    parent::tearDown();
  }

  /**
   * Slots fill 10:00 to 16:00 on weekdays only, both end dates included.
   *
   * @covers ::getAvailableSlots
   */
  public function testSlotsCoverWeekdaysInOpeningHours(): void {
    // Friday 12 June to Monday 15 June 2026.
    $result = $this->calendar->getAvailableSlots('2026-06-12', '2026-06-15', 60);
    $this->assertSame(12, $result['total_slots']);
    $this->assertSame(['2026-06-12' => 6, '2026-06-15' => 6], array_count_values(array_column($result['slots'], 'date')));
    $this->assertSame(['10:00', '11:00'], [$result['slots'][0]['start_time'], $result['slots'][0]['end_time']]);
    $this->assertSame('16:00', $result['slots'][5]['end_time']);

    // A slot that would run past closing time is not offered.
    $long = $this->calendar->getAvailableSlots('2026-06-12', '2026-06-12', 240);
    $this->assertSame(['10:00'], array_column($long['slots'], 'start_time'));
  }

  /**
   * A reversed or unreadable range is an error, not an empty calendar.
   *
   * @covers ::getAvailableSlots
   */
  public function testInvalidRangeIsAnError(): void {
    $this->assertSame('error', $this->calendar->getAvailableSlots('2026-06-15', '2026-06-12')['status']);
    $this->assertSame('error', $this->calendar->getAvailableSlots('ikke en dato', '2026-06-12')['status']);
  }

  /**
   * Within one request, a booked slot is not offered or bookable until cancelled.
   *
   * @covers ::bookSlot
   * @covers ::cancelBooking
   * @covers ::getAvailableSlots
   */
  public function testSlotCannotBeBookedTwice(): void {
    $this->assertSame('failed', $this->calendar->bookSlot(self::FRIDAY_10, [])['status'], 'No attendees');

    $booking = $this->book(self::FRIDAY_10, 'Freja');
    $second = $this->calendar->bookSlot(self::FRIDAY_10, [['name' => 'Lars']]);
    $this->assertSame('failed', $second['status']);
    $this->assertSame('Freja', $this->calendar->getBooking($booking)['attendees'][0]['name']);
    $this->assertNotContains(self::FRIDAY_10, $this->offeredOnFriday());

    $this->assertSame('success', $this->calendar->cancelBooking($booking)['status']);
    $this->assertContains(self::FRIDAY_10, $this->offeredOnFriday());
    $this->assertSame('failed', $this->calendar->cancelBooking($booking)['status']);
  }

  /**
   * Rescheduling moves the booking, and never onto a taken slot.
   *
   * @covers ::rescheduleBooking
   */
  public function testReschedule(): void {
    $freja = $this->book(self::FRIDAY_10, 'Freja');
    $lars = $this->book(self::FRIDAY_11, 'Lars');

    $this->assertSame('failed', $this->calendar->rescheduleBooking($freja, self::FRIDAY_11)['status']);
    $this->assertSame(self::FRIDAY_10, $this->calendar->getBooking($freja)['slot_id']);
    $this->assertSame('Lars', $this->calendar->getBooking($lars)['attendees'][0]['name']);

    $this->assertSame('success', $this->calendar->rescheduleBooking($freja, 'SLOT-20260615-1000')['status']);
    $this->assertContains(self::FRIDAY_10, $this->offeredOnFriday());
    $this->assertSame([$freja], array_column($this->calendar->getBookingsInRange('2026-06-13', '2026-06-15'), 'booking_id'));
    $this->assertSame([$lars], array_column($this->calendar->getBookingsInRange('2026-06-12', '2026-06-12'), 'booking_id'));

    $this->assertSame('failed', $this->calendar->rescheduleBooking('BOOK-unknown', self::FRIDAY_10)['status']);
    $this->assertTrue($this->calendar->isSlotAvailable(self::FRIDAY_10));
  }

  /**
   * Books a slot and returns the booking id.
   */
  protected function book(string $slot, string $name): string {
    $result = $this->calendar->bookSlot($slot, [['name' => $name]]);
    $this->assertSame('success', $result['status']);
    return $result['booking_id'];
  }

  /**
   * Slot ids offered on Friday 12 June 2026.
   */
  protected function offeredOnFriday(): array {
    return array_column($this->calendar->getAvailableSlots('2026-06-12', '2026-06-12')['slots'], 'slot_id');
  }

}
