<?php

namespace App\Console\Commands;

use App\Helpers\Common;
use App\Models\Employee;
use App\Models\SOSHistoryModel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * SOS rule 2 (audit H2): an alert no approver has acted on within the organization's delay
 * (resort_site_settings.sos_escalation_minutes, default 2) also goes to every Security staff member
 * and the HR head, with the siren. Security staff can see and acknowledge; the HR head can approve
 * from then on (SOSController::handleSOSActionWithTeam checks escalated_at). Runs every minute;
 * escalated_at makes each alert escalate once.
 */
class EscalateSosAlerts extends Command
{
    protected $signature = 'sos:escalate';
    protected $description = 'Alert Security staff and the HR head about SOS alerts no approver has answered in time';

    public function handle(): int
    {
        $pending = SOSHistoryModel::whereIn('status', ['Pending', 'Drill-Active', 'Real-Active'])
            ->whereNull('sos_approved_by')
            ->whereNull('escalated_at')
            ->where('created_at', '<=', now()->subMinute())
            ->where('created_at', '>=', now()->subDay()) // never wake people for stale, forgotten rows
            ->get();

        $delays = DB::table('resort_site_settings')->whereIn('resort_id', $pending->pluck('resort_id')->unique())
            ->pluck('sos_escalation_minutes', 'resort_id');

        foreach ($pending as $sos) {
            $delay = (int) ($delays[$sos->resort_id] ?? 0) ?: 2;
            if ($sos->created_at->gt(now()->subMinutes($delay))) {
                continue;
            }
            // Claim it first so two overlapping runs never alert twice.
            if (!SOSHistoryModel::where('id', $sos->id)->whereNull('escalated_at')->update(['escalated_at' => now()])) {
                continue;
            }

            try {
                $ids = array_values(array_diff(
                    array_unique(array_merge(Common::getResortSecurityEmployeeIds($sos->resort_id), Common::sosHrHeadIds($sos->resort_id))),
                    [(int) $sos->emp_initiated_by]
                ));
                if (!$ids) {
                    continue;
                }
                $type = DB::table('sos_emergency_types')->where('id', $sos->emergency_id)->value('name') ?: 'Emergency';
                $title = 'SOS Alert - no response';
                $body = "An SOS ({$type}" . ($sos->location ? ", {$sos->location}" : '') . ") has not been answered by an approver for {$delay} minutes. Please respond.";
                $tokens = Employee::where('resort_id', $sos->resort_id)->whereIn('id', $ids)->pluck('device_token')->filter()->values()->all();
                Common::sendPushNotificationForMobile($tokens, $title, $body, 'SOS', 'Pending', 'siren_sound', 'custom_sound_channel', NULL);
                Common::sendMobileNotification($sos->resort_id, 2, null, null, $title, $body, 'SOS', $ids, $sos->id, false, 'sos-alert-security-manager');
            } catch (\Throwable $e) {
                \Log::warning("sos:escalate failed for SOS #{$sos->id}: " . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
