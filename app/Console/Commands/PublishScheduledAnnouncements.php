<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Announcement;
use App\Http\Controllers\Resorts\People\AnnouncementController;
use Carbon\Carbon;


class PublishScheduledAnnouncements extends Command
{
    protected $signature = 'announcements:publish-scheduled';
    protected $description = 'Publish scheduled announcements whose date has come, and notify the employee';

    public function handle()
    {
        $announcements = Announcement::where('status', 'Scheduled')
            ->where('published_date', '<=', Carbon::now())
            ->where('archived', false)
            ->get();

        foreach ($announcements as $announcement) {
            $announcement->status = 'Published';
            $announcement->save();
            AnnouncementController::notifyPublished($announcement);   // used to publish silently

            $this->info("Published: Announcement ID {$announcement->id}");
        }

        return Command::SUCCESS;
    }
}
