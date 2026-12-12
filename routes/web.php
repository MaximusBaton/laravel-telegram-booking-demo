<?php

use App\Http\Controllers\SimulatorController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'home')->name('home');

// The simulator exists only with the fake driver: with a real bot these routes are not registered.
if (config('telegram.driver') === 'fake') {
    Route::prefix('simulator')->name('simulator.')->controller(SimulatorController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::get('state', 'state')->name('state');
        Route::post('message', 'message')->name('message');
        Route::post('press', 'press')->name('press');
        Route::post('try-annas-time', 'tryAnnasTime')->name('try-annas-time');
        Route::post('remind', 'remind')->name('remind');
        Route::post('reset', 'reset')->name('reset');
    });
}
