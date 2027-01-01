<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\CourseInvitation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class CourseInvite extends Notification
{
    public function __construct(private CourseInvitation $invite) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Course invitation from VisionLab')
            ->line('You are invited to join '.$this->invite->course->title.'.')
            ->line('This invitation expires on '.$this->invite->expires_at->format('M j, Y H:i T').'.')
            ->action('Review invitation', $this->invite->setupUrl())
            ->line('You can ignore this email if you do not want to join.');
    }
}
