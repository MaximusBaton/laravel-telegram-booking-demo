<x-filament-panels::page>
    <style>
        .sch { --line: #e5e7eb; --muted: #6b7280; --off: #f3f4f6; --time-off: #fde8d8; --block: #e8f0fd; --accent: #2f6fde;
            --done: #eef2ee; --done-line: #6b8f71; --noshow: #fbeaea; --noshow-line: #b42318; --warn: #c2410c; --free: rgba(47, 111, 222, .08); }
        .dark .sch { --line: #374151; --muted: #9ca3af; --off: #1f2937; --time-off: #3b2a20; --block: #1e3a8a; --accent: #93b4f5;
            --done: #1f2d22; --done-line: #8fb996; --noshow: #3a1d1d; --noshow-line: #f19a92; --warn: #fb923c; --free: rgba(147, 180, 245, .12); }
        .sch-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; }
        .sch-bar h2 { font-size: 1.15rem; font-weight: 600; margin-right: auto; }
        .sch-bar form { display: flex; gap: 6px; align-items: center; }
        .sch-bar input[type=date] { border: 1px solid var(--line); border-radius: 8px; padding: 4px 8px; background: transparent; color: inherit; }
        .sch-note { color: var(--muted); font-size: .875rem; }
        .sch-notice { border-left: 4px solid var(--accent); padding: 6px 12px; background: var(--free); border-radius: 6px; font-size: .9rem; }
        .sch-scroll { overflow-x: auto; border: 1px solid var(--line); border-radius: 12px; }
        .sch-grid { display: grid; grid-template-columns: 56px repeat(var(--cols), minmax(150px, 1fr)); min-width: calc(56px + var(--cols) * 150px); }
        .sch-colhead { padding: 8px 10px; font-weight: 600; border-bottom: 1px solid var(--line); border-left: 1px solid var(--line); position: sticky; top: 0; }
        .sch-colhead small { display: block; font-weight: normal; color: var(--warn); }
        .sch-axis, .sch-col { position: relative; }
        .sch-col { border-left: 1px solid var(--line);
            background-image: linear-gradient(to bottom, var(--line) 1px, transparent 1px), linear-gradient(to bottom, rgba(127, 127, 127, .12) 1px, transparent 1px);
            background-size: 100% {{ 60 * \App\Filament\Schedule\DayView::MINUTE_PX }}px, 100% {{ 30 * \App\Filament\Schedule\DayView::MINUTE_PX }}px; }
        .sch-hour { position: absolute; right: 6px; transform: translateY(-50%); font-size: .75rem; color: var(--muted); }
        .sch-hour:first-child { transform: none; }
        .sch-shade { position: absolute; left: 0; right: 0; background: repeating-linear-gradient(135deg, var(--off), var(--off) 6px, transparent 6px, transparent 12px); background-color: var(--off); }
        .sch-shade.is-break { background: repeating-linear-gradient(135deg, var(--off), var(--off) 3px, transparent 3px, transparent 9px); background-color: transparent; }
        .sch-shade.is-time-off { background: repeating-linear-gradient(135deg, var(--time-off), var(--time-off) 6px, transparent 6px, transparent 12px); background-color: var(--time-off); }
        .sch-shade span { position: absolute; top: 4px; left: 8px; font-size: .75rem; color: var(--muted); }
        .sch-free { position: absolute; left: 0; right: 0; display: block; }
        .sch-free span { display: none; font-size: .75rem; padding: 2px 8px; color: var(--accent); }
        .sch-free:hover { background: var(--free); }
        .sch-free:hover span { display: block; }
        .sch-booking { position: absolute; left: 4px; right: 4px; z-index: 2; overflow: hidden; border-radius: 6px; padding: 3px 6px;
            background: var(--block); border: 1px solid var(--accent); border-left-width: 4px; font-size: .78rem; line-height: 1.25; color: inherit; text-decoration: none; }
        .sch-booking:hover { filter: brightness(.97); box-shadow: 0 1px 4px rgba(0, 0, 0, .15); }
        .sch-booking b { font-weight: 600; }
        .sch-booking .line { display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sch-booking .label { color: var(--muted); }
        .sch-booking.is-completed { background: var(--done); border-color: var(--done-line); }
        .sch-booking.is-no_show { background: var(--noshow); border-color: var(--noshow-line); border-style: dashed; }
        .sch-booking.is-no_show .client { text-decoration: line-through; }
        .sch-booking.is-past { opacity: .8; }
        .sch-booking.is-attention { border-color: var(--warn); outline: 2px solid var(--warn); outline-offset: -1px; }
        .sch-booking .mark { font-weight: 700; }
        .sch-buffer { position: absolute; left: 4px; right: 4px; z-index: 1; border-radius: 0 0 6px 6px;
            background: repeating-linear-gradient(45deg, transparent, transparent 3px, rgba(127, 127, 127, .25) 3px, rgba(127, 127, 127, .25) 5px); }
        .sch-now { position: absolute; left: 0; right: 0; z-index: 3; border-top: 2px solid #dc2626; pointer-events: none; }
        .sch-now span { position: absolute; left: 2px; top: -9px; background: #dc2626; color: #fff; font-size: .65rem; padding: 0 4px; border-radius: 4px; }
        .sch-legend { display: flex; flex-wrap: wrap; gap: 6px 18px; font-size: .8rem; color: var(--muted); }
        .sch-legend i { display: inline-block; width: 14px; height: 12px; vertical-align: -1px; margin-right: 4px; border-radius: 3px; border: 1px solid var(--accent); border-left-width: 3px; background: var(--block); }
        .sch-legend i.completed { background: var(--done); border-color: var(--done-line); }
        .sch-legend i.no_show { background: var(--noshow); border-color: var(--noshow-line); border-style: dashed; }
        .sch-legend i.attention { outline: 2px solid var(--warn); outline-offset: -1px; border-color: var(--warn); }
        .sch-legend i.buffer { border: 1px solid var(--line); background: repeating-linear-gradient(45deg, transparent, transparent 3px, rgba(127, 127, 127, .35) 3px, rgba(127, 127, 127, .35) 5px); }
        .sch-legend i.break { border: 1px solid var(--line); background: repeating-linear-gradient(135deg, #d1d5db, #d1d5db 2px, transparent 2px, transparent 6px); }
        .sch-legend i.off { border: 0; background: repeating-linear-gradient(135deg, #d1d5db, #d1d5db 3px, transparent 3px, transparent 6px); background-color: var(--off); }
        .sch-legend i.time-off { border: 0; background: repeating-linear-gradient(135deg, #f4b48e, #f4b48e 3px, transparent 3px, transparent 6px); }
        .sch-attention { display: grid; gap: 10px; }
        .sch-attention-row { display: flex; flex-wrap: wrap; gap: 6px 16px; align-items: center; padding-bottom: 10px; border-bottom: 1px solid var(--line); }
        .sch-attention-row:last-child { border-bottom: 0; padding-bottom: 0; }
        .sch-attention-row .what { flex: 1 1 320px; }
        .sch-attention-row .reason { color: var(--warn); font-weight: 600; }
        .sch-attention-row p { margin: 2px 0 0; font-size: .875rem; color: var(--muted); }
        .sch-attention-row .phone { color: inherit; font-weight: 600; }
    </style>

    <div class="sch" style="display: grid; gap: 1.25rem;">
        @if ($attention !== [])
            <x-filament::section>
                <x-slot name="heading">Needs attention ({{ count($attention) }})</x-slot>
                <div class="sch-attention">
                    @foreach ($attention as $item)
                        <div class="sch-attention-row" wire:key="attention-{{ $item['id'] }}">
                            <div class="what">
                                <div><span class="reason">⚠ {{ $item['reason'] }}</span> · {{ $item['when'] }} · {{ $item['what'] }} · {{ $item['client'] }}</div>
                                <p>{{ $item['explain'] }}</p>
                                @if ($item['phone'] !== null)
                                    <p>Phone: <span class="phone">{{ $item['phone'] }}</span></p>
                                @endif
                            </div>
                            <x-filament::button tag="a" :href="$item['url']" color="gray" size="sm">Open</x-filament::button>
                            <x-filament::button wire:click="markReviewed({{ $item['id'] }})" color="gray" size="sm">Mark as reviewed</x-filament::button>
                        </div>
                    @endforeach
                </div>
            </x-filament::section>
        @endif

        <div class="sch-bar">
            <h2>{{ $title }}</h2>
            <x-filament::button tag="a" :href="$previousUrl" color="gray" size="sm">‹ Previous day</x-filament::button>
            <x-filament::button tag="a" :href="$todayUrl" color="gray" size="sm">Today</x-filament::button>
            <x-filament::button tag="a" :href="$nextUrl" color="gray" size="sm">Next day ›</x-filament::button>
            <form method="get" action="{{ \App\Filament\Pages\Schedule::getUrl() }}">
                <input type="date" name="day" value="{{ $dateValue }}" aria-label="Go to a day">
                <x-filament::button type="submit" color="gray" size="sm">Go</x-filament::button>
            </form>
        </div>

        @if ($note !== null)
            <div class="sch-notice">{{ $note }}</div>
        @endif

        <div class="sch-note">{{ $zoneNote }} Click a free time to book it, or a booking to open it.</div>

        <div class="sch-scroll">
            <div class="sch-grid" style="--cols: {{ max(1, count($schedule['columns'])) }}">
                <div></div>
                @foreach ($schedule['columns'] as $column)
                    <div class="sch-colhead">
                        {{ $column['name'] }}
                        @if ($column['inactive'])
                            <small>Switched off</small>
                        @endif
                    </div>
                @endforeach

                <div class="sch-axis" style="height: {{ $schedule['height'] }}px">
                    @foreach ($schedule['hours'] as $hour)
                        <span class="sch-hour" style="top: {{ $hour['top'] }}px">{{ $hour['label'] }}</span>
                    @endforeach
                </div>

                @foreach ($schedule['columns'] as $column)
                    <div class="sch-col" style="height: {{ $schedule['height'] }}px" wire:key="column-{{ $column['id'] }}">
                        @foreach ($column['shades'] as $shade)
                            <div class="sch-shade is-{{ $shade['kind'] }}" style="top: {{ $shade['top'] }}px; height: {{ $shade['height'] }}px" title="{{ $shade['label'] }}">
                                @if ($shade['height'] >= 20)
                                    <span>{{ $shade['label'] }}</span>
                                @endif
                            </div>
                        @endforeach

                        @foreach ($column['free'] as $free)
                            <a class="sch-free" href="{{ $free['url'] }}" style="top: {{ $free['top'] }}px; height: {{ $free['height'] }}px" title="Book {{ $column['name'] }} at {{ $free['time'] }}"><span>+ {{ $free['time'] }}</span></a>
                        @endforeach

                        @foreach ($column['bookings'] as $booking)
                            @if ($booking['bufferHeight'] > 0)
                                <div class="sch-buffer" style="top: {{ $booking['top'] + $booking['height'] }}px; height: {{ $booking['bufferHeight'] }}px" title="Cleanup after the service: not bookable"></div>
                            @endif
                            <a href="{{ $booking['url'] }}"
                               class="sch-booking is-{{ $booking['status'] }} {{ $booking['attention'] ? 'is-attention' : '' }} {{ $booking['past'] ? 'is-past' : '' }}"
                               style="top: {{ $booking['top'] }}px; height: {{ $booking['height'] }}px"
                               title="{{ $booking['time'] }} · {{ $booking['service'] }} · {{ $booking['client'] }} · {{ $booking['label'] }}{{ $booking['byStudio'] ? ' · booked by the studio' : '' }}">
                                <span class="line">@if ($booking['mark'] !== '')<span class="mark">{{ $booking['mark'] }}</span> @endif<b>{{ $booking['time'] }}</b> {{ $booking['service'] }}</span>
                                <span class="line client">{{ $booking['client'] }}</span>
                                @if ($booking['height'] >= 70)
                                    <span class="line label">{{ $booking['label'] }}</span>
                                @endif
                            </a>
                        @endforeach
                    </div>
                @endforeach
            </div>

            @if ($schedule['nowTop'] !== null)
                <div style="position: relative; margin-left: 56px; margin-top: -{{ $schedule['height'] }}px; height: {{ $schedule['height'] }}px; pointer-events: none;">
                    <div class="sch-now" style="top: {{ $schedule['nowTop'] }}px"><span>Now</span></div>
                </div>
            @endif
        </div>

        <div class="sch-legend">
            <span><i></i>Booked</span>
            <span><i class="completed"></i>✓ Completed</span>
            <span><i class="no_show"></i>✕ No-show</span>
            <span><i class="attention"></i>⚠ Needs attention</span>
            <span><i class="buffer"></i>Cleanup after a service</span>
            <span><i class="break"></i>Break</span>
            <span><i class="off"></i>Not working</span>
            <span><i class="time-off"></i>Time off</span>
        </div>
    </div>
</x-filament-panels::page>
