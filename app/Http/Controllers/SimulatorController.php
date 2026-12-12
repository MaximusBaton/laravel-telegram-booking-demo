<?php

namespace App\Http\Controllers;

use App\Booking\Reminders;
use App\Models\Booking;
use App\Models\StudioSettings;
use App\Simulator\Personas;
use App\Simulator\SimulatedTelegram;
use App\Simulator\SimulatorException;
use App\Simulator\SimulatorReset;
use App\Simulator\SimulatorState;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Only registered with TELEGRAM_DRIVER=fake.
 */
final class SimulatorController
{
    public function __construct(private readonly SimulatedTelegram $telegram) {}

    public function show(): View
    {
        return view('simulator', [
            'personas' => Personas::ALL,
            'botUsername' => config('telegram.bot_username'),
            'studio' => StudioSettings::current()->name,
        ]);
    }

    public function state(Request $request, SimulatorState $state): JsonResponse
    {
        return response()->json($state->for($this->persona($request)));
    }

    public function message(Request $request): JsonResponse
    {
        $text = $request->validate(['text' => ['required', 'string', 'max:4096']])['text'];

        return $this->act(fn () => $this->telegram->sendMessage($this->persona($request), trim($text)));
    }

    public function press(Request $request): JsonResponse
    {
        $input = $request->validate([
            'message_id' => ['required', 'integer', 'min:1'],
            'data' => ['required', 'string', 'max:64'],
        ]);

        return $this->act(fn () => $this->telegram->press($this->persona($request), (int) $input['message_id'], (string) $input['data']));
    }

    public function tryAnnasTime(Request $request): JsonResponse
    {
        return $this->act(fn () => $this->telegram->tryAnnasTime($this->persona($request)));
    }

    /**
     * Sends the day-before reminder now instead of waiting for it.
     */
    public function remind(Request $request, Reminders $reminders): JsonResponse
    {
        $bookingId = $request->validate(['booking_id' => ['required', 'integer']])['booking_id'];
        $persona = Personas::get($this->persona($request));

        return $this->act(function () use ($bookingId, $persona, $reminders) {
            $booking = Booking::query()
                ->upcoming()
                ->whereHas('client', fn ($query) => $query->where('telegram_id', $persona['id']))
                ->whereKey($bookingId)
                ->first();

            if ($booking === null) {
                throw new SimulatorException('This booking is not upcoming any more.');
            }

            $reminders->sendNow($booking);
        });
    }

    public function reset(SimulatorReset $reset): JsonResponse
    {
        $reset->run();

        return response()->json(['ok' => true]);
    }

    private function persona(Request $request): string
    {
        return (string) $request->validate(['persona' => ['required', Rule::in(array_keys(Personas::ALL))]])['persona'];
    }

    private function act(Closure $action): JsonResponse
    {
        try {
            $action();
        } catch (SimulatorException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }
}
