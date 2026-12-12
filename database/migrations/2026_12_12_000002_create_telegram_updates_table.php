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
        Schema::create('telegram_updates', function (Blueprint $table) {
            $table->id();
            // Unique: an update delivered twice is stored and processed once (B03).
            $table->bigInteger('update_id')->unique();
            $table->string('type', 32)->nullable();
            // The sender, to erase a person's updates with their personal data.
            $table->bigInteger('from_id')->nullable()->index();
            $table->json('payload');
            $table->string('status', 16);
            $table->text('error')->nullable();
            $table->timestamp('processed_at')->nullable()->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('telegram_updates');
    }
};
