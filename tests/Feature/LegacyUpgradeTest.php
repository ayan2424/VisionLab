<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LegacyUpgradeTest extends TestCase
{
    use RefreshDatabase;

    public function test_upgrade_and_rollback_preserve_existing_recordings_and_messages(): void
    {
        $user = User::factory()->create();
        $lab = Workspace::factory()->create(['student_id' => $user->id]);
        DB::table('chat_messages')->insert(['user_id' => $user->id, 'workspace_id' => $lab->id, 'message' => 'Before upgrade']);
        DB::table('recordings')->insert(['user_id' => $user->id, 'room_slug' => 'before', 'storage_path' => 'private/example.mp4']);
        $migration = require database_path('migrations/2026_07_13_000000_remove_incomplete_features_tables.php');
        $migration->up();
        $migration->down();
        $this->assertDatabaseHas('recordings', ['user_id' => $user->id, 'storage_path' => 'private/example.mp4']);
        $this->assertDatabaseHas('chat_messages', ['workspace_id' => $lab->id, 'message' => 'Before upgrade']);
    }
}
