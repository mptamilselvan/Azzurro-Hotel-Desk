<?php

namespace App\Http\Controllers;

use App\Services\Hotel\HotelApiClient;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class HotelDashboardController extends Controller
{
    public function __construct(private readonly HotelApiClient $api) {}

    public function index(Request $request): View
    {
        $error = null;
        $rooms = [];
        $bookings = [];
        $events = [];
        $next = $request->integer('after', 0);

        try {
            $rooms = $this->listOf($this->api->rooms(), 'rooms');
            $bookings = $this->listOf($this->api->bookings(), 'bookings');
            $eventPayload = $this->api->events($next);
            $events = $eventPayload['events'];
            $next = $eventPayload['next'] ?? $next;
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        return view('hotel.dashboard', [
            'error' => $error,
            'rooms' => $rooms,
            'bookings' => $bookings,
            'events' => $events,
            'next' => $next,
            'apiUrl' => config('hotel.api_url'),
        ]);
    }

    /**
     * @param  array<string, mixed>|list<mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function listOf(array $payload, string $key): array
    {
        if (array_is_list($payload)) {
            return $payload;
        }

        $list = $payload[$key] ?? [];

        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }
}
