<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->longText('submitted_files')->nullable();
            $table->text('submission_notes')->nullable();
        });
        Schema::table('submission_forensics', function (Blueprint $table) {
            $table->unsignedBigInteger('ai_characters')->default(0);
        });
        // Historical values in the patch counter were characters, not patches.
        DB::table('submission_forensics')->update([
            'ai_characters' => DB::raw('ai_patches_applied'),
            'ai_patches_applied' => 0,
        ]);
        DB::table('assignments')->where('mode', 'exam')->orWhere('is_locked', true)
            ->update(['is_locked' => true, 'allow_ai' => false, 'mode' => 'exam']);
        DB::table('submissions')->where('status', 'late')->whereNull('submitted_at')
            ->update(['status' => 'in_progress']);
    }

    public function down(): void
    {
        DB::table('submission_forensics')->update(['ai_patches_applied' => DB::raw('ai_characters')]);
        Schema::table('submission_forensics', fn (Blueprint $table) => $table->dropColumn('ai_characters'));
        Schema::table('submissions', fn (Blueprint $table) => $table->dropColumn(['submitted_files', 'submission_notes']));
    }
};
