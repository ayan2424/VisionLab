<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * SubmissionForensic — VisionGuard data for human vs AI contribution tracking.
 * Counters are observations, not proof of authorship.
 */
class SubmissionForensic extends Model
{
    protected $hidden = ['human_pct', 'ai_pct', 'confidence'];
    protected $fillable = [
        'submission_id', 'workspace_id', 'human_keystrokes',
        'ai_patches_applied', 'pasted_count', 'imported_count',
        'human_pct', 'ai_pct', 'confidence', 'last_synced_at',
        'paste_event_count', 'paste_char_total', 'focus_loss_count',
        'total_idle_seconds', 'keystroke_count', 'flagged', 'flag_reason',
    ];

    protected function casts(): array
    {
        return [
            'ai_characters' => 'integer',
            'human_keystrokes'  => 'integer',
            'ai_patches_applied' => 'integer',
            'pasted_count'      => 'integer',
            'imported_count'    => 'integer',
            'human_pct'         => 'decimal:2',
            'ai_pct'            => 'decimal:2',
            'last_synced_at'    => 'datetime',
            'paste_event_count' => 'integer',
            'paste_char_total'  => 'integer',
            'focus_loss_count'  => 'integer',
            'total_idle_seconds'=> 'integer',
            'keystroke_count'   => 'integer',
            'flagged'           => 'boolean',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function recalculate(): void
    {
        // Legacy columns are non-nullable. Never combine keystrokes with character counts.
        $this->human_pct = $this->ai_pct = 0;
        $this->confidence = 'low';
        $this->last_synced_at = now();
        $this->save();
    }
}
