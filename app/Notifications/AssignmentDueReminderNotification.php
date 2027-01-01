<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Assignment;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

class AssignmentDueReminderNotification extends Notification
{
    public function __construct(private Assignment $assignment, private string $channel = 'mail') {}

    public function via(object $notifiable): array
    {
        return [$this->channel === 'push' ? WebPushChannel::class : 'mail'];
    }

    private function message(object $notifiable): string
    {
        $date = $this->assignment->due_date->copy()->setTimezone($notifiable->notificationPreference?->timezone ?? config('app.timezone'));

        return $this->assignment->title.' is due '.$date->format('D, M j, Y H:i T').'.';
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Assignment due soon')
            ->line($this->message($notifiable))
            ->action('Open assignment', route('assignments.show', $this->assignment));
    }

    public function toWebPush(object $notifiable): WebPushMessage
    {
        return (new WebPushMessage)->title('Assignment due soon')->body($this->message($notifiable))
            ->data(['url' => route('assignments.show', $this->assignment, false)]);
    }
}
