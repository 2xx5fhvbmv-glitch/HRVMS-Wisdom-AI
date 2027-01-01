<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\IncidentsInvestigation;
use Carbon\Carbon;
use App\Models\Employee;
use Auth;
use App\Events\ResortNotificationEvent;
use App\Models\Compliance;
use App\Helpers\Common;
use App\Models\Incidents;
class CheckIncidentCompliance extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'CheckHourly:IncidentCompliance';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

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
        // QA 18-H5/M8 (rule 9): one row per qualifying incident, all victims
        // named, clock from the report, a bad incident skipped not fatal.
        $employees = Incidents::ministryBreachRows();

        // Ministry notified since (or the incident no longer qualifies): close
        // the open warning. Keyed on the per-incident description so two
        // incidents for the same person are tracked separately.
        $stillOpen = array_column($employees, 'description');
        Compliance::where('compliance_breached_name', Incidents::MINISTRY_BREACH)
            ->where('Dismissal_status', 'Pending')
            ->get()
            ->each(function (Compliance $row) use ($stillOpen) {
                if (!in_array($row->description, $stillOpen, true)) {
                    $row->status = 'Resolved';
                    $row->Dismissal_status = 'Resolved';
                    $row->save();
                }
            });

        // Cron runs daily: skip breaches already recorded (any status, so a
        // dismissed one doesn't come back) and notify HR only for new ones.
        $created = 0;
        foreach ($employees as $row) {
            $exists = Compliance::where('resort_id', $row['resort_id'])
                ->where('employee_id', $row['employee_id'])
                ->where('module_name', $row['module_name'])
                ->where('description', $row['description'])
                ->exists();
            if ($exists) {
                continue;
            }
            $c = Compliance::create($row);
            $created++;

            try {
                // Rule 9: HR and the GM are told when the warning is raised.
                $hrIds = array_values(array_unique(array_merge(
                    Common::getResortHrEmployeeIds($row['resort_id']),
                    Common::getResortGmEmployeeIds($row['resort_id'])
                )));
                Common::notifyEmployees(
                    $row['resort_id'],
                    $hrIds,
                    'Incident Compliance Breached',
                    $row['description'],
                    'Incident'
                );
                Compliance::logReminder($c->id, $c->resort_id, (array) $hrIds);
            } catch (\Throwable $e) {
                \Log::warning('Incident compliance notification failed: ' . $e->getMessage());
            }
        }

        $this->info('High severity incident compliance breached for ' . $created . ' new incident(s).');
    }
}
