<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE workspaces MODIFY status ENUM('pending','starting','running','stopped','error','archived') NOT NULL DEFAULT 'pending'");
        }
        Schema::table('workspaces', function (Blueprint $table) {
            $table->timestamp('session_started_at')->nullable();
            $table->timestamp('rebuild_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::table('workspaces')->whereIn('status', ['starting', 'archived'])->update(['status' => 'stopped']);
            DB::statement("ALTER TABLE workspaces MODIFY status ENUM('pending','running','stopped','error') NOT NULL DEFAULT 'pending'");
        }
        Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn(['session_started_at', 'rebuild_requested_at']));
    }
};
