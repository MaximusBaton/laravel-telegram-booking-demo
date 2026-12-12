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
        // Bot API calls made with TELEGRAM_DRIVER=fake; the simulator reads them.
        Schema::create('fake_bot_calls', function (Blueprint $table) {
            $table->id();
            $table->string('method', 64);
            $table->json('params');
            $table->timestamp('created_at', 6);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fake_bot_calls');
    }
};
