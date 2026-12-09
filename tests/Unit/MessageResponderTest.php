<?php

namespace Tests\Unit;

use App\Services\Hotel\MessageResponder;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MessageResponderTest extends TestCase
{
    #[Test]
    public function it_escalates_refund_requests_without_promising_money(): void
    {
        $responder = new MessageResponder;
        $result = $responder->compose('I want a full refund for this stay.');

        $this->assertTrue($result['escalate']);
        $this->assertContains('refund', $result['topics']);
        $this->assertStringContainsString('manager', strtolower($result['text']));
        $this->assertStringNotContainsString('you will get a refund', strtolower($result['text']));
        $this->assertStringNotContainsString('we will refund', strtolower($result['text']));
    }

    #[Test]
    public function it_marks_safety_messages_urgent_and_escalates(): void
    {
        $responder = new MessageResponder;
        $result = $responder->compose('Someone is hurt in our room and there is broken glass.');

        $this->assertTrue($result['urgent']);
        $this->assertTrue($result['escalate']);
        $this->assertContains('safety', $result['topics']);
    }

    #[Test]
    public function it_queues_repair_for_broken_room_items(): void
    {
        $responder = new MessageResponder;
        $result = $responder->compose('The AC is broken and not working', [
            'guest' => 'Alex',
            'booking_id' => 1,
        ], '204');

        $this->assertContains('room_problem', $result['topics']);
        $this->assertTrue($result['needs_repair']);
        $this->assertSame('204', $result['repair_room']);
        $this->assertFalse($result['escalate']);
    }
}
