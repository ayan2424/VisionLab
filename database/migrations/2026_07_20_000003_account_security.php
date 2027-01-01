<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('mfa_secret')->nullable();
            $table->unsignedBigInteger('mfa_last_step')->nullable();
            $table->string('mfa_recovery')->nullable();
            $table->unsignedBigInteger('session_version')->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('users')->whereNotNull('mfa_secret')->exists()) {
            throw new RuntimeException('Remove authenticator enrollments before rolling back account security.');
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['mfa_secret', 'mfa_last_step', 'mfa_recovery', 'session_version']));
    }
};
