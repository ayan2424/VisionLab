<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;
use NotificationChannels\WebPush\WebPushChannel;

class AssignmentGradedNotification extends Notification
{
    use Queueable;

    public $assignmentTitle;
    public $courseName;
    public $grade;

    public function __construct($assignmentTitle, $courseName, $grade, public int $maxPoints = 100, public ?int $submissionId = null)
    {
        $this->assignmentTitle = $assignmentTitle;
        $this->courseName = $courseName;
        $this->grade = $grade;
    }

    public function via($notifiable)
    {
        return config('webpush.vapid.private_key') ? ['database', WebPushChannel::class] : ['database'];
    }

    public function toWebPush($notifiable, $notification)
    {
        $body = "Your assignment '{$this->assignmentTitle}' in {$this->courseName} has been graded: {$this->grade}/{$this->maxPoints}.";
        
        return (new WebPushMessage)
            ->title('Assignment Graded')
            ->icon('/icon-192.png')
            ->body($body)
            ->action('View Grade', 'view_grade')
            ->data(['url' => $this->submissionId ? '/submissions/'.$this->submissionId : '/dashboard']);
    }

    public function toArray($notifiable)
    {
        return [
            'assignment' => $this->assignmentTitle,
            'course' => $this->courseName,
            'grade' => $this->grade,
            'max_points' => $this->maxPoints,
            'submission_id' => $this->submissionId,
        ];
    }
}
