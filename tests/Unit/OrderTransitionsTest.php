<?php

namespace Tests\Unit;

use App\Domain\Notifications\NotificationState;
use App\Domain\Notifications\NotificationTransition;
use App\Domain\Orders\InvalidTransitionException;
use App\Domain\Payments\PaymentState;
use App\Domain\Payments\PaymentTransition;
use App\Domain\Shipping\ShipmentState;
use App\Domain\Shipping\ShipmentTransition;
use App\Jobs\CreateShipmentJob;
use App\Jobs\DeliverNotificationJob;
use App\Jobs\ProcessPayment;
use App\Jobs\ProcessWebhookEvent;
use App\Support\Resilience\ExponentialBackoff;
use PHPUnit\Framework\TestCase;

class OrderTransitionsTest extends TestCase
{
    public function test_payment_success_cannot_return_to_pending(): void
    {
        $transitions = new PaymentTransition;

        $transitions->assert(PaymentState::Pending, PaymentState::Processing);
        $transitions->assert(PaymentState::Processing, PaymentState::Unknown);
        $transitions->assert(PaymentState::Processing, PaymentState::Succeeded);

        $this->expectException(InvalidTransitionException::class);
        $transitions->assert(PaymentState::Succeeded, PaymentState::Pending);
    }

    public function test_a_created_shipment_cannot_fail_later(): void
    {
        $this->expectException(InvalidTransitionException::class);

        (new ShipmentTransition)->assert(ShipmentState::Created, ShipmentState::Failed);
    }

    public function test_a_sent_notification_cannot_fail_later(): void
    {
        $this->expectException(InvalidTransitionException::class);

        (new NotificationTransition)->assert(NotificationState::Sent, NotificationState::Failed);
    }

    public function test_exhausted_operations_can_be_queued_again(): void
    {
        (new PaymentTransition)->assert(PaymentState::NeedsReview, PaymentState::Pending);
        (new ShipmentTransition)->assert(ShipmentState::NeedsReview, ShipmentState::Pending);
        (new NotificationTransition)->assert(NotificationState::Failed, NotificationState::Pending);

        $this->addToAssertionCount(3);
    }

    public function test_backoff_grows_and_stays_bounded(): void
    {
        $backoff = new ExponentialBackoff;

        $this->assertSame(1, $backoff->seconds(1));
        $this->assertSame(2, $backoff->seconds(2));
        $this->assertSame(4, $backoff->seconds(3));
        $this->assertSame(30, $backoff->seconds(10));
    }

    public function test_jobs_are_reserved_for_separate_queues(): void
    {
        $this->assertSame('payments', (new ProcessPayment('payment'))->queue);
        $this->assertSame('shipping', (new CreateShipmentJob('shipment'))->queue);
        $this->assertSame('notifications', (new DeliverNotificationJob('notification'))->queue);
        $this->assertSame('webhooks', (new ProcessWebhookEvent('event'))->queue);
    }
}
