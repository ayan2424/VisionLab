<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('library_books')->whereColumn('available_copies', '>', 'total_copies')
            ->orWhere('available_copies', '<', 0)->orWhere('total_copies', '<', 1)->exists()) {
            throw new RuntimeException('Reconcile invalid library stock before adding the inventory constraint.');
        }
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE library_books ADD CONSTRAINT book_inventory CHECK (total_copies >= 1 AND available_copies BETWEEN 0 AND total_copies)');
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['insert', 'update'] as $operation) {
                DB::statement("CREATE TRIGGER book_inventory_$operation BEFORE $operation ON library_books
                    WHEN NEW.total_copies < 1 OR NEW.available_copies NOT BETWEEN 0 AND NEW.total_copies
                    BEGIN SELECT RAISE(ABORT, 'Invalid inventory'); END");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE library_books DROP CHECK book_inventory');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS book_inventory_insert');
            DB::statement('DROP TRIGGER IF EXISTS book_inventory_update');
        }
    }
};
