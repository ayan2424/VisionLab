<?php

namespace Tests\Feature;

use App\Models\{AiPendingPatch, Assignment, Course, Submission, SubmissionForensic, User, Workspace};
use App\Services\{AiSandbox, AiService, CodeServerManager};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AssessmentIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Submission $draft;
    private Assignment $assignment;
    private User $teacher;
    private User $student;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/vl-'.bin2hex(random_bytes(12));
        mkdir($this->dir.'/src', 0700, true);
        $this->teacher = User::factory()->instructor()->create();
        $this->student = User::factory()->student()->create();
        $course = Course::factory()->create(['instructor_id' => $this->teacher->id]);
        $course->enrollments()->create(['student_id' => $this->student->id, 'status' => 'active']);
        $this->assignment = Assignment::factory()->create(['course_id' => $course->id, 'due_date' => now()->addDay()]);
        $keys = ['student_id' => $this->student->id, 'assignment_id' => $this->assignment->id];
        $this->draft = Submission::create($keys + ['code_snapshot' => 'starter', 'status' => 'in_progress']);
        $this->workspace = Workspace::factory()->create($keys + ['course_id' => $course->id, 'storage_path' => $this->dir]);
        $this->actingAs($this->student);
        $files = \Mockery::mock(CodeServerManager::class)->makePartial();
        $files->shouldReceive('isDockerAvailable')->andReturn(false);
        $this->app->instance(CodeServerManager::class, $files);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            File::deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

    public function test_search_uses_the_bound_workspace_and_skips_hidden_or_linked_files(): void
    {
        file_put_contents($this->dir.'/src/code.py', "first\nSecond line\n");
        file_put_contents($this->dir.'/.env', 'second secret');
        symlink($this->dir.'/.env', $this->dir.'/link');
        $this->assertSame([['file' => 'src/code.py', 'line' => 2, 'content' => 'Second line']],
            app(AiSandbox::class)->searchCodebase($this->workspace, 'second'));
    }

    public function test_route_only_submission_freezes_the_correct_files_and_has_one_receipt(): void
    {
        file_put_contents($this->dir.'/src/code.py', "print(42)\n");
        file_put_contents($this->dir.'/README.md', 'example');
        file_put_contents($this->dir.'/.env', 'excluded');
        $url = route('submissions.submit', $this->assignment);
        $this->post($url, [])->assertSessionHasNoErrors()->assertRedirect(route('assignments.show', $this->assignment));
        $this->assertNotNull($this->draft->refresh()->submitted_at);
        $this->assertSame('submitted', $this->draft->status);
        file_put_contents($this->dir.'/src/code.py', 'later');
        $this->post($url)->assertForbidden();
        $this->post(route('submissions.save', $this->assignment), ['code_snapshot' => 'later'])->assertForbidden();
        $this->actingAs($this->teacher)->get(route('submissions.show', $this->draft))
            ->assertInertia(fn (Assert $p) => $p->has('submission.submitted_files', 2)
                ->where('submission.submitted_files.0.content', 'example')
                ->where('submission.submitted_files.1.path', 'src/code.py')
                ->where('submission.submitted_files.1.content', "print(42)\n"));
        $this->get('/grading/queue')->assertInertia(fn (Assert $p) => $p->where('stats.pending', 1));
    }

    public function test_failed_capture_keeps_draft_and_rejects_client_substitution(): void
    {
        $url = route('submissions.submit', $this->assignment);
        $this->post($url)->assertSessionHasErrors('snapshot');
        $this->post($url, ['code_snapshot' => 'fake'])->assertSessionHasErrors('code_snapshot');
        $this->post($url, ['assignment_id' => 999])->assertSessionHasErrors('assignment_id');
        $this->assertNull($this->draft->refresh()->submitted_at);
        $this->assertSame('in_progress', $this->draft->status);
    }

    public function test_overdue_draft_is_not_gradable_until_it_is_actually_submitted(): void
    {
        $this->assignment->update(['due_date' => now()->subDay()]);
        $this->artisan('submissions:check-late')->assertSuccessful();
        $this->assertSame('in_progress', $this->draft->refresh()->status);
        $this->actingAs($this->teacher)->patch(route('submissions.grade', $this->draft), ['grade' => 5])->assertStatus(409);
        file_put_contents($this->dir.'/lab.txt', 'done');
        $this->actingAs($this->student)->post(route('submissions.submit', $this->assignment))->assertSessionHasNoErrors();
        $this->assertSame('late', $this->draft->refresh()->status);
    }

    public function test_regrading_late_work_applies_only_the_difference_in_normalized_xp(): void
    {
        $this->assignment->update(['max_points' => 20, 'due_date' => now()->subDay()]);
        $this->draft->update(['submitted_at' => now(), 'status' => 'late']);
        $before = $this->student->fresh()->xp;
        $this->actingAs($this->teacher);
        foreach ([[20,100], [20,100], [10,50], [0,0]] as [$grade,$xp]) {
            $this->patch(route('submissions.grade', $this->draft), compact('grade'))->assertRedirect();
            $this->assertEquals($before + $xp, $this->student->fresh()->xp);
        }
        $this->assertSame(3, $this->student->xpTransactions()->where('source_id', $this->draft->id)->count());
    }

    public function test_exam_persists_and_both_chat_and_pending_approvals_follow_it(): void
    {
        $data = ['title' => 'Exam', 'starter_language' => 'python', 'max_points' => 20, 'is_locked' => true];
        $this->actingAs($this->teacher)->post(route('assignments.store', $this->assignment->course), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assignments', ['title' => 'Exam', 'is_locked' => 1, 'allow_ai' => 0, 'mode' => 'exam']);
        $this->put(route('assignments.update', $this->assignment), $data)->assertSessionHasNoErrors();
        $this->assertFalse($this->assignment->refresh()->permitsAi());
        $patch = AiPendingPatch::create(['workspace_id' => $this->workspace->id, 'created_by' => $this->student->id,
            'status' => 'pending', 'file_path' => 'main.py', 'original_content' => '', 'patched_content' => 'text', 'diff' => '+text']);
        $this->actingAs($this->student)->withHeader('X-Workspace-Id', $this->workspace->id)
            ->postJson(route('api.ai.chat.completions'))->assertForbidden();
        $this->postJson(route('api.ai.patches.approve', $patch))->assertForbidden();
        $this->postJson(route('api.ai.patches.execute-plan'))->assertForbidden();
        $data['is_locked'] = false;
        $this->actingAs($this->teacher)->put(route('assignments.update', $this->assignment), $data)->assertSessionHasNoErrors();
        $this->assertTrue($this->assignment->refresh()->permitsAi());
    }

    public function test_paste_has_unknown_origin_and_only_counts_for_the_exact_open_attempt(): void
    {
        $this->travel(1)->minute();
        $second = Assignment::factory()->create(['course_id' => $this->assignment->course_id]);
        $other = Submission::create(['assignment_id' => $second->id, 'student_id' => $this->student->id, 'status' => 'in_progress']);
        $url = '/api/workspace/'.$this->workspace->slug.'/forensics/sync';
        $payload = ['humanKeystrokeDelta' => 0, 'aiInjectedCharDelta' => 0, 'pastedCharDelta' => 50];
        $this->postJson($url, $payload + ['submission_id' => $other->id])->assertJsonPath('status', 'ignored');
        $this->postJson($url, $payload)->assertJsonPath('forensics.confidence', 'unclassified')
            ->assertJsonPath('forensics.unknown_paste_characters', 50)->assertJsonMissingPath('forensics.ai_pct');
        $this->assertSame($this->draft->id, SubmissionForensic::sole()->submission_id);
        $this->draft->update(['status' => 'submitted', 'submitted_at' => now()]);
        $this->postJson($url, $payload)->assertJsonPath('status', 'ignored');
        $this->assertSame(50, SubmissionForensic::sole()->paste_char_total);
    }

    public function test_only_reviewed_tools_and_exact_revisions_can_write(): void
    {
        $tools = (new \ReflectionMethod(AiService::class, 'getToolDefinitions'))->invoke(app(AiService::class));
        $this->assertSame(['read_file', 'list_directory', 'search_codebase', 'propose_patch'], array_column($tools, 'name'));
        $sandbox = app(AiSandbox::class);
        $file = $this->dir.'/src/a.py';
        file_put_contents($file, 'original');
        $a = $sandbox->preparePatch($this->workspace, null, 'src/a.py', 'original', 'new');
        $b = $sandbox->preparePatch($this->workspace, null, 'src/a.py', 'original', 'different');
        $this->assertSame('original', file_get_contents($file));
        $this->postJson(route('api.ai.patches.approve', $a['patch_id']))->assertOk();
        $this->postJson(route('api.ai.patches.approve', $b['patch_id']))->assertStatus(409);
        $this->assertSame('new', file_get_contents($file));
        $this->assertDatabaseHas('ai_snapshots', ['content' => 'original']);
        $this->assertDatabaseHas('ai_pending_patches', ['id' => $a['patch_id'], 'reviewer_id' => $this->student->id]);
        $c = $sandbox->preparePatch($this->workspace, null, 'src/a.py', 'new', 'proposal');
        file_put_contents($file, 'student changed');
        $this->postJson(route('api.ai.patches.approve', $c['patch_id']))->assertStatus(409);
        $this->assertSame('student changed', file_get_contents($file));
    }

    public function test_new_files_are_exclusive_and_ambiguous_edits_are_rejected(): void
    {
        $sandbox = app(AiSandbox::class);
        $a = $sandbox->preparePatch($this->workspace, null, 'src/a.py', '', 'print(42)');
        $this->postJson(route('api.ai.patches.approve', $a['patch_id']))->assertOk();
        $this->assertSame('print(42)', file_get_contents($this->dir.'/src/a.py'));
        $b = $sandbox->preparePatch($this->workspace, null, 'src/b.py', '', 'proposed');
        file_put_contents($this->dir.'/src/b.py', 'twice twice');
        $this->postJson(route('api.ai.patches.approve', $b['patch_id']))->assertStatus(409);
        $this->assertArrayHasKey('error', $sandbox->preparePatch($this->workspace, null, 'src/b.py', 'twice', 'once'));
        $this->assertSame('twice twice', file_get_contents($this->dir.'/src/b.py'));
    }
}
