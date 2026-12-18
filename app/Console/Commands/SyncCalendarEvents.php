<?php

namespace App\Console\Commands;

use App\Services\Calendar\CalendarSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Refresh the stored calendar events (calendar_events) of every active resort: 7 days back to --days ahead. */
class SyncCalendarEvents extends Command
{
    protected $signature = 'calendar:sync {--resort= : Only this resort id} {--days=60 : Days ahead}';
    protected $description = 'Store leave, holidays, shifts, maintenance and org events for the web calendar';

    public function handle(): int
    {
        $from = now()->subDays(7)->startOfDay();
        $to = now()->addDays(max(1, (int) $this->option('days')))->startOfDay();
        $ids = DB::table('resorts')->where('status', 'active')->whereNull('deleted_at')
            ->when($this->option('resort'), fn ($q, $id) => $q->where('id', (int) $id))->pluck('id');
        foreach ($ids as $id) {
            try {
                $this->info("Resort {$id}: " . CalendarSync::syncResort((int) $id, $from, $to) . ' events.');
            } catch (\Throwable $e) {
                report($e);
                $this->error("Resort {$id}: " . $e->getMessage());
            }
        }
        return self::SUCCESS;
    }
}
