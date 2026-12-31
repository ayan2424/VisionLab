<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Carbon\Carbon;

class Assignment extends Model
{
    use HasFactory;
    protected $fillable = [
        'course_id', 'grade_item_id', 'title', 'description', 'max_points',
        'due_date', 'time_limit_minutes', 'starter_code', 'starter_language', 'auto_workspace',
        'mode', 'allow_ai', 'template_id', 'is_locked',
    ];

    protected $casts = [
        'due_date'           => 'datetime',
        'auto_workspace'     => 'boolean',
        'max_points'         => 'integer',
        'allow_ai'           => 'boolean',
        'is_locked'          => 'boolean',
        'time_limit_minutes' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $assignment) {
            if ($assignment->isDirty('is_locked') && !$assignment->is_locked && $assignment->getOriginal('is_locked')) {
                $assignment->mode = 'learning';
                $assignment->allow_ai = true;
            } elseif ($assignment->is_locked || $assignment->mode === 'exam') {
                $assignment->is_locked = true;
                $assignment->mode = 'exam';
                $assignment->allow_ai = false;
            }
        });
    }

    public function permitsAi(): bool
    {
        return !$this->is_locked && $this->mode !== 'exam' && $this->allow_ai;
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(WorkspaceTemplate::class, 'template_id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }

    public function submissionFor(User $user): ?Submission
    {
        return $this->submissions()->where('student_id', $user->id)->first();
    }

    public function isOverdue(): bool
    {
        return $this->due_date && $this->due_date->isPast();
    }

    public function isPastDue(): bool
    {
        if (!$this->due_date) return false;
        return Carbon::now()->gt($this->due_date);
    }

    public function gradeItem(): BelongsTo
    {
        return $this->belongsTo(GradeItem::class);
    }

    public function rubric(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Rubric::class);
    }

    public function getDueSoonAttribute(): bool
    {
        if (!$this->due_date) return false;
        return $this->due_date->isFuture() && $this->due_date->diffInHours(now()) <= 48;
    }

    public function getTimeRemainingAttribute(): string
    {
        if (!$this->due_date) return 'No due date';
        if ($this->due_date->isPast()) return 'Past due';
        return $this->due_date->diffForHumans(['parts' => 2]);
    }

    public function getPendingSubmissionsCountAttribute(): int
    {
        return $this->submissions()->where('status', 'submitted')->count();
    }
}
