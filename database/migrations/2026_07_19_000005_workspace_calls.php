<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // The July 13 cleanup dropped both tables after their initial creation.
        if (!Schema::hasTable('recordings')) {
            (require __DIR__.'/2026_05_30_092249_create_recordings_table.php')->up();
        }
        if (!Schema::hasTable('recording_audit_logs')) {
            (require __DIR__.'/2026_05_30_092302_create_recording_audit_logs_table.php')->up();
        }
        Schema::create('workspace_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('starter_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('room')->unique();
            $table->timestamp('expires_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_calls');
    }
};
