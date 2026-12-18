<?php

namespace App\Services\Reports;

use App\Helpers\StorageHelper;
use App\Mail\StoredFileMail;
use App\Models\ResortAdmin;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Wave B scheduled report distribution. A schedule names a predefined report by its group (the X in the
 * `resort.report.X.export` route) and key; a run calls that report's own export() signed in as the schedule's creator
 * (so the file holds exactly what they may see), archives the file (StorageHelper, report_runs) and queues one email per
 * recipient with it attached. Recipients must belong to the resort (employees.id, or a resort login's email).
 */
class ReportDistribution
{
    public const FREQUENCIES = ['daily', 'weekly', 'monthly'];
    public const FORMATS = ['pdf', 'excel', 'csv'];

    /** The report group's export route, or null for an unknown group. */
    public static function exportRoute(string $group): ?\Illuminate\Routing\Route
    {
        if (!preg_match('/^[a-z_]{2,30}$/', $group)) {
            return null;
        }
        $route = app('router')->getRoutes()->getByName("resort.report.{$group}.export");
        return $route && Str::endsWith($route->getActionName(), '@export') ? $route : null;
    }

    /** Next run time after $from: daily 06:00, weekly Monday 06:00, monthly the 1st at 06:00. */
    public static function nextRun(string $frequency, Carbon $from): Carbon
    {
        $at = $from->copy()->setTime(6, 0);
        return match ($frequency) {
            'weekly'  => $at->next(Carbon::MONDAY)->setTime(6, 0),
            'monthly' => $at->startOfMonth()->addMonth()->setTime(6, 0),
            default   => $at->lte($from) ? $at->addDay() : $at,
        };
    }

    /** employees.id + emails → the resort logins' addresses (anything outside the resort is dropped). */
    public static function recipientEmails(int $resortId, array $recipients): array
    {
        $byEmployee = DB::table('employees as e')->join('resort_admins as a', 'a.id', '=', 'e.Admin_Parent_id')
            ->where('e.resort_id', $resortId)->whereIn('e.id', array_map('intval', $recipients['employee_ids'] ?? []))
            ->pluck('a.email');
        $byEmail = DB::table('resort_admins')->where('resort_id', $resortId)
            ->whereIn('email', array_map(fn ($e) => strtolower(trim((string) $e)), $recipients['emails'] ?? []))->pluck('email');
        return $byEmployee->merge($byEmail)->filter()->map(fn ($e) => strtolower($e))->unique()->values()->all();
    }

    /** Run one schedule now. Returns the report_runs id. Never throws: a failure is archived as a failed run. */
    public static function run(object $schedule): int
    {
        $previous = Auth::guard('resort-admin')->user();
        $run = ['resort_id' => $schedule->resort_id, 'report_schedule_id' => $schedule->id, 'report_group' => $schedule->report_group,
            'report_key' => $schedule->report_key, 'format' => $schedule->format, 'created_at' => now(), 'updated_at' => now()];
        try {
            $admin = ResortAdmin::where('resort_id', $schedule->resort_id)->where('status', 'active')->find($schedule->created_by); // a deactivated owner's schedules stop
            $route = self::exportRoute($schedule->report_group);
            if (!$admin || !$route) {
                throw new \RuntimeException(!$admin ? 'The schedule owner no longer exists or is deactivated.' : 'Unknown report group.');
            }
            Auth::guard('resort-admin')->setUser($admin);
            $request = Request::create('/report-schedule', 'POST', (array) json_decode($schedule->filters ?? '[]', true)
                + ['report' => $schedule->report_key, 'format' => $schedule->format]);
            $response = app()->make(Str::before($route->getActionName(), '@'))->export($request);
            if ($response->getStatusCode() !== 200) {
                throw new \RuntimeException('The report export returned ' . $response->getStatusCode() . '.');
            }
            $content = $response instanceof BinaryFileResponse ? file_get_contents($response->getFile()->getPathname()) : $response->getContent();
            $ext = ['pdf' => 'pdf', 'excel' => 'xlsx', 'csv' => 'csv'][$schedule->format] ?? 'pdf';
            $name = Str::slug($schedule->report_key) . '-' . now()->format('Y-m-d') . '.' . $ext;
            $path = 'report-archive/' . $schedule->resort_id . '/' . now()->format('Y/m') . '/' . Str::uuid() . '-' . $name;
            StorageHelper::put($path, $content);

            $emails = self::recipientEmails((int) $schedule->resort_id, (array) json_decode($schedule->recipients, true));
            $resortName = DB::table('resorts')->where('id', $schedule->resort_id)->value('resort_name');
            $body = '<p>Your scheduled report <strong>' . e($name) . '</strong> is attached.</p><p>It runs ' . e($schedule->frequency)
                . '. Past runs are kept under Reports › Scheduled reports.</p>';
            foreach ($emails as $email) {
                Mail::to($email)->queue(new StoredFileMail('Scheduled report: ' . $name, $body, $path, $name, $resortName));
            }
            $run += ['file_name' => $name, 'file_path' => $path, 'status' => 'done', 'recipient_count' => count($emails)];
        } catch (\Throwable $e) {
            $message = $e instanceof HttpExceptionInterface ? ($e->getMessage() ?: 'Access denied (' . $e->getStatusCode() . ').') : $e->getMessage();
            $run += ['status' => 'failed', 'error' => mb_substr($message, 0, 500)];
            if (!$e instanceof HttpExceptionInterface) {
                report($e);
            }
        } finally {
            $previous ? Auth::guard('resort-admin')->setUser($previous) : Auth::guard('resort-admin')->forgetUser();
        }
        return DB::table('report_runs')->insertGetId($run);
    }
}
