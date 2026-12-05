<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\TrainingSchedule;
use Carbon\Carbon;


class UpdateLearningStatus extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'training:update-status';
    protected $description = 'Update training statuses based on dates';

    /**
     * The console command description.
     *
     * @var string
     */
    

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $today = Carbon::today()->toDateString();

        // Was LearningRequest (never imported, so this crashed every night, and its statuses are
        // Pending/Approved/Denied/On Hold anyway): trainings never moved past 'Scheduled', so the feedback
        // and evaluation screens, which list Completed trainings, stayed empty. Catches up on missed days too.
        $ongoing = TrainingSchedule::where('status', 'Scheduled')
            ->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)
            ->update(['status' => 'Ongoing']);

        $completed = TrainingSchedule::whereIn('status', ['Scheduled', 'Ongoing'])
            ->whereDate('end_date', '<', $today)
            ->update(['status' => 'Completed']);

        $this->info("Training statuses updated: {$ongoing} ongoing, {$completed} completed.");
        return self::SUCCESS;
    }
}
