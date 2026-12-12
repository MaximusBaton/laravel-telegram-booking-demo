@extends('layouts.page')

@section('title', 'Home')

@section('style')
    .home { max-width: 680px; margin: 8vh auto 0; padding: 32px; }
    .home h1 { margin-top: 0; font-size: 26px; line-height: 1.3; }
    .home .links { display: flex; gap: 12px; flex-wrap: wrap; margin: 24px 0; }
    .home ul { padding-left: 20px; }
@endsection

@section('body')
    <div class="wrap">
        <div class="panel home">
            <h1>Telegram bot for booking services: clients pick a time, the studio sees every booking</h1>
            <p class="muted">
                A demo with a Laravel admin panel. The studio, its specialists and its clients are fictional.
            </p>
            <ul>
                <li>Clients book, move and cancel visits in the bot, and get reminders before them.</li>
                <li>The bot offers only free times: working hours, breaks, days off and other bookings are respected, and two people cannot take the same time.</li>
                <li>The studio gets a message in its Telegram chat about every booking a client makes, moves or cancels.</li>
            </ul>
            <div class="links">
                @if (Route::has('simulator.show'))
                    <a class="button" href="{{ route('simulator.show') }}">Simulator</a>
                @endif
                <a class="button secondary" href="{{ url('/admin') }}">Admin panel</a>
            </div>
            @if (Route::has('simulator.show'))
                <p class="muted">
                    The simulator plays Telegram inside this app, so you can try the bot without a Telegram account.
                </p>
            @endif
        </div>
    </div>
@endsection
