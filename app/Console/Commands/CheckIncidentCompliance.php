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
        
        $employees= array();
        // Deadline per resort from compliance.ministry_notify_hours (default 48).
        $hoursFor = fn ($resortId) => (int) \App\Services\Policy\PolicyResolver::get('compliance.ministry_notify_hours', null, null, (int) $resortId);
        $incidents = incidents::with(['Investigation','victim.resortAdmin','victim.position','victim.department'])->where('priority', 'high')
                            ->where('severity', 'Severe')
                            ->whereHas( 'Investigation', function ($query) {
                                 $query->where('Ministry_notified','No');
                            })
                            ->get()
                            ->filter(fn ($incident) => Carbon::parse($incident->getRawOriginal('created_at'))->lte(Carbon::now()->subHours($hoursFor($incident->resort_id))))
                            ->map(function ($incident) use(&$employees, $hoursFor) 
                            {
                                $ministryHours = $hoursFor($incident->resort_id);
                                $incident->Fullname = $incident->victim->resortAdmin->first_name . ' ' . $incident->victim->resortAdmin->last_name;
                                $incident->poistion = $incident->victim->position->position_title;
                                $incident->department = $incident->victim->department->name;
                               


                                   $employees[] = [
                                                    'resort_id' =>$incident->resort_id,
                                                    'employee_id' => $incident->victims,
                                                    'module_name' => 'Incident Compliance',
                                                    'compliance_breached_name' => 'Ministry is not Notified yet',
                                                    'description' => "High severity incident for {$incident->Fullname} was created more than {$ministryHours} hours ago and ministry has not been notified yet.",
                                                    'reported_on' => Carbon::now(),
                                                    'status' => 'Breached'
                                                ];
                                return $incident;
                            });

        // Ministry notified since (or the incident no longer qualifies): close the open breach.
        Compliance::resolveMissing('Ministry is not Notified yet', array_map(fn ($r) => $r['resort_id'] . '|' . $r['employee_id'], $employees));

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
                $hrIds = Common::getResortHrEmployeeIds($row['resort_id']);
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
