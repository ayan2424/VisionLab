<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

class CourseInvitation extends Model
{
    protected $fillable = ['course_id', 'email'];

    protected $hidden = ['revision'];

    protected $casts = ['expires_at' => 'datetime'];

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function setupUrl(): string
    {
        return URL::temporarySignedRoute('invitation.setup', $this->expires_at, [
            'invitation' => $this->id, 'revision' => $this->revision,
        ]);
    }

    public function pending(): bool
    {
        return $this->state === 'pending' && $this->expires_at->isFuture();
    }
}
