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
        // Only what booking needs: no phone numbers.
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            // Empty for clients the admin books by phone.
            $table->bigInteger('telegram_id')->nullable()->unique();
            $table->string('name');
            $table->string('username')->nullable();
            // False once Telegram refuses a message (the client blocked the bot).
            $table->boolean('can_message')->default(true);
            $table->timestamp('erased_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained();
            $table->foreignId('specialist_id')->constrained();
            $table->foreignId('service_id')->constrained();
            // Copied from the service: editing the service does not change bookings already made.
            $table->string('service_name');
            $table->unsignedSmallInteger('duration_minutes');
            $table->unsignedSmallInteger('buffer_minutes');
            $table->unsignedInteger('price_cents');
            // UTC. The specialist is busy from starts_at to blocked_until (ends_at plus the buffer).
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->dateTime('blocked_until');
            $table->string('status', 16);
            $table->string('source', 8);
            // One booking per confirmation, however many times it is pressed or delivered (B03).
            $table->string('request_key', 64)->nullable()->unique();
            // Why the admin should look at this booking; empty when all is well.
            $table->string('attention', 32)->nullable();
            $table->timestamp('client_confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['specialist_id', 'starts_at']);
            $table->index(['client_id', 'starts_at']);
            $table->index(['status', 'starts_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bookings');
        Schema::dropIfExists('clients');
    }
};
