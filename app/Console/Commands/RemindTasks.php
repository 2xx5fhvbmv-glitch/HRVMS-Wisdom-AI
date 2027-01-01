<?php

namespace App\Console\Commands;

use App\Services\TaskService;
use Illuminate\Console\Command;

/** F6: day-before reminders to assignees, one overdue alert to the creator of a high / urgent task. */
class RemindTasks extends Command
{
    protected $signature = 'tasks:remind';
    protected $description = 'Remind task assignees the day before the due date and alert creators of overdue high/urgent tasks';

    public function handle(): int
    {
        $sent = TaskService::remind();
        $this->info("Reminders: {$sent['reminders']}, overdue alerts: {$sent['escalations']}");
        return self::SUCCESS;
    }
}
