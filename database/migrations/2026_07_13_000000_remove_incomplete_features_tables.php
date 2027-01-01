<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

// Keep this migration ID for installations that already recorded it. The
// original cleanup destroyed user content. Preserve legacy tables in place
// on upgrades, including their keys, references and original ownership.
return new class extends Migration
{
    public function up(): void
    {
        // The later calls and messages migrations create only missing tables.
    }

    public function down(): void
    {
        // Rolling back the application must also preserve existing data.
    }
};
