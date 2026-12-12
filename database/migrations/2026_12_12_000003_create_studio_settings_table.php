<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // One row: the studio and its booking rules. Defaults are in the StudioSettings model.
        Schema::create('studio_settings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('address');
            // Working hours are in this time zone; bookings are stored in UTC.
            $table->string('timezone', 64);
            $table->char('currency', 3);
            // Rules for clients booking in the bot. The admin panel is not bound by them.
            $table->unsignedInteger('min_notice_minutes');
            $table->unsignedSmallInteger('max_days_ahead');
            $table->unsignedSmallInteger('bot_slot_step_minutes');
            $table->unsignedTinyInteger('max_future_bookings');
            $table->unsignedInteger('change_deadline_minutes');
            // The studio's Telegram chat for notifications about new, moved and cancelled bookings.
            $table->bigInteger('notification_chat_id')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('studio_settings');
    }
};
