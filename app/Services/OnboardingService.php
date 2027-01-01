<?php

namespace App\Services;

use App\Helpers\Common;
use App\Models\AssingAccommodation;
use App\Models\Employee;
use App\Models\EmployeeItineraries;
use App\Services\Policy\PolicyResolver;
use Illuminate\Support\Facades\DB;

/**
 * W4 onboarding tracks. The track comes from residency (Common::isLocal; unknown residency stays on the expat track,
 * which is what every hire got before). Local hires skip the flight ticket, entry pass and do's & don'ts.
 * A readiness check (onboarding.readiness_checks: bed, pickup, documents) gates the first release of login
 * credentials for a hire who has an onboarding itinerary; each missing item becomes an HR task.
 */
class OnboardingService
{
    /** Onboarding steps a local hire does not go through. */
    public const LOCAL_SKIPS = ['flight_ticket', 'entry_pass', 'dos_donts'];

    private const LABELS = [
        'bed' => 'Bed assigned', 'pickup' => 'Pickup arranged', 'documents' => 'Required documents',
        'passport' => 'Passport number', 'entry_pass' => 'Entry pass', 'flight_ticket' => 'Flight ticket',
    ];

    public static function track($employee): string
    {
        return Common::isLocal($employee) ? 'local' : 'expat';
    }

    public static function skippedSteps($employee): array
    {
        return self::track($employee) === 'local' ? self::LOCAL_SKIPS : [];
    }

    public static function itinerary(Employee $employee): ?EmployeeItineraries
    {
        return EmployeeItineraries::where('resort_id', $employee->resort_id)->where('employee_id', $employee->id)->orderByDesc('id')->first();
    }

    /**
     * ['track', 'ready', 'checks' => [[key, label, ok, detail]]]. Deterministic, no AI.
     */
    public static function readiness(Employee $employee, ?EmployeeItineraries $itinerary = null): array
    {
        $itinerary ??= self::itinerary($employee);
        $track = self::track($employee);
        $checks = [];
        foreach ((array) PolicyResolver::get('onboarding.readiness_checks', $employee) as $key) {
            if ($key === 'bed') {
                $ok = AssingAccommodation::where('emp_id', $employee->id)->exists();
                $checks[] = ['key' => 'bed', 'label' => self::LABELS['bed'], 'ok' => $ok, 'detail' => $ok ? '' : 'No bed assigned in Accommodation.'];
            } elseif ($key === 'pickup') {
                $ok = $itinerary && $itinerary->pickup_employee_id && $itinerary->pickup_status !== 'Rejected';
                $checks[] = ['key' => 'pickup', 'label' => self::LABELS['pickup'], 'ok' => (bool) $ok,
                    'detail' => $ok ? '' : ($itinerary && $itinerary->pickup_status === 'Rejected' ? 'The pickup was declined; assign someone else.' : 'No pickup person on the itinerary.')];
            } elseif ($key === 'documents') {
                $missing = self::missingDocuments($employee, $itinerary, $track);
                $checks[] = ['key' => 'documents', 'label' => self::LABELS['documents'], 'ok' => !$missing,
                    'detail' => $missing ? 'Missing: ' . implode(', ', $missing) . '.' : ''];
            }
        }
        return ['track' => $track, 'ready' => !in_array(false, array_column($checks, 'ok'), true), 'checks' => $checks];
    }

    /** Labels of the track's required documents (onboarding.required_documents) that are not on file. */
    public static function missingDocuments(Employee $employee, ?EmployeeItineraries $itinerary, string $track): array
    {
        $required = (array) (((array) PolicyResolver::get('onboarding.required_documents', $employee))[$track] ?? []);
        $missing = [];
        foreach ($required as $doc) {
            $ok = match ($doc) {
                'passport'      => trim((string) $employee->passport_number) !== '',
                'entry_pass'    => $itinerary && !empty($itinerary->entry_pass_file),
                'flight_ticket' => $itinerary && !empty($itinerary->flight_ticket_file),
                default         => DB::table('employees_documents')->where('resort_id', $employee->resort_id)
                    ->where('employee_id', $employee->id)->where('document_category', $doc)->exists(),
            };
            if (!$ok) {
                $missing[] = self::LABELS[$doc] ?? $doc;
            }
        }
        return $missing;
    }

    /** One open HR task per missing readiness item (TaskService dedupes while open). */
    public static function raiseReadinessTasks(Employee $employee, array $readiness, ?EmployeeItineraries $itinerary = null): void
    {
        try {
            $hr = Common::FindResortHR((int) $employee->resort_id);
            if (!$hr) {
                return;
            }
            $name = $employee->resortAdmin->full_name ?? ('Employee #' . $employee->Emp_id);
            $due = $itinerary && $itinerary->arrival_date ? \Carbon\Carbon::parse($itinerary->arrival_date)->subDay() : null;
            foreach ($readiness['checks'] as $c) {
                if ($c['ok']) {
                    continue;
                }
                TaskService::create([
                    'resort_id' => $employee->resort_id, 'assigned_to' => $hr->id, 'priority' => 'high',
                    'title' => 'Onboarding: ' . strtolower($c['label']) . ' for ' . $name,
                    'description' => $c['detail'] . ' Login credentials stay on hold until this is done.',
                    'source_type' => 'onboarding_' . $c['key'], 'source_id' => $employee->id,
                    'due_at' => $due && $due->isFuture() ? $due->endOfDay() : null,
                ]);
            }
        } catch (\Throwable $e) {
            \Log::warning("Onboarding readiness tasks failed for employee {$employee->id}: " . $e->getMessage());
        }
    }

    /**
     * Called by Common::issueLoginCredentials(): null when credentials may go out, else the reason. Only gates the
     * FIRST release (no password yet) of a hire who is on an onboarding itinerary; resets and everyone else are
     * unaffected. The hire must be ready AND verified by an HR manager (verifyAndRelease) — so the bulk "send all
     * pending credentials" job skips unverified hires too.
     */
    public static function credentialGate(Employee $employee): ?string
    {
        $admin = $employee->resortAdmin;
        if (!$admin || !empty($admin->password) || !($itinerary = self::itinerary($employee))) {
            return null;
        }
        $readiness = self::readiness($employee, $itinerary);
        if ($readiness['ready']) {
            // Client CR 4: everything is ready, but the login details still wait for an HR manager's Verify & Confirm.
            return $itinerary->credentials_verified_at ? null
                : 'Onboarding is ready; login details go out once an HR manager clicks Verify & Confirm on the onboarding screen.';
        }
        self::raiseReadinessTasks($employee, $readiness, $itinerary);
        $missing = array_map(fn ($c) => $c['label'] . ($c['detail'] ? ' (' . rtrim($c['detail'], '.') . ')' : ''),
            array_filter($readiness['checks'], fn ($c) => !$c['ok']));
        return 'Onboarding is not ready, credentials are on hold: ' . implode('; ', $missing) . '.';
    }

    /**
     * Client CR 4: an HR manager's Verify & Confirm — records who / when on the itinerary, then sends the login
     * details. ['ok', 'message']. The mark is undone if the details could not be sent, so the button stays available.
     */
    public static function verifyAndRelease(Employee $employee, Employee $verifier, $resort): array
    {
        $itinerary = self::itinerary($employee);
        if (!$itinerary) {
            return ['ok' => false, 'message' => 'This employee has no onboarding itinerary.'];
        }
        if (!self::readiness($employee, $itinerary)['ready']) {
            return ['ok' => false, 'message' => 'Onboarding is not ready yet — finish the missing items first.'];
        }
        $itinerary->forceFill(['credentials_verified_by' => $verifier->id, 'credentials_verified_at' => now()])->save();
        $result = Common::issueLoginCredentials($employee, $resort);
        if (!$result['ok']) {
            $itinerary->forceFill(['credentials_verified_by' => null, 'credentials_verified_at' => null])->save();
        }
        return $result;
    }

    /** Active colleagues in the hire's department (team directory). */
    public static function teamDirectory(Employee $employee)
    {
        return DB::table('employees as e')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->leftJoin('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
            ->where('e.resort_id', $employee->resort_id)->where('e.Dept_id', $employee->Dept_id)
            ->where('e.status', 'Active')->where('e.id', '!=', $employee->id)
            ->orderBy('e.rank')->orderBy('ra.first_name')->orderBy('e.id')   // fixed order: the concierge caches on this text
            ->get(['e.id', 'e.Emp_id', 'e.Admin_Parent_id', 'ra.first_name', 'ra.last_name', 'ra.gender', 'ra.personal_phone', 'rp.position_title'])
            ->map(fn ($r) => [
                'id' => $r->id, 'emp_id' => $r->Emp_id, 'name' => trim($r->first_name . ' ' . $r->last_name), 'gender' => $r->gender,
                'position' => $r->position_title, 'phone' => $r->personal_phone, 'photo' => Common::getResortUserPicture($r->Admin_Parent_id),
            ]);
    }

    /** People sharing the hire's room (same accommodation unit). */
    public static function roommates(Employee $employee)
    {
        $units = AssingAccommodation::where('emp_id', $employee->id)->pluck('available_a_id');
        if ($units->isEmpty()) {
            return collect();
        }
        return DB::table('assing_accommodations as aa')
            ->join('employees as e', 'e.id', '=', 'aa.emp_id')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->leftJoin('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
            ->whereIn('aa.available_a_id', $units)->where('e.resort_id', $employee->resort_id)->where('e.id', '!=', $employee->id)
            ->orderBy('e.id')
            ->get(['e.id', 'e.Emp_id', 'e.Admin_Parent_id', 'ra.first_name', 'ra.last_name', 'ra.gender', 'aa.BedNo', 'rd.name as department'])
            ->map(fn ($r) => [
                'id' => $r->id, 'emp_id' => $r->Emp_id, 'name' => trim($r->first_name . ' ' . $r->last_name), 'gender' => $r->gender,
                'bed_no' => $r->BedNo, 'department' => $r->department, 'photo' => Common::getResortUserPicture($r->Admin_Parent_id),
            ]);
    }

    public static function dosDonts(int $resortId): array
    {
        $rows = DB::table('onboarding_dos_donts')->where('resort_id', $resortId)->orderBy('sort_order')->orderBy('id')->get(['id', 'kind', 'text']);
        return ['dos' => $rows->where('kind', 'do')->values(), 'donts' => $rows->where('kind', 'dont')->values()];
    }

    /** Replace the resort's list (HR config screen). $items = [['kind' => do|dont, 'text' => ...], ...]. */
    public static function saveDosDonts(int $resortId, array $items): void
    {
        DB::transaction(function () use ($resortId, $items) {
            DB::table('onboarding_dos_donts')->where('resort_id', $resortId)->delete();
            $now = now();
            $rows = [];
            foreach (array_values($items) as $i => $it) {
                $text = trim((string) ($it['text'] ?? ''));
                if ($text !== '' && in_array($it['kind'] ?? null, ['do', 'dont'], true)) {
                    $rows[] = ['resort_id' => $resortId, 'kind' => $it['kind'], 'text' => mb_substr($text, 0, 500), 'sort_order' => $i,
                        'created_at' => $now, 'updated_at' => $now];
                }
            }
            if ($rows) {
                DB::table('onboarding_dos_donts')->insert($rows);
            }
        });
    }

    /**
     * Everything the hire's onboarding screen needs for their track (mobile + web panel). The pickup chat is the
     * in-app chat with the pickup person (api chat/check-connection/{employees.id}) unless HR gave a link.
     */
    public static function pack(Employee $employee): array
    {
        $itinerary = self::itinerary($employee);
        $track = self::track($employee);
        $pickup = $itinerary && $itinerary->pickup_employee_id
            ? Employee::with('resortAdmin')->where('resort_id', $employee->resort_id)->find($itinerary->pickup_employee_id) : null;
        $appOnly = array_map('intval', (array) PolicyResolver::get('auth.app_only_ranks', $employee));
        return [
            'track' => $track,
            'skipped_steps' => self::skippedSteps($employee),
            'credentials_channel' => in_array((int) $employee->rank, $appOnly, true) ? 'mobile' : 'web_and_mobile',
            'credentials_verified' => $itinerary && $itinerary->credentials_verified_at ? [
                'at' => (string) $itinerary->credentials_verified_at,
                'by' => Employee::with('resortAdmin')->find($itinerary->credentials_verified_by)?->resortAdmin?->full_name,
            ] : null,
            'readiness' => self::readiness($employee, $itinerary),
            'team_directory' => self::teamDirectory($employee),
            'roommates' => self::roommates($employee),
            'dos_donts' => $track === 'local' ? null : self::dosDonts((int) $employee->resort_id),
            'pickup' => $pickup ? [
                'employee_id' => $pickup->id,
                'name' => $pickup->resortAdmin->full_name ?? null,
                'phone' => $pickup->resortAdmin->personal_phone ?? null,
                'photo' => Common::getResortUserPicture($pickup->Admin_Parent_id),
                'status' => $itinerary->pickup_status,
                'chat_link' => $itinerary->pickup_chat_link ?: null,
                'in_app_chat_user_id' => $pickup->id,
            ] : null,
        ];
    }
}
