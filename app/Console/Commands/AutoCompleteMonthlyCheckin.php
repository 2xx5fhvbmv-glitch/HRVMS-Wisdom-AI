<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\MonthlyCheckingModel;
use Carbon\Carbon;

class AutoCompleteMonthlyCheckin extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'monthly-check-in:update-status';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update monthly-check-in status based on dates';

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
        // Rule 8: an approved check-in becomes Conducted once its end time has
        // passed, on any past day. date_discussion is a DATE column and
        // end_time free text ("18:00" / "6:00 PM"), so compare real datetimes.
        $now = Carbon::now();
        $count = 0;
        MonthlyCheckingModel::whereDate('date_discussion', '<=', $now->toDateString())
            ->where('approval_status', 'approved')
            ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Pending', 'Confirm']))
            ->get(['id', 'date_discussion', 'end_time'])
            ->each(function ($c) use ($now, &$count) {
                if (trim((string) $c->end_time) === '') return;
                try {
                    $end = Carbon::parse(Carbon::parse($c->date_discussion)->format('Y-m-d') . ' ' . trim((string) $c->end_time));
                } catch (\Throwable $e) {
                    return;
                }
                if ($end->lte($now)) {
                    $count += MonthlyCheckingModel::where('id', $c->id)->update(['status' => 'Conducted']);
                }
            });

        $this->info("Monthly Check-In status updated ({$count} marked Conducted).");
    }
}
