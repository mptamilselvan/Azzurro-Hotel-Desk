<?php

namespace App\Services\Hotel;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class HotelApiClient
{
    public function __construct(
        private readonly ?string $baseUrl = null,
        private readonly ?string $apiKey = null,
    ) {}

    public function rooms(): array
    {
        return $this->get('/rooms');
    }

    public function bookings(): array
    {
        return $this->get('/bookings');
    }

    /**
     * @return array{events: array<int, array>, next: int|string|null}
     */
    public function events(int|string $after = 0): array
    {
        $payload = $this->get('/events', ['after' => $after]);

        if (array_is_list($payload)) {
            $lastId = 0;
            foreach ($payload as $event) {
                $lastId = max($lastId, (int) ($event['event_id'] ?? 0));
            }

            return [
                'events' => $payload,
                'next' => $lastId > 0 ? $lastId : $after,
            ];
        }

        return [
            'events' => $payload['events'] ?? [],
            'next' => $payload['next'] ?? $payload['after'] ?? $after,
        ];
    }

    public function assign(int|string $bookingId, int|string $room): array
    {
        return $this->post('/assign', [
            'booking_id' => $bookingId,
            'room' => $room,
        ]);
    }

    public function clean(int|string $room): array
    {
        return $this->post('/clean', [
            'room' => $room,
        ]);
    }

    public function repair(int|string $room): array
    {
        return $this->post('/repair', [
            'room' => $room,
        ]);
    }

    /**
     * @param  list<string>  $topics
     */
    public function reply(int|string $messageId, string $text, array $topics, bool $escalate): array
    {
        return $this->post('/reply', [
            'message_id' => $messageId,
            'text' => $text,
            'topics' => array_values($topics),
            'escalate' => $escalate,
        ]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        try {
            $response = $this->http()
                ->get($this->url($path), $query)
                ->throw();
        } catch (RequestException $e) {
            $this->logFailure('GET', $path, $e);
            throw $this->toRuntimeException($e);
        }

        return $this->decode($response->json());
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $body): array
    {
        try {
            $response = $this->http()
                ->post($this->url($path), $body)
                ->throw();
        } catch (RequestException $e) {
            $this->logFailure('POST', $path, $e, $body);
            throw $this->toRuntimeException($e);
        }

        $json = $response->json();

        return is_array($json) ? $json : ['ok' => true];
    }

    private function toRuntimeException(RequestException $e): RuntimeException
    {
        $json = $e->response?->json();
        if (is_array($json) && isset($json['error']) && is_string($json['error'])) {
            return new RuntimeException($json['error'], $e->response?->status() ?? 0, $e);
        }

        return new RuntimeException($e->getMessage(), $e->response?->status() ?? 0, $e);
    }

    private function http(): PendingRequest
    {
        $key = $this->apiKey ?? config('hotel.api_key');

        if (! is_string($key) || $key === '') {
            throw new RuntimeException('HOTEL_API_KEY is not configured.');
        }

        return Http::baseUrl($this->base())
            ->withToken($key)
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->retry(2, 250, throw: false);
    }

    private function base(): string
    {
        $url = $this->baseUrl ?? config('hotel.api_url');

        if (! is_string($url) || $url === '') {
            throw new RuntimeException('HOTEL_API_URL is not configured.');
        }

        return rtrim($url, '/');
    }

    private function url(string $path): string
    {
        return $this->base().'/'.ltrim($path, '/');
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $json): array
    {
        if (! is_array($json)) {
            return [];
        }

        if (isset($json['error']) && is_string($json['error'])) {
            throw new RuntimeException($json['error']);
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function logFailure(string $method, string $path, RequestException $e, array $body = []): void
    {
        Log::warning('Hotel API request failed', [
            'method' => $method,
            'path' => $path,
            'status' => $e->response?->status(),
            'body' => $body,
            'response' => $e->response?->json() ?? $e->response?->body(),
        ]);
    }
}
