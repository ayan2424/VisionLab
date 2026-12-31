<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class CheckLateSubs extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'submissions:check-late';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Identify overdue drafts without publishing them to the grading queue';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $count = \App\Models\Submission::where('status', 'in_progress')
            ->whereHas('assignment', function ($query) {
                $query->whereNotNull('due_date')
                      ->where('due_date', '<', now());
            })
            ->whereNull('submitted_at')->count();

        $this->info("Found {$count} overdue drafts.");
    }
}
