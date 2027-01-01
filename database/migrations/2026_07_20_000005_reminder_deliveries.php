<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_preferences', fn (Blueprint $table) => $table->string('timezone')->nullable());
        Schema::create('reminder_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assignment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('deadline');
            $table->string('channel', 12);
            $table->string('state', 24);
            $table->timestamps();
            $table->unique(['assignment_id', 'user_id', 'deadline', 'channel'], 'one_deadline_reminder');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_deliveries');
        Schema::table('notification_preferences', fn (Blueprint $table) => $table->dropColumn('timezone'));
    }
};
