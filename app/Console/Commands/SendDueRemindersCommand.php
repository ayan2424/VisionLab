<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

class SendDueRemindersCommand extends Command
{
    protected $signature = 'visionlab:due-reminders';

    protected $description = 'Run the shared, deduplicated deadline reminder command';

    public function handle(): int
    {
        return $this->call('assignments:due-reminders');
    }
}
