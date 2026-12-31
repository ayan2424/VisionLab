<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('chat_messages')) {
            (require __DIR__.'/2026_06_18_121216_create_chat_messages_table.php')->up();
        }
    }

    public function down(): void
    {
        // Preserve message history across portal rollbacks.
    }
};
