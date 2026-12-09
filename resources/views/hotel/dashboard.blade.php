<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Hotel Operations</title>
    <style>
        :root {
            --ink: #16324f;
            --muted: #5b6b7c;
            --paper: #f3f7fb;
            --card: #ffffff;
            --line: #d7e2ec;
            --accent: #0f6e8c;
            --good: #1f7a4c;
            --bad: #a33b3b;
            --warn: #9a6b12;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: "Iowan Old Style", "Palatino Linotype", Palatino, Georgia, serif;
            color: var(--ink);
            background:
                radial-gradient(circle at top left, rgba(15, 110, 140, 0.12), transparent 40%),
                linear-gradient(180deg, #e8f1f6 0%, var(--paper) 45%, #eef3f7 100%);
            min-height: 100vh;
        }
        header {
            padding: 1.5rem 2rem 0.5rem;
        }
        h1 {
            margin: 0;
            font-size: 2rem;
            letter-spacing: 0.02em;
        }
        .sub {
            color: var(--muted);
            margin-top: 0.35rem;
            font-family: ui-sans-serif, system-ui, sans-serif;
            font-size: 0.95rem;
        }
        .wrap {
            padding: 1rem 2rem 2rem;
            display: grid;
            gap: 1rem;
        }
        .banner {
            padding: 0.9rem 1rem;
            border: 1px solid #f0d2a8;
            background: #fff7ea;
            color: var(--warn);
            font-family: ui-sans-serif, system-ui, sans-serif;
        }
        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 1rem;
        }
        section {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 12px;
            padding: 1rem;
            box-shadow: 0 10px 30px rgba(22, 50, 79, 0.04);
        }
        section h2 {
            margin: 0 0 0.75rem;
            font-size: 1.15rem;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-family: ui-sans-serif, system-ui, sans-serif;
            font-size: 0.85rem;
        }
        th, td {
            text-align: left;
            padding: 0.45rem 0.35rem;
            border-bottom: 1px solid var(--line);
            vertical-align: top;
        }
        th { color: var(--muted); font-weight: 600; }
        .pill {
            display: inline-block;
            padding: 0.1rem 0.45rem;
            border-radius: 999px;
            font-size: 0.75rem;
            border: 1px solid var(--line);
        }
        .ok { color: var(--good); border-color: #b7e0c8; background: #eefaf3; }
        .no { color: var(--bad); border-color: #efc2c2; background: #fff1f1; }
        .meta {
            font-family: ui-sans-serif, system-ui, sans-serif;
            color: var(--muted);
            font-size: 0.85rem;
        }
        code {
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 0.8rem;
        }
        .empty { color: var(--muted); font-family: ui-sans-serif, system-ui, sans-serif; }
        .actions {
            display: flex;
            gap: 0.75rem;
            flex-wrap: wrap;
            margin-top: 0.75rem;
        }
        a.button {
            text-decoration: none;
            background: var(--accent);
            color: white;
            padding: 0.55rem 0.9rem;
            border-radius: 8px;
            font-family: ui-sans-serif, system-ui, sans-serif;
            font-size: 0.9rem;
        }
    </style>
</head>
<body>
<header>
    <h1>Azzurro Hotel Desk</h1>
    <p class="sub">Live view from <code>{{ $apiUrl }}</code></p>
    <div class="actions">
        <a class="button" href="{{ url('/?after='.(int) $next) }}">Refresh events</a>
    </div>
</header>

<div class="wrap">
    @if ($error)
        <div class="banner">{{ $error }}</div>
    @endif

    <div class="grid">
        <section>
            <h2>Rooms</h2>
            @if (count($rooms) === 0)
                <p class="empty">No room data yet.</p>
            @else
                <table>
                    <thead>
                    <tr>
                        <th>Room</th>
                        <th>Floor</th>
                        <th>Type</th>
                        <th>Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($rooms as $room)
                        <tr>
                            <td>{{ $room['room'] ?? '—' }}</td>
                            <td>{{ $room['floor'] ?? '—' }}</td>
                            <td>{{ $room['type'] ?? '—' }}</td>
                            <td>
                                @if (!empty($room['occupied_by']))
                                    <span class="pill no">occupied</span>
                                @else
                                    <span class="pill ok">free</span>
                                @endif
                                @if (!empty($room['clean']))
                                    <span class="pill ok">clean</span>
                                @else
                                    <span class="pill no">dirty</span>
                                @endif
                                @if (!empty($room['cleaner_inside']))
                                    <span class="pill">cleaner</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        <section>
            <h2>Bookings</h2>
            @if (count($bookings) === 0)
                <p class="empty">No bookings yet.</p>
            @else
                <table>
                    <thead>
                    <tr>
                        <th>Guest</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Room</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($bookings as $booking)
                        <tr>
                            <td>
                                {{ $booking['guest'] ?? '—' }}
                                <div class="meta">#{{ $booking['booking_id'] ?? '—' }}</div>
                            </td>
                            <td>
                                {{ $booking['room_type'] ?? '—' }}
                                @if (!empty($booking['step_free']))
                                    <div class="meta">step-free</div>
                                @endif
                                @if (!empty($booking['children']))
                                    <div class="meta">children: {{ $booking['children'] }}</div>
                                @endif
                            </td>
                            <td>{{ $booking['status'] ?? '—' }}</td>
                            <td>{{ $booking['room'] ?? '—' }}</td>
                        </tr>
                        @if (!empty($booking['comment']))
                            <tr>
                                <td colspan="4" class="meta">Comment: {{ $booking['comment'] }}</td>
                            </tr>
                        @endif
                    @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    </div>

    <section>
        <h2>Events <span class="meta">after={{ $next }}</span></h2>
        @if (count($events) === 0)
            <p class="empty">No events returned.</p>
        @else
            <table>
                <thead>
                <tr>
                    <th>ID</th>
                    <th>Type</th>
                    <th>When</th>
                    <th>Data</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($events as $event)
                    <tr>
                        <td>{{ $event['event_id'] ?? '—' }}</td>
                        <td>{{ $event['type'] ?? '—' }}</td>
                        <td>{{ $event['occurred_at'] ?? '—' }}</td>
                        <td><code>{{ json_encode($event['data'] ?? []) }}</code></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </section>

    <p class="meta">
        Automation: run <code>php artisan hotel:run</code> after starting a practice or final day on the interview page.
    </p>
</div>
</body>
</html>
