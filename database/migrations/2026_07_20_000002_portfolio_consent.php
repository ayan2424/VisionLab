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
            $table->uuid('portfolio_key')->nullable()->unique();
            $table->json('portfolio_projects')->nullable();
            $table->boolean('portfolio_activity')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['portfolio_key']);
            $table->dropColumn(['portfolio_key', 'portfolio_projects', 'portfolio_activity']);
        });
    }
};
