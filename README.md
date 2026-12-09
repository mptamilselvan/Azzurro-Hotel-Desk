# Hotel Day Manager (Laravel)

Autonomous hotel operations client for the Azzurro Hotels interview API. It assigns rooms, cleans, repairs, answers guest messages, and reacts to mid-day notices.

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Put your API credentials in `.env`:

```env
HOTEL_API_URL=https://ai-interview.azzurrohotels.com:3007/api/hotel/v1
HOTEL_API_KEY=your_key_here
```

Auth is `Authorization: Bearer <HOTEL_API_KEY>`.

## Run the hotel manager

1. Start a practice or final day on the interview page.
2. On your machine:

```bash
php artisan hotel:run
```

Useful options:

```bash
php artisan hotel:run --once
php artisan hotel:run --max-seconds=900
```

Logs stream to the terminal. The process polls `/events` and acts through:

| Action | Endpoint |
|--------|----------|
| Assign / move room | `POST /assign` |
| Clean room | `POST /clean` |
| Repair room | `POST /repair` |
| Reply to guest | `POST /reply` |

## Dashboard

```bash
php artisan serve
```

Open [http://127.0.0.1:8000](http://127.0.0.1:8000) for a live rooms / bookings / events view from the same API.

## Hotel layout rules

- 20 rooms on floors 1–4 (room `304` is floor 3)
- Ending digit `1`/`2` = single, `3`/`4` = double, `5` = family
- Guests may get a bigger room than booked, never a smaller one
- `step_free` guests must be on floor 1
- Hotel day runs 06:00–22:00

## Behaviour

- **Rooms**: arriving guests get a free, clean, suitable room (type, step-free / floor 1, booking comment preferences). Guests without a room wait ~30 hotel minutes.
- **Cleaning**: dirty rooms after checkout; 2 cleaners; 30 hotel minutes each; deadline 4 hours; never enter an occupied room.
- **Repairs**: one repair person; 45 hotel minutes; deadline 2 hours; triggered by room-problem messages or notices.
- **Messages**: reply within 2 hours, or 30 minutes when someone could get hurt. Topics are detected from the text. `escalate=true` only for refund or safety. Never promises a refund.
- **Notices**: parse deadline / rooms / floors and move, block, clean, or repair as needed.

## Tests

```bash
php artisan test
```
# Azzurro-Hotel-Desk
