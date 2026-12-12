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
        // Used only with TELEGRAM_DRIVER=fake: updates the simulator sent to the webhook.
        // The auto-increment ID is the update_id.
        Schema::create('simulated_updates', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('user_id')->index();
            $table->string('type', 32);
            $table->json('payload');
            // Microseconds, so the simulator can show the chat in the right order.
            $table->timestamp('created_at', 6);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('simulated_updates');
    }
};
