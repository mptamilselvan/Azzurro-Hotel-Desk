<?php

namespace Tests\Unit;

use App\Services\Hotel\RoomAssigner;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RoomAssignerTest extends TestCase
{
    #[Test]
    public function it_derives_type_and_floor_from_room_number(): void
    {
        $assigner = new RoomAssigner;

        $this->assertSame('single', $assigner->typeFromRoomNumber('101'));
        $this->assertSame('single', $assigner->typeFromRoomNumber('202'));
        $this->assertSame('double', $assigner->typeFromRoomNumber('303'));
        $this->assertSame('double', $assigner->typeFromRoomNumber('304'));
        $this->assertSame('family', $assigner->typeFromRoomNumber('405'));
        $this->assertSame(3, $assigner->floorFromNumber('304'));
    }

    #[Test]
    public function it_allows_bigger_but_not_smaller_rooms(): void
    {
        $assigner = new RoomAssigner;
        $rooms = [
            ['room' => '101', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
            ['room' => '103', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
            ['room' => '105', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
        ];

        $forDouble = $assigner->choose(
            ['room_type' => 'double', 'step_free' => false, 'children' => 0, 'comment' => ''],
            $rooms,
        );
        $this->assertContains($forDouble, ['103', '105']);
        $this->assertNotSame('101', $forDouble);
    }

    #[Test]
    public function step_free_must_be_floor_one(): void
    {
        $assigner = new RoomAssigner;
        $room = $assigner->choose(
            ['room_type' => 'double', 'step_free' => true, 'children' => 0, 'comment' => ''],
            [
                ['room' => '203', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
                ['room' => '103', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
                ['room' => '403', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
            ],
        );

        $this->assertSame('103', $room);
    }

    #[Test]
    public function heights_fear_caps_max_floor_at_two(): void
    {
        $assigner = new RoomAssigner;
        $applied = $assigner->applyMessageRequirements(
            ['booking_id' => '1', 'room_type' => 'double', 'step_free' => false, 'comment' => ''],
            'I am scared of heights, nothing above the second floor please.',
        );

        $this->assertTrue($applied['needs_move']);
        $this->assertSame(2, $assigner->extractMaxFloor($applied['booking']['comment']));

        $room = $assigner->choose($applied['booking'], [
            ['room' => '402', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
            ['room' => '203', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
            ['room' => '303', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
        ]);

        $this->assertSame('203', $room);
        $this->assertFalse($assigner->isSuitable($applied['booking'], [
            'room' => '402', 'occupied_by' => 'Ines', 'clean' => true,
        ]));
    }

    #[Test]
    public function double_booking_rejects_single_rooms(): void
    {
        $assigner = new RoomAssigner;
        $booking = ['room_type' => 'double', 'step_free' => false, 'guest' => 'Ben', 'comment' => ''];

        $this->assertFalse($assigner->isSuitable($booking, [
            'room' => '302', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false,
        ]));
        $this->assertFalse($assigner->isSuitable($booking, [
            'room' => '202', 'occupied_by' => 'Ben', 'clean' => true,
        ]));
        $this->assertTrue($assigner->isSuitable($booking, [
            'room' => '303', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false,
        ]));
    }

    #[Test]
    public function it_normalizes_type_field_values(): void
    {
        $assigner = new RoomAssigner;

        $this->assertSame('double', $assigner->normalizeBookedType('Double'));
        $this->assertSame('double', $assigner->normalizeBookedType('type'));
        $this->assertSame('family', $assigner->normalizeBookedType('Family'));
        $this->assertSame('double', $assigner->normalizeBookingPayload([
            'booking_id' => '1',
            'type' => 'double',
        ])['room_type']);
    }

    #[Test]
    public function wheelchair_message_requires_floor_one(): void
    {
        $assigner = new RoomAssigner;
        $applied = $assigner->applyMessageRequirements(
            ['booking_id' => '1', 'room_type' => 'double', 'step_free' => false, 'comment' => ''],
            'My father uses a wheelchair.',
        );

        $this->assertTrue($applied['booking']['step_free']);
        $this->assertSame('104', $assigner->choose($applied['booking'], [
            ['room' => '204', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
            ['room' => '104', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
        ]));
    }
}
