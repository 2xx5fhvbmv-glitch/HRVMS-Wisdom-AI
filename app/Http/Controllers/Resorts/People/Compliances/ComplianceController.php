<?php

namespace App\Http\Controllers\Resorts\People\Compliances;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Validator;
use Auth;
use Config;
use DB;
use PDF;
use App\Helpers\Common;
use App\Services\Policy\PolicyResolver;
use App\Models\Compliance;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\ResortPosition;
use App\Models\ResortDepartment;
use App\Models\EmployeeInfoUpdateRequest;
use App\Models\ManningandbudgetingConfigfiles;
use App\Models\ParentAttendace;
use App\Models\BreakAttendaces;
use App\Models\ChildAttendace;
use App\Models\Vacancies;
use App\Models\EmployeeLeave;
use App\Models\LeaveCategory;
use App\Models\PayrollServiceCharge;
use App\Models\Payroll;
use App\Models\Incidents;
use App\Models\ResortBenifitGrid;
use App\Models\PayrollDeduction;
use App\Events\ResortNotificationEvent;
use App\Models\ResortNotification;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use App\Models\EmployeeOnboardingAcknowledgements;
use App\Models\EmployeePromotion;
use App\Models\JobDescription;
use App\Models\JobDescriptionEmployeeRecord;
use App\Models\ResortSiteSettings;
use App\Models\ResortHoliday;

class ComplianceController extends Controller
{
    public $resort;

    // Shared "AI / magic" sparkle glyph — identical markup to the
    // resorts.renderfiles.ai_spark Blade partial used in Blade-rendered
    // pages. This copy exists because DataTables cells here are built as
    // raw PHP strings, not Blade views, so the same fixed SVG literal is
    // duplicated once here rather than re-rendering a view per row.
    /** Monthly basic-salary floor the Minimum Wage rule checks against (also shown in the issue panel), from the resort's policy. */
    public static function minWage(?int $resortId): array
    {
        return [
            'MVR' => PolicyResolver::get('compliance.min_wage_mvr', null, null, $resortId),
            'USD' => PolicyResolver::get('compliance.min_wage_usd', null, null, $resortId),
        ];
    }

    const AI_SPARK_SVG = '<svg class="ai-spark" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M12 2c.4 3.4 1.6 4.6 5 5-3.4.4-4.6 1.6-5 5-.4-3.4-1.6-4.6-5-5 3.4-.4 4.6-1.6 5-5z"/><path d="M19 13c.2 1.7.8 2.3 2.5 2.5-1.7.2-2.3.8-2.5 2.5-.2-1.7-.8-2.3-2.5-2.5 1.7-.2 2.3-.8 2.5-2.5z"/></svg>';

    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    /**
     * Call the AI service to enrich a freshly-created compliance row with
     * a severity assessment, plain-language explanation, and concrete
     * remediation. Writes the three columns back onto the row and stamps
     * ai_status / ai_generated_at.
     *
     * Defensive: any failure (timeout, parse error, unreachable host)
     * marks the row ai_status='failed' but leaves the original
     * description intact, so the view always has SOMETHING to show.
     * The 25 s timeout is the controller-level cap; the FastAPI client
     * has its own 90 s LLM cap (BedrockAsync) but the resort-side rules
     * engine runs through ~15 categories so we keep the per-call ceiling
     * tight to avoid letting a single hung call stall the whole run.
     */
    /**
     * Bulk re-enrich the last N compliance rows for this resort with AI.
     * Triggered from the "Regenerate AI" button on /people/compliance.
     *
     * Defaults to the 50 most-recent breached rows so users get a quick
     * "everything I'm staring at gets refreshed" without a full table
     * walk. The body cap (max 200) keeps the response size sane and
     * stops a hung AI call from holding the worker for too long.
     */
    public function regenerateAi(Request $request)
    {
        if (!$this->resort) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (Common::checkRouteWisePermission('people.compliance.index', config('settings.resort_permissions.edit')) == false) {
            return response()->json(['success' => false, 'message' => 'Not permitted to regenerate AI insights'], 403);
        }

        // ONE batch of 15 per click. Previously a Regenerate click
        // processed up to 50 rows in one HTTP request and routinely blew
        // Hostinger's ~60 s reverse-proxy timeout. Then I auto-paged in
        // groups of 10, which worked but meant every click ran ALL rows
        // — HR wanted explicit, per-click batches instead.
        //
        // Selection order — natural rotation, no client-side cursor:
        //   1. Rows never AI-enriched (ai_generated_at IS NULL) come
        //      FIRST so brand-new breaches always surface fastest.
        //   2. Then by oldest ai_generated_at, so the same row never gets
        //      re-processed until everything else has had its turn.
        // This means consecutive clicks naturally process different rows
        // without the front-end having to track offsets.
        $limit = (int) ($request->input('limit', 15) ?: 15);
        $limit = max(1, min(20, $limit));

        // CRITICAL: this filter chain MUST match the one in list() below.
        // The list view does NOT require status='Breached' — older
        // compliance rules (e.g. Time and Attendance / Over Time Not
        // Eligible) created rows with status='' (empty string). Those
        // rows DO surface on the dashboard but used to be skipped by
        // Regenerate, leaving HR with rows they could see but couldn't
        // enrich — the "NEW AI" badge count would mysteriously cap.
        //
        // Match list()'s filter exactly:
        //   - Dismissal_status = 'Pending'   (not dismissed)
        //   - whereHas employee + valid resortAdmin  (visible employee)
        // No status filter — any visible row is eligible.
        $resortId = $this->resort->resort_id;
        $baseQuery = Compliance::where('resort_id', $resortId)
            ->where('Dismissal_status', 'Pending')
            ->whereHas('employee', function ($q) use ($resortId) {
                $q->where('resort_id', $resortId)->whereHas('resortAdmin');
            });
        $totalEligible = (clone $baseQuery)->count();

        $rows = (clone $baseQuery)
            // NULLs first (never-enriched), then oldest ai_generated_at.
            // MySQL: NULLs already sort first under ASC, so a single
            // orderBy gives the right rotation behaviour.
            ->orderByRaw('ai_generated_at IS NULL DESC')
            ->orderBy('ai_generated_at', 'asc')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $okCount   = 0;
        $failCount = 0;
        // Track distinct failure reasons so the user-facing message is
        // actionable. Without this they see "AI generation failed" with no
        // hint whether the AI host was unreachable, the LLM timed out, or
        // the response body was malformed.
        $failReasons = [];
        // IDs of rows that completed successfully this batch — sent back
        // to the JS so it can flash them green for ~10 s after the table
        // reloads. Lets HR see at a glance which 15 rows were just done.
        $processedIds = [];
        foreach ($rows as $r) {
            // Reconstruct a minimal but useful context. Per-row context
            // (the rich employee snapshot the rules engine passes) only
            // exists at create-time; for the bulk case we hydrate what
            // we can from the row + its employee relation. The model
            // still gets the original `description` text in the prompt,
            // so the explanation stays anchored even when context is thin.
            $emp = $r->employee_id ? Employee::with('resortAdmin', 'position', 'department')->find($r->employee_id) : null;
            $ctx = [];
            if ($emp) {
                // No employee_name / employee_code / employee_id keys —
                // the latest prompt forbids naming the employee in the
                // prose, and the LLM was leaking these field names
                // directly into output ("(employee_code: the affected
                // employee)"). The compliance row already shows the
                // employee in dedicated columns, so the AI only needs
                // the structural context (position, department, rank,
                // nationality, salary) to reason about the breach.
                $ctx = [
                    'position'      => optional($emp->position)->position_title,
                    'department'    => optional($emp->department)->name,
                    'rank'          => $emp->rank,
                    'nationality'   => $emp->nationality,
                    'basic_salary'  => $emp->basic_salary,
                ];
            }
            $this->enrichComplianceWithAi($r, $ctx, true); // Regenerate: always a fresh answer
            $r->refresh();
            if ($r->ai_status === 'ready') {
                $okCount++;
                $processedIds[] = (int) $r->id;
            } else {
                $failCount++;
                // 'timeout' / 'failed' are the only two statuses the
                // helper writes on a non-success path.
                $reason = $r->ai_status ?: 'failed';
                $failReasons[$reason] = ($failReasons[$reason] ?? 0) + 1;
            }
        }

        // Build a single human sentence: "5 timed out, 1 failed". Easier
        // for HR than a JSON breakdown.
        $reasonText = '';
        if (!empty($failReasons)) {
            $parts = [];
            foreach ($failReasons as $reason => $n) {
                $label = $reason === 'timeout' ? 'timed out' : 'failed';
                $parts[] = "{$n} {$label}";
            }
            $reasonText = ' (' . implode(', ', $parts) . ' — see logs)';
        }

        $processed = $rows->count();

        // How many breached rows still have NO AI insight at all
        // (ai_generated_at IS NULL), counted AFTER this batch saved.
        //
        // This MUST be a fresh count, not `totalEligible - processed`.
        // The old subtraction was wrong once total > one batch: it
        // subtracted only the current batch from the grand total every
        // click, so for 27 rows it oscillated 12 → 15 → 12 forever and
        // never reached 0 — the user saw "12 more eligible" indefinitely
        // and the same rows got re-processed instead of completing.
        //
        // Because selection is never-enriched-first AND every processed
        // row (success, timeout, or fail) stamps ai_generated_at, this
        // NULL count drops by exactly `processed` each click and counts
        // down cleanly to 0. The JS treats 0 as "complete". Re-running a
        // full fresh sweep later (e.g. after a prompt change) would show
        // 0 immediately since every row is already stamped — clicking
        // still rotates the oldest rows, it just won't show a countdown.
        $remainingEligible = (clone $baseQuery)->whereNull('ai_generated_at')->count();

        return response()->json([
            'success'            => true,
            'message'            => "Regenerated AI for {$okCount} rows" . $reasonText,
            'enriched'           => $okCount,
            'failed'             => $failCount,
            'fail_reasons'       => $failReasons,
            'processed'          => $processed,
            'processed_ids'      => $processedIds,  // for the highlight-after-reload flash
            'total_breached'     => $totalEligible,
            'remaining_eligible' => $remainingEligible,
            // Legacy alias for any caller that already reads `.total`.
            'total'              => $processed,
        ]);
    }

    /**
     * Layer-2 AI anomaly scan — sends a resort-level snapshot to the
     * FastAPI /compliance_scan endpoint and files each returned anomaly
     * as a new Compliance row with module_name = 'AI Anomaly Detection'.
     *
     * Distinct from the rules engine (checkCompliance) which applies
     * hard thresholds. This one catches outliers/patterns the engine
     * can't encode statically. Capped at 20 new rows per call so a
     * runaway LLM can't flood the compliance list.
     */
    public function runAnomalyScan(Request $request)
    {
        if (!$this->resort) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (Common::checkRouteWisePermission('people.compliance.index', config('settings.resort_permissions.create')) == false) {
            return response()->json(['success' => false, 'message' => 'Not permitted to run anomaly scan'], 403);
        }

        $resort_id = $this->resort->resort_id;
        $resort = \App\Models\Resort::find($resort_id);

        // Build the snapshot. Keep it dense — the LLM has a context cap.
        // - Per-position salary distribution (median/min/max + count).
        // - Per-department employee mix (count + expat ratio + avg salary).
        // - Active probationary cohort.
        $positionStats = Employee::with('position')
            ->where('resort_id', $resort_id)
            ->where('status', 'Active')
            ->whereNotNull('Position_id')
            ->get()
            ->groupBy('Position_id')
            ->map(function ($emps, $positionId) {
                $sals = $emps->pluck('basic_salary')->filter()->sort()->values();
                $count = $sals->count();
                if ($count === 0) return null;
                $median = $count % 2 === 1
                    ? $sals[intdiv($count, 2)]
                    : (($sals[$count / 2 - 1] + $sals[$count / 2]) / 2);
                return [
                    'position_id'    => (int) $positionId,
                    'position_title' => optional($emps->first()->position)->position_title,
                    'headcount'      => $count,
                    'salary_median'  => (float) $median,
                    'salary_min'     => (float) $sals->first(),
                    'salary_max'     => (float) $sals->last(),
                    // Top earners surface salary outliers vs the median.
                    // No employee_code / name keys here either — the AI is
                    // forbidden from referencing the employee by ID, code,
                    // or name in description/remediation prose (the row
                    // displays the employee in dedicated columns). Salary
                    // and rank are what the model needs to reason about
                    // the anomaly.
                    'top_earners'    => $emps->sortByDesc('basic_salary')->take(3)->map(fn($e) => [
                        'salary'      => (float) $e->basic_salary,
                        'rank'        => $e->rank,
                    ])->values()->all(),
                ];
            })
            ->filter()
            ->values()
            ->all();

        $departmentStats = Employee::with('department', 'resortAdmin')
            ->where('resort_id', $resort_id)
            ->where('status', 'Active')
            ->whereNotNull('Dept_id')
            ->get()
            ->groupBy('Dept_id')
            ->map(function ($emps, $deptId) {
                $count    = $emps->count();
                $expats   = $emps->filter(fn ($e) => !Common::isLocal($e))->count();
                $avgSal   = $emps->pluck('basic_salary')->filter()->avg() ?: 0;
                return [
                    'dept_id'        => (int) $deptId,
                    'dept_name'      => optional($emps->first()->department)->name,
                    'headcount'      => $count,
                    'expat_count'    => $expats,
                    'expat_ratio'    => $count > 0 ? round(($expats / $count) * 100, 1) : 0,
                    'avg_salary'     => round($avgSal, 2),
                ];
            })
            ->values()
            ->all();

        $probationStats = [
            'active_count'  => Employee::where('resort_id', $resort_id)->where('status', 'Active')->whereIn('probation_status', ['Active', 'Extended'])->count(),
            'extended_count'=> Employee::where('resort_id', $resort_id)->where('status', 'Active')->where('probation_status', 'Extended')->count(),
        ];

        $payload = [
            'resort_id'      => $resort_id,
            'resort_name'    => $resort ? $resort->resort_name : null,
            'resort_country' => 'Maldives',
            'currency'       => 'USD',
            'max_anomalies'  => 20,
            'snapshot'       => [
                'positions'   => $positionStats,
                'departments' => $departmentStats,
                'probation'   => $probationStats,
                'totals'      => [
                    'active_employees' => Employee::where('resort_id', $resort_id)->where('status', 'Active')->count(),
                    'departments'      => count($departmentStats),
                    'positions'        => count($positionStats),
                ],
            ],
        ];

        // Resolve the AI host — prefer AI_BASE_URL but fall back to
        // the existing AI_URL the live .env defines.
        $url = rtrim((string) config('services.ai_service.url'), '/') . '/compliance_scan';

        $aiStarted = microtime(true);
        // Laravel Http (was raw curl): same header, timeouts (80 s / 10 s connect) and body; fakeable in tests.
        $response = null;
        $timedOut = false;
        try {
            // Longer than the per-row enrichment because this is a single big-context LLM call.
            $resp = \Illuminate\Support\Facades\Http::withHeaders(['X-Internal-Key' => (string) config('services.wisdom_ai.internal_key')])
                ->acceptJson()->asJson()->connectTimeout(10)->timeout(80)->post($url, $payload);
            $response = $resp->successful() ? $resp->body() : null;
            $err = $resp->successful() ? '' : 'HTTP ' . $resp->status();
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $err = $e->getMessage();
            $timedOut = str_contains(strtolower($err), 'timed out');
        }
        Common::recordAiServiceUsage((int) $resort_id, 'compliance_scan', $aiStarted, $response && is_array(json_decode($response, true)));

        if (!$response) {
            $msg = $timedOut
                ? 'AI anomaly scan timed out. Try again in a moment.'
                : 'AI anomaly scan failed. Check that the AI service is reachable.';
            \Log::warning("compliance anomaly scan failed: " . ($err ?: 'no response'));
            return response()->json(['success' => false, 'message' => $msg], $timedOut ? 504 : 502);
        }

        $decoded = json_decode($response, true);
        $anomalies = is_array($decoded) ? ($decoded['anomalies'] ?? []) : [];
        if (!is_array($anomalies)) {
            return response()->json(['success' => false, 'message' => 'AI returned an unexpected response shape.'], 502);
        }

        $created       = 0;
        $droppedNoEmp  = 0;   // resort-level findings or invalid employee refs
        $droppedEmpty  = 0;   // empty description
        $createdIds    = [];  // for the highlight-after-reload flash (same as regenerate)

        foreach ($anomalies as $a) {
            $type = trim((string) ($a['anomaly_type'] ?? 'Unknown Anomaly'));
            $sev  = trim((string) ($a['severity'] ?? 'Medium'));
            $desc = trim((string) ($a['description'] ?? ''));
            $rem  = trim((string) ($a['remediation'] ?? ''));
            if ($desc === '') { $droppedEmpty++; continue; }

            // For the row to be visible on the dashboard list, the
            // employee_id must reference an employee in THIS resort that
            // has an attached resortAdmin (same filter as list() and
            // regenerateAi). Resort-level anomalies (employee_id NULL)
            // or references to deleted/foreign employees won't surface
            // on the dashboard — filing them is wasted work and confuses
            // HR who expects 20 anomalies and sees 14.
            $empId = $a['employee_id'] ?? null;
            $emp   = null;
            if ($empId !== null) {
                $emp = Employee::where('id', $empId)
                    ->where('resort_id', $resort_id)
                    ->whereHas('resortAdmin')
                    ->first();
            }
            if (!$emp) {
                // Either the AI returned a resort-wide finding (no
                // specific employee) or the employee was terminated /
                // belongs to another resort. Log for HR's awareness but
                // don't create a row that would never be seen.
                $droppedNoEmp++;
                \Log::info('anomaly_scan: dropping unvisible anomaly', [
                    'resort_id'    => $resort_id,
                    'anomaly_type' => $type,
                    'employee_id'  => $empId,
                ]);
                continue;
            }

            $row = Compliance::create([
                'resort_id'                => $resort_id,
                'employee_id'              => $emp->id,
                'module_name'              => 'AI Anomaly Detection',
                'compliance_breached_name' => $type,
                // Use the AI text as the canonical description AND
                // populate the AI columns so the list view styles it
                // with the severity badge.
                'description'              => $desc,
                'description_ai'           => $desc,
                'remediation_ai'           => $rem,
                'severity_ai'              => in_array($sev, ['Critical','High','Medium','Low','Info'], true) ? $sev : 'Medium',
                'ai_status'                => 'ready',
                'ai_generated_at'          => now(),
                'reported_on'              => Carbon::now(),
                'status'                   => 'Breached',
                // Dismissal_status defaults to 'Pending' (see migration
                // 2025_07_25_124643_add_fieldsincompliances) so the row
                // surfaces on the dashboard without an explicit set.
            ]);
            $created++;
            $createdIds[] = (int) $row->id;
        }

        $msg = "AI scan complete — {$created} new anomal" . ($created === 1 ? 'y' : 'ies') . ' filed';
        if ($droppedNoEmp > 0) {
            $msg .= " ({$droppedNoEmp} organization-level/orphan finding" . ($droppedNoEmp === 1 ? '' : 's') . ' dropped — see logs)';
        }

        return response()->json([
            'success'        => true,
            'message'        => $msg,
            'created'        => $created,
            'created_ids'    => $createdIds,   // matches regenerate.processed_ids shape
            'processed_ids'  => $createdIds,   // alias so JS can reuse the same highlight helper
            'dropped_no_employee' => $droppedNoEmp,
            'dropped_empty'  => $droppedEmpty,
            'returned'       => count($anomalies),
        ]);
    }

    private function enrichComplianceWithAi($compliance, array $context = [], bool $fresh = false): void
    {
        if (!$compliance) return;

        // Resolve the AI host — prefer AI_BASE_URL but fall back to
        // the existing AI_URL the live .env defines.
        $url = rtrim((string) config('services.ai_service.url'), '/') . '/compliance_explain';
        $payload = [
            'rule_name'             => (string) $compliance->compliance_breached_name,
            'rule_module'           => (string) $compliance->module_name,
            'hardcoded_description' => (string) $compliance->description,
            'resort_country'        => 'Maldives',
            'currency'              => 'USD',
            // Empty PHP array json-encodes to [] which the FastAPI
            // Pydantic Dict[str, Any] rejects. Cast to object so it
            // serialises as {} when the caller didn't supply context.
            'context'               => empty($context) ? (object) [] : $context,
        ];

        // Two attempts: a flaky DeepSeek node or a transient TLS handshake
        // would previously fail the row on first try and leave HR clicking
        // Regenerate repeatedly. One retry catches that without ballooning
        // wall-clock — the per-row budget is still inside the 60 s wall.
        //
        // A breach re-detected with the same rule, text and context (a new row each day) gets the stored
        // explanation: cached per resort by sha256 of the payload. Regenerate ($fresh) always asks again.
        // Laravel Http (was raw curl) so the nightly run and tests can fake it; same header, timeouts, body, parsing.
        $response = null;   // raw body, for the log
        $failed   = false;  // no answer at all (connection error / timeout / non-2xx)
        $timedOut = false;
        $call = function () use ($url, $payload, &$response, &$failed, &$timedOut) {
            $maxAttempts = 2;
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                [$failed, $timedOut, $response] = [false, false, null];
                try {
                    $resp = \Illuminate\Support\Facades\Http::withHeaders(['X-Internal-Key' => (string) config('services.wisdom_ai.internal_key')])
                        ->acceptJson()->asJson()->connectTimeout(5)->timeout(45)
                        ->post($url, $payload);
                    $response = $resp->body();
                    $failed = !$resp->successful() || $response === '';
                } catch (\Illuminate\Http\Client\ConnectionException $e) {
                    $failed = true;
                    $timedOut = str_contains(strtolower($e->getMessage()), 'timed out');
                }
                // Don't retry on timeouts — they'd just blow the wall budget.
                if (!$failed || $timedOut) {
                    break;
                }
            }
            $decoded = !$failed ? json_decode((string) $response, true) : null;
            return (is_array($decoded) && !empty($decoded['description'])) ? $decoded : ['__error' => 'failed'];
        };
        $usage = ['feature' => 'ai_service.compliance_explain', 'provider' => 'ai_service', 'record_call' => true];
        if ($fresh) {
            $aiStarted = microtime(true);
            $decoded = $call();
            Common::recordAiServiceUsage((int) $compliance->resort_id, 'compliance_explain', $aiStarted, !isset($decoded['__error']));
        } else {
            // The cache key ignores context values that are just today's date (e.g. overtime_logged_at), so a breach
            // re-detected unchanged on the nightly run reuses the stored explanation instead of a new AI call.
            $hashPayload = $payload;
            if (is_array($context)) {
                $hashPayload['context'] = array_filter($context, fn ($v) => !is_string($v) || substr($v, 0, 10) !== Carbon::today()->toDateString());
            }
            $decoded = \App\Services\AiProcessingCache::remember((int) $compliance->resort_id, 'ai_service.compliance_explain', json_encode($hashPayload), $call, null, $usage);
        }

        if (isset($decoded['__error']) && $failed) {
            $compliance->ai_status        = $timedOut ? 'timeout' : 'failed';
            $compliance->ai_generated_at  = now();
            $compliance->save();
            \Log::warning("compliance AI enrichment failed (compliance #{$compliance->id}, url={$url}): no response");
            return;
        }

        if (isset($decoded['__error'])) {
            $compliance->ai_status        = 'failed';
            $compliance->ai_generated_at  = now();
            $compliance->save();
            \Log::warning("compliance AI returned unparseable body (compliance #{$compliance->id}): " . substr((string) $response, 0, 300));
            return;
        }

        // Validate severity against the badge set the view knows how to
        // render. An unexpected value (e.g. the LLM emitting "Severe" or
        // sentence-case noise) used to leak straight into the column and
        // showed up as a malformed badge.
        $rawSev = (string) ($decoded['severity'] ?? 'Medium');
        $sev    = in_array($rawSev, ['Critical', 'High', 'Medium', 'Low', 'Info'], true) ? $rawSev : 'Medium';

        $compliance->severity_ai     = $sev;
        $compliance->description_ai  = (string) ($decoded['description'] ?? '');
        $compliance->remediation_ai  = (string) ($decoded['remediation'] ?? '');
        $compliance->ai_status       = 'ready';
        $compliance->ai_generated_at = now();
        $compliance->save();
    }

     public function index(Request $request){
          abort_unless($this->canViewCompliance(), 403, 'Unauthorized access'); // audit run-5 W6
          $page_title = 'Compliance';
        $resort = $this->resort;
        $resortId = $resort->resort_id;
            $positions = ResortPosition::where('resort_id', $resort->resort_id)->where('status', 'active')->get();
               $departments = ResortDepartment::where('resort_id', $resort->resort_id)->where('status', 'active')->get();

          // Summary strip + filter chips — cheap aggregate counts over the
          // same "active breach" scope as list()'s base query (resort,
          // Dismissal_status=Pending, employee belongs to this resort).
          // Presentation-only: no change to how breaches are detected or
          // generated, just grouped counts for the header cards/chips.
          [$complianceSummary, $complianceChips] = $this->complianceCounts($resortId);

          // Last compliance check: the manual run stamps the cache; rows
          // also come from scheduled commands, so fall back to the newest row.
          $lastCheckAt = Cache::get("compliance:last_run:{$resortId}")
               ?? Compliance::where('resort_id', $resortId)->max('reported_on');

          // Wave C 2b: deterministic risk scores + "top risks this week" (AI phrasing queued, computed until then).
          $riskCard = \App\Services\Compliance\RiskScore::card((int) $resortId,
               $this->complianceBaseQuery($resortId)->with(['employee.department', 'employee.resortAdmin'])->get());

            return view('resorts.people.compliance.list', compact('positions', 'departments', 'page_title', 'complianceSummary', 'complianceChips', 'lastCheckAt', 'riskCard'));

     }

     /** KPI counts as JSON, for refreshing the header after dismiss/run. */
     public function counts()
     {
          abort_unless($this->canViewCompliance(), 403, 'Unauthorized access'); // audit run-5 W6
          [$summary, $chips] = $this->complianceCounts($this->resort->resort_id);
          return response()->json(['success' => true, 'open_count' => $chips['all'], 'summary' => $summary, 'chips' => $chips]);
     }

     /** Past reminders (HR bell notifications sent by the compliance check) for one issue of this resort, newest first. */
     public function reminders($id)
     {
          abort_unless($this->canViewCompliance(), 403, 'Unauthorized access');
          $resortId = $this->resort->resort_id;
          $compliance = Compliance::where('resort_id', $resortId)->findOrFail((int) $id);
          if (!\Illuminate\Support\Facades\Schema::hasTable('compliance_reminders')) {
               return response()->json(['success' => true, 'data' => []]);
          }
          $rows = DB::table('compliance_reminders as r')
               ->leftJoin('employees as e', function ($j) use ($resortId) {
                    $j->on('e.id', '=', 'r.sent_to')->where('e.resort_id', $resortId);
               })
               ->leftJoin('resort_admins as ta', 'ta.id', '=', 'e.Admin_Parent_id')
               ->leftJoin('resort_admins as ba', function ($j) use ($resortId) {
                    $j->on('ba.id', '=', 'r.sent_by')->where('ba.resort_id', $resortId);
               })
               ->where('r.resort_id', $resortId)
               ->where('r.compliance_id', $compliance->id)
               ->orderByDesc('r.sent_at')->limit(50)
               ->get(['r.sent_at', 'ta.first_name as to_first', 'ta.last_name as to_last', 'ba.first_name as by_first', 'ba.last_name as by_last']);
          return response()->json(['success' => true, 'data' => $rows->map(fn ($r) => [
               'sent_at' => Carbon::parse($r->sent_at)->format('d M Y, H:i'),
               'sent_to' => trim($r->to_first . ' ' . $r->to_last) ?: 'HR',
               'sent_by' => trim($r->by_first . ' ' . $r->by_last) ?: 'Automatic check',
          ])]);
     }

     /** Record that the compliance check notified HR about this issue (shown as the issue's reminder history). */
     private function logReminder($compliance, $notifyPerson): void
     {
          if ($compliance && $notifyPerson) {
               Compliance::logReminder($compliance->id, $compliance->resort_id, [$notifyPerson->id], $this->resort->id ?? null);
          }
     }

     /** Audit run-5 W6: compliance breaches name employees, documents and pay issues — HR, or a position granted the page. */
     private function canViewCompliance(): bool
     {
          return Common::canManageEmployeeRecords()
               || Common::checkRouteWisePermission('people.compliance.index', config('settings.resort_permissions.view'));
     }

     private function complianceCounts($resortId): array
     {
          $base = $this->complianceBaseQuery($resortId);
          $moduleCounts = (clone $base)->select('module_name', DB::raw('count(*) as cnt'))
               ->groupBy('module_name')->pluck('cnt', 'module_name');
          $ruleCounts = (clone $base)->select('compliance_breached_name', DB::raw('count(*) as cnt'))
               ->groupBy('compliance_breached_name')->pluck('cnt', 'compliance_breached_name');
          $totalCount        = (clone $base)->count();
          $criticalCount     = (clone $base)->where('severity_ai', 'Critical')->count();
          $employeesAffected = (clone $base)->distinct()->count('employee_id');

          $complianceSummary = [
               'critical'  => $criticalCount,
               'employees' => $employeesAffected,
               'rules'     => $ruleCounts->count(),
               'modules'   => $moduleCounts->count(),
          ];
          $complianceChips = [
               'all'      => $totalCount,
               'critical' => $criticalCount,
               'rules'    => $ruleCounts,
               'modules'  => $moduleCounts,
          ];
          return [$complianceSummary, $complianceChips];
     }

     /**
      * Base "active breach" scope shared by index()'s summary/chip counts
      * and list()'s table query: this resort, not yet dismissed, employee
      * verified to belong to the same resort (cross-resort data guard).
      */
     private function complianceBaseQuery($resortId)
     {
          return Compliance::where('resort_id', $resortId)
               ->where('Dismissal_status', 'Pending')->notSnoozed()
               ->whereHas('employee', function ($q) use ($resortId) {
                    $q->where('resort_id', $resortId)->whereHas('resortAdmin');
               });
     }

     // List Page
     public function list(Request $request){
          abort_unless($this->canViewCompliance(), 403, 'Unauthorized access'); // audit run-5 W6
          $resort = $this->resort;
          $resortId = $resort->resort_id;
          $positions = ResortPosition::where('resort_id', $resortId)->where('status', 'active')->get();
          $departments = ResortDepartment::where('resort_id', $resortId)->where('status', 'active')->get();
          // Constrain the eager-loaded employee to the SAME resort so that
          // even if a compliance row was created with an employee_id from
          // another resort (data bug), the relationship returns null and
          // the row gets filtered out by the whereHas() guard below.
          // Without this, the employee_name / profile picture / Emp_id
          // shown for the compliance row could come from a DIFFERENT
          // resort's employee — the reported "other resort data" leak.
          $query = Compliance::where('resort_id', $resortId)->with([
               'employee' => function ($q) use ($resortId) {
                    $q->where('resort_id', $resortId)->with(['resortAdmin', 'position']);
               },
          ]);
          if ($request->searchTerm != null) {
               $searchTerm = $request->searchTerm;

               $query->whereHas('employee', function ($q) use ($request, $searchTerm) {   
                    $q->whereHas('resortAdmin', function ($Qname) use ($searchTerm) {
                         $Qname->where('id', 'LIKE', "%{$searchTerm}%")
                              ->orWhere('first_name', 'LIKE', "%{$searchTerm}%")     
                              ->orWhere('last_name', 'LIKE', "%{$searchTerm}%")
                              ->orWhere(DB::raw("CONCAT(first_name, ' ', last_name)"), 'LIKE', "%{$searchTerm}%");
                    });
               });
          }
          if ($request->status != null) {
               $query->where('status', $request->status);
          }

          if ($request->filled('module_name')) {
               $query->whereIn('module_name', (array) $request->module_name);
          }

          if ($request->filled('compliance_breached_name')) {
               $query->whereIn('compliance_breached_name', (array) $request->compliance_breached_name);
          }

          // Filter chip: "Critical" — same severity_ai field the
          // Description column badges off of. Presentation filter only,
          // mirrors the existing status/module_name/compliance_breached_name
          // params above.
          if ($request->severity != null) {
               $query->where('severity_ai', $request->severity);
          }
          // whereHas restricts the result to rows whose employee belongs to
          // THIS resort. Belt-and-braces with the eager-load constraint
          // above — together they ensure rows with cross-resort
          // employee_id don't appear AND no cross-resort employee data is
          // hydrated.
          $compliances = $query
               ->whereHas('employee', function ($q) use ($resortId) {
                    $q->where('resort_id', $resortId)->whereHas('resortAdmin');
               })
               ->where("Dismissal_status", "Pending")->notSnoozed()
               // Order so the most recently AI-regenerated rows surface
               // at the top. HR clicks "Regenerate AI" → the 15 rows
               // just processed now sit at positions 1-15 in the list,
               // making the batch trivially visible. Rows never enriched
               // (ai_generated_at NULL) drop to the bottom — they don't
               // outrank a freshly regenerated row in the list.
               ->orderByRaw('ai_generated_at IS NULL ASC')
               ->orderByDesc('ai_generated_at')
               ->orderByDesc('id')
               ->get();

          if ($request->ajax()) 
          {
               $defaultPhoto = url(config('settings.default_picture'));
               $photos = Common::getResortUserPicturesBatch($compliances->pluck('employee.Admin_Parent_id')->all());
               $photoOf = function ($compliance) use ($photos, $defaultPhoto) {
                    $p = $photos[$compliance->employee?->Admin_Parent_id] ?? '';
                    return $p === $defaultPhoto ? '' : $p;
               };
               $edit_class = '';
               if (!Common::canManageEmployeeRecords())
               {
                    $edit_class = 'd-none';
               }
               $riskScores = \App\Services\Compliance\RiskScore::score((int) $resortId, $compliances);
               return datatables()->of($compliances)
                    ->addColumn('risk', fn ($c) => $riskScores[$c->id]['score'] ?? 0)
                    ->addIndexColumn()  // This adds the DT_RowIndex column
                    // Rule name + severity badge together — severity reads
                    // as a property of the rule that fired, not something
                    // buried inside the Description cell.
                    ->editColumn('compliance_breached_name', function ($compliance) {
                         $sev = trim((string) ($compliance->severity_ai ?? ''));
                         $html = '<div class="cc-rule-name">' . e($compliance->compliance_breached_name) . '</div>';
                         if ($sev !== '') {
                              $badgeClass = ($sev === 'Critical') ? 'cc-badge--crit' : 'cc-badge--warn';
                              $html .= '<span class="cc-badge cc-rule-badge ' . $badgeClass . '">' . e($sev) . '</span>';
                         }
                         return $html;
                    })
                    ->addColumn('employee_id', function ($compliance) {
                         return $compliance->employee ? $compliance->employee->Emp_id : '-';
                    })
                    // Flat fields for the redesigned page (no HTML parsing).
                    ->addColumn('rule_name', fn ($c) => $c->compliance_breached_name)
                    ->addColumn('employee_db_id', fn ($c) => $c->employee?->id)
                    ->addColumn('employee_full_name', fn ($c) => $c->employee?->resortAdmin?->full_name ?? '')
                    ->addColumn('position_title', fn ($c) => $c->employee?->position?->position_title ?? '')
                    ->addColumn('gender', fn ($c) => $c->employee?->resortAdmin?->gender ?? '')
                    ->addColumn('photo', $photoOf)
                    ->addColumn('employee_name', function ($compliance) use ($photoOf) {
                         if (!$compliance->employee) {
                              return '<span class="text-danger">-</span>';
                         }
                         $name = e($compliance->employee->resortAdmin->full_name ?? 'N/A');

                         // Real profile photo when the employee has one; empty
                         // otherwise (the page draws the fallback avatar).
                         $photo = $photoOf($compliance);
                         $avatarHtml = $photo !== '' ? '<img src="' . e($photo) . '" alt="' . e($name) . '">' : '';

                         $roleLine = trim((string) optional($compliance->employee->position)->position_title);

                         return '
                         <div class="cc-emp">
                              <div class="cc-emp-avatar">' . $avatarHtml . '</div>
                              <div class="cc-emp-info">
                                   <div class="cc-emp-name">' . e($name) . '</div>'
                                   . ($roleLine !== '' ? '<div class="cc-emp-role">' . e($roleLine) . '</div>' : '') .
                              '</div>
                         </div>';
                    })
                    ->addColumn('reported_on', function ($compliance) {
                         if (!$compliance->reported_on) {
                              return '<span class="cc-muted">N/A</span>';
                         }
                         $c = Carbon::parse($compliance->reported_on);
                         return '<div class="cc-reported"><div>' . $c->format('d M Y') . '</div><div class="cc-muted">' . $c->format('H:i') . '</div></div>';
                    })
                    // Render the description column with the AI enrichment
                    // when present: AI explanation (statute reference
                    // bolded) + the suggested remediation. Falls back to
                    // the original hardcoded `description` whenever the AI
                    // field is empty (rule fired but enrichment failed, or
                    // the row pre-dates the migration). The severity badge
                    // itself now lives on the Rule Breached column instead
                    // of here (see compliance_breached_name editColumn).
                    ->editColumn('description', function ($compliance) {
                         $aiDesc = trim((string) ($compliance->description_ai ?? ''));
                         $hard   = (string) $compliance->description;
                         if ($aiDesc === '') {
                              return '<div class="cc-desc"><div class="cc-desc-text">' . e($hard) . '</div></div>';
                         }

                         // Normalise the "§" section-symbol variant the AI
                         // sometimes uses ("§59...") to the word form
                         // ("Section 59...") so the column reads in plain
                         // English rather than legal shorthand.
                         $aiDesc = preg_replace('/§\s?(\d)/', 'Section $1', $aiDesc);

                         // Bold the statute reference when the AI text names
                         // one (e.g. "Article 28 of the Employment Act
                         // 2008"). Operates on the already-escaped string,
                         // so this only wraps matched text in <strong>, it
                         // never introduces unescaped input.
                         $violationHtml = preg_replace(
                              '/((?:Article|Section|Clause|Regulation)\s+\d+[A-Za-z]?(?:\s+of\s+the\s+[A-Za-z ]+?(?:Act|Regulation|Law)(?:\s+\d{4})?)?)/',
                              '<strong>$1</strong>',
                              e($aiDesc)
                         );

                         $html  = '<div class="cc-desc">';
                         $html .= '<div class="cc-desc-text">' . $violationHtml . '</div>';
                         $rem   = trim((string) ($compliance->remediation_ai ?? ''));
                         if ($rem !== '') {
                              $html .= '<div class="cc-fix">' . self::AI_SPARK_SVG . '<span><span class="cc-fix-label">Suggested fix:</span> ' . e($rem) . '</span></div>';
                         }
                         $html .= '</div>';
                         return $html;
                    })
                    // Issue panel: the rule's own text (figures for before/after) and, for Minimum Wage, the pay it was judged on.
                    ->addColumn('rule_text', fn ($compliance) => (string) $compliance->description)
                    ->addColumn('pay', fn ($compliance) => trim((string) $compliance->compliance_breached_name) === 'Minimum Wage' && $compliance->employee
                         ? ['amt' => (float) $compliance->employee->basic_salary, 'cur' => (string) $compliance->employee->basic_salary_currency]
                         : null)
                    ->addColumn('status', function ($compliance) {
                         if($compliance->status =="")
                         {
                              $status = 'Breached';
                              $cls = 'cc-badge--warn';

                         }
                         elseif($compliance->status =="Breached")
                         {
                              $status = 'Breached';
                              $cls = 'cc-badge--warn';

                         }
                         else
                         {
                              $status = 'Resolved';
                              $cls = 'cc-badge--ok';

                         }

                         return '<span class="cc-badge ' . $cls . '">' . $status . '</span>';

                    })
                    ->addColumn('action', function ($compliance) use ($edit_class) {  // Changed from 'actions' to 'action'
                         // No "Resolve" flow exists yet in this controller
                         // (rows only auto-flip to Resolved after 30 stale
                         // days — see resolveStaleBreaches()); keeping only
                         // Dismiss per guardrail rather than wiring a button
                         // to nothing.
                         $actions = '<div class="cc-actions">';
                         if($edit_class != '') {
                              $actions .= '<span class="cc-btn cc-btn--outline disabled">—</span>';
                         }else{
                              $actions .= '<a href="javascript::void(0)" data-id="'.base64_encode($compliance->id).'" class="cc-btn cc-btn--outline dismmisal '.$edit_class.'">Dismiss</a>';
                         }
                         $actions .= '</div>';
                         return $actions;
                    })
                    // Allow the enriched HTML cells (avatar block, badges,
                    // suggested-fix callout, action button) through
                    // unescaped. All dynamic text inside is already run
                    // through e() in each column closure, so the HTML the
                    // DataTable sees is safe.
                    ->rawColumns(['employee_name','status', 'action', 'description', 'reported_on', 'compliance_breached_name'])
                    // Stamp the compliance row id onto the <tr> as
                    // data-compliance-id so the post-regenerate JS can
                    // flash newly-processed rows green.
                    ->setRowAttr([
                        'data-compliance-id' => fn ($c) => (int) $c->id,
                    ])
                    // SERVER-SIDE freshness flag: any row whose AI was
                    // (re)generated in the last 30 minutes gets the
                    // ai-fresh-row class. This keeps the "NEW" pill +
                    // green left border visible across pagination, page
                    // refreshes, and pure DataTables redraws — the
                    // JS-only flash dies on the first redraw, this
                    // doesn't. Window is 30 min because HR who clicks
                    // Regenerate and steps away for coffee should still
                    // see what they processed when they come back.
                    ->setRowClass(function ($c) {
                        if (!$c->ai_generated_at) return '';
                        try {
                            $age = Carbon::parse($c->ai_generated_at);
                            return $age->gte(now()->subMinutes(30)) ? 'ai-fresh-row' : '';
                        } catch (\Throwable $e) {
                            return '';
                        }
                    })
                    // Whitelist the JSON. Without this yajra serialises the
                    // loaded employee + resort_admin models whole (password
                    // hash, email, phone, ...) into every row.
                    ->only([
                         'DT_RowIndex', 'id', 'compliance_breached_name', 'rule_name', 'severity_ai', 'module_name',
                         'description', 'remediation_ai', 'reported_on', 'status', 'action', 'created_at', 'rule_text', 'pay.amt', 'pay.cur', 'risk',
                         'employee_id', 'employee_name', 'employee_db_id', 'employee_full_name', 'position_title',
                         'gender', 'photo',
                         // Minimal nested shape kept for the redesigned page, which reads these paths.
                         'employee.id', 'employee.Emp_id',
                         'employee.resort_admin.first_name', 'employee.resort_admin.last_name', 'employee.resort_admin.gender',
                         'employee.position.position_title',
                    ])
                    ->make(true);
          }    
          
     }
     

     public function checkCompliance(Request $request){
          if (!$this->resort) {
               abort(403, 'Unauthorized access');
          }
          // Unlike regenerateAi()/runAnomalyScan() in this same file, this
          // route previously had no permission gate at all — any logged-in
          // resort-admin could trigger the full rules engine run.
          if (Common::checkRouteWisePermission('people.compliance.index', config('settings.resort_permissions.create')) == false) {
               abort(403, 'Unauthorized access');
          }
          $this->runChecks();

          if ($request->expectsJson()) {
               return response()->json([
                    'success'    => true,
                    'open_count' => $this->complianceBaseQuery($this->resort->resort_id)->count(),
               ]);
          }

          return redirect()->route('people.compliance.index')->with('success', 'Compliance checks completed successfully.');
     }

     /**
      * The rules engine for $this->resort (the signed-in resort admin). Shared by the "Run compliance check" button and
      * the nightly `compliance:run-nightly` command, which signs in as the resort's HR person first.
      */
     public function runChecks(): void
     {
          $resort = $this->resort;

          // Reset the per-run active-breach tracker. Every breach re-detected
          // below records its key; resolveStaleBreaches() at the end closes any
          // auto-resolvable breach NOT re-detected (i.e. now fixed).
          $this->activeBreachKeys = [];

          $today = Carbon::today()->format('Y-m-d');

          ['MVR' => $minWageMVR, 'USD' => $minWageUSD] = self::minWage($resort->resort_id);
          $notify_person = Employee::where('resort_id', $resort->resort_id)->where('rank','3')->first();
          if (!$notify_person)
          {
               // Fall back to the HR department's HOD/EXCOM — NOT just any
               // rank-2 HOD in the resort, which was leaking Compliance
               // notifications to unrelated departments (e.g. Food & Beverage).
               $notify_person = Common::FindResortHR($resort->resort_id);
          }
          // A resort with no HR person still gets its breaches recorded; only the bell notification is skipped.

          
               // Payroll Service Charges Start
               // Get last month's date range
               $lastMonth = Carbon::now()->subMonth();
               $startOfLastMonth = $lastMonth->copy()->startOfMonth()->format('Y-m-d');
               $endOfLastMonth = $lastMonth->copy()->endOfMonth()->format('Y-m-d');
                  
               // Fetch payroll data for last month
               // WP9 — the un-grouped orWhereBetween below let the OR branch
               // escape the resort_id scope entirely (matching any resort's
               // payroll whose end_date fell in the window); grouped now,
               // and payroll_category added so a Casual run doesn't get
               // picked up for this Permanent-payroll compliance check.
               $payrollData = Payroll::where('resort_id', $resort->resort_id)
                    ->where('payroll_category', 'Permanent')
                    ->where(function ($q) use ($startOfLastMonth, $endOfLastMonth) {
                        $q->whereBetween('start_date', [$startOfLastMonth, $endOfLastMonth])
                          ->orWhereBetween('end_date', [$startOfLastMonth, $endOfLastMonth]);
                    })
                    ->first();

               if($payrollData) 
               {
                    $payroll_service_charges = PayrollServiceCharge::where('payroll_id', $payrollData->id)->get();
                    foreach ($payroll_service_charges as $payroll) 
                    {
                         $employee           =  Employee::where('id', $payroll->employee_id)->where('resort_id', $resort->resort_id)->first();
                         $grade              =  Common::resolveEmpGrade($resort->resort_id, $employee->rank, $employee->benefit_grid_level);
                         $resortBenifitsGrid =  ResortBenifitGrid::where('resort_id', $resort->resort_id)->where('emp_grade', $grade)->where('service_charge', '1')->where('status','Active')->first();
                         
                         if($resortBenifitsGrid && $payroll->service_charge_amount > 0) 
                         {
                             
                                   $row = $this->createComplianceOncePerDay([
                                        'resort_id' => $resort->resort_id,
                                        'employee_id' => $employee->id,
                                        'module_name' => 'Payroll Compliance',
                                        'compliance_breached_name' => 'Service Charge Compliance',
                                        'description' => "Employee " . $employee->resortAdmin->full_name . " is eligible for service charge but receiving less than the required amount. Expected: " . $resortBenifitsGrid->service_charge_amount . ", Received: " . $payroll->service_charge_amount,
                                        'reported_on' => Carbon::now(),
                                        'status' => 'Breached'
                                   ]);
                                   if ($row) {
                                   $this->enrichComplianceWithAi($row, [
                                        'grade'           => $grade,
                                        'expected_amount' => (float) $resortBenifitsGrid->service_charge_amount,
                                        'received_amount' => (float) $payroll->service_charge_amount,
                                        'payroll_period'  => $startOfLastMonth . ' to ' . $endOfLastMonth,
                                   ]);
                                   if ($notify_person) event(new ResortNotificationEvent(Common::nofitication(
                                        $this->resort->resort_id,
                                        10,
                                        'Service Charge Compliance',
                                        "Employee " . $employee->resortAdmin->full_name . " is eligible for service charge but receiving less than the required amount. Expected: " . $resortBenifitsGrid->service_charge_amount . ", Received: " . $payroll->service_charge_amount,
                                        0,
                                        $notify_person->id,
                                        'Service Charge Compliance'
                                   )));
                                   $this->logReminder($row, $notify_person);
                                   }
                         }
                    }
               }
               // Payroll Service Charges Start





               // Incident Compliance Start
               $incidentData = Incidents::where('resort_id', $resort->resort_id)->where('status','Reported')->get();
               foreach ($incidentData as $incident) 
               {
                    
               }
               

               // Probation Compliance start
               $probationData = Employee::where('resort_id', $resort->resort_id)->where('status', 'Active')->whereIn('probation_status', ['Active','Extended'])->get();
               // Was `if (isEmpty())` around this loop, so the rule never ran.
               if($probationData->isNotEmpty())
               {
                    foreach ($probationData as $probation) 
                    {
                         // Without both dates there is no probation length to judge
                         // (Carbon::parse(null) would silently mean "today").
                         if (empty($probation->joining_date) || empty($probation->probation_end_date)) {
                              continue;
                         }
                         $probationEndDate = Carbon::parse($probation->probation_end_date);
                         $probationStartDate = Carbon::parse($probation->joining_date);

                         // Calculate the difference in months (shown in the message)
                         $probationMonths = round((int) $probationStartDate->diffInMonths($probationEndDate, true), 1);

                         // Check if probation period is more than the policy maximum (default 3 calendar months)
                         $maxProbation = (int) PolicyResolver::get('compliance.max_probation_months', null, null, $resort->resort_id);
                         if ($probationEndDate->gt($probationStartDate->copy()->addMonths($maxProbation)) && $probation->probation_status == 'Active') {
                              $row = $this->createComplianceOncePerDay([
                                   'resort_id' => $resort->resort_id,
                                   'employee_id' => $probation->id,
                                   'module_name' => 'Probation',
                                   'compliance_breached_name' => 'Extended Probation Period',
                                   'description' => "Probation period for " . optional($probation->resortAdmin)->full_name . "(" . optional($probation->position)->position_title . ') is set to ' . $probationMonths . ' months. Reduce to comply with the ' . $maxProbation . '-month maximum',
                                   'reported_on' => Carbon::now(),
                                   'status' => 'Breached'
                              ]);
                              if ($row) {
                              $this->enrichComplianceWithAi($row, [
                                   'position'           => optional($probation->position)->position_title,
                                   // employees dates are plain strings (no casts) — format the parsed Carbon values.
                                   'joining_date'       => $probationStartDate->format('Y-m-d'),
                                   'probation_end_date' => $probationEndDate->format('Y-m-d'),
                                   'probation_months'   => $probationMonths,
                                   'probation_status'   => $probation->probation_status,
                              ]);

                              if ($notify_person) event(new ResortNotificationEvent(Common::nofitication(
                                   $this->resort->resort_id,
                                   10,
                                   'Extended Probation Period',
                                   "Probation period for " . optional($probation->resortAdmin)->full_name . "(" . optional($probation->position)->position_title . ") is set to " . $probationMonths . " months. Reduce to comply with the 3-month maximum",
                                   0,
                                   $notify_person->id,
                                   'Probation'
                              )));
                              $this->logReminder($row, $notify_person);
                              }

                         }
                    }
               }
               // Probation Compliance End

                    // OverTime Agreement Compliance Start
              
               $overtimeData = Employee::where('resort_id', $resort->resort_id)
                         ->where('status', 'Active')
                         ->get();
               if($overtimeData->isNotEmpty())
               {
                    foreach ($overtimeData as $overtime) 
                    {
                         $grade = Common::resolveEmpGrade($resort->resort_id, $overtime->rank, $overtime->benefit_grid_level);
                         $resortBenifitsGrid = ResortBenifitGrid::where('resort_id', $resort->resort_id)->where('emp_grade', $grade)->where('status','Active')
                              ->where('overtime', '!=','yes')
                              ->first();

                         $attendance = ParentAttendace::where('resort_id',$resort->resort_id)->where('Emp_id', $overtime->id)
                              ->whereDate('date', $today)
                              ->where('CheckingTime', '!=', null)
                              ->where('status', 'Present')
                              ->where('OverTime', '!=', null)
                              ->first();

                         if ($resortBenifitsGrid && $attendance) {
                              $row = $this->createComplianceOncePerDay([
                                   'resort_id' => $resort->resort_id,
                                   'employee_id' => $overtime->id,
                                   'module_name' => ' Overtime  Agreement',
                                   'compliance_breached_name' => 'Overtime Agreement Lacked',
                                   'description' => "Overtime logged for " . $overtime->resortAdmin->full_name . "(" . $overtime->position->position_title . ') but employment agreement lacks overtime terms. Update contract or adjust hours',
                                   'reported_on' => Carbon::now(),
                                   'status' => 'Breached'
                              ]);
                              if ($row) {
                              $this->enrichComplianceWithAi($row, [
                                   'position'           => optional($overtime->position)->position_title,
                                   'grade'              => $grade,
                                   'overtime_logged_at' => $today,
                              ]);

                              if ($notify_person) event(new ResortNotificationEvent(Common::nofitication(
                                   $this->resort->resort_id,
                                   10,
                                   'Overtime Agreement Lacked',
                                   "Overtime logged for " . $overtime->resortAdmin->full_name . "(" . $overtime->position->position_title . ") but employment agreement lacks overtime terms. Update contract or adjust hours",
                                   0,
                                   $notify_person->id,
                                   'Overtime Agreement Lacked'
                              )));
                              $this->logReminder($row, $notify_person);
                              }
                         }

                    }
               }
                    // OverTime Compliance End



                    // Senior HR and Management start
                    $total_employees = Employee::where('resort_id', $resort->resort_id)->where('status', 'Active')->get();
                    $total_employees_count = $total_employees->count();
                    if($total_employees_count > (int) PolicyResolver::get('compliance.senior_hr_min_headcount', null, null, $resort->resort_id))
                    {
                         // Raw rank=3 excluded HR employees whose actual rank
                         // isn't literally 3 (e.g. HR-department HOD/EXCOM).
                         $seniorHR = Employee::whereIn('id', Common::getResortHrEmployeeIds($resort->resort_id))->first();
                        
                         if ($seniorHR && !Common::isLocal($seniorHR)) {
                              $row = $this->createComplianceOncePerDay([
                                   'resort_id' => $resort->resort_id,
                                   'employee_id' => $seniorHR->id,
                                   'module_name' => 'Senior HR and Management ',
                                   'compliance_breached_name' => 'Senior HR Non-Maldivian',
                                   'description' => "Senior HR and Management position at " . $resort->resort_name . " should be held by a Maldivian. Current  holder is " . $seniorHR->resortAdmin->full_name . "(" . $seniorHR->position->position_title . ')',
                                   'reported_on' => Carbon::now(),
                                   'status' => 'Breached'
                              ]);
                              if ($row) {
                              $this->enrichComplianceWithAi($row, [
                                   'position'       => optional($seniorHR->position)->position_title,
                                   'nationality'    => $seniorHR->nationality,
                                   'rank'           => $seniorHR->rank,
                                   'resort_name'    => $resort->resort_name,
                                   'total_employees'=> $total_employees_count,
                              ]);

                              if ($notify_person) event(new ResortNotificationEvent(Common::nofitication(
                                   $this->resort->resort_id,
                                   10,
                                   'Senior HR Non-Maldivian',
                                  "Senior HR and Management position at " . $resort->resort_name . " should be held by a Maldivian. Current  holder is " . $seniorHR->resortAdmin->full_name . "(" . $seniorHR->position->position_title . ")",
                                   0,
                                   $notify_person->id,
                                   'Senior HR and Management'
                              )));
                              $this->logReminder($row, $notify_person);
                              }
                         }

                         // Management positions should be at least N% Maldivian.
                         // Threshold sourced from Common::getResortLocalRatioTarget,
                         // which prefers the PER-RESORT value from
                         // manningandbudgeting_configfiles.local (set on
                         // /resort/budget/config) and falls back to the
                         // system-wide config. Same helper as the WP
                         // dashboard chip — guaranteed to agree.
                         $localRatioMin = (float) Common::getResortLocalRatioTarget($resort->resort_id);
                         $localRatioFraction = $localRatioMin / 100;
                         $localRatioLabel    = rtrim(rtrim(number_format($localRatioMin, 1), '0'), '.');

                         $managementEmployees = Employee::where('resort_id', $resort->resort_id)
                              ->where('rank',1)
                              ->where('status', 'Active')
                              ->get();

                         $managementCount = $managementEmployees->count();
                         $maldivianCount = $managementEmployees->filter(fn ($e) => Common::isLocal($e))->count();
                         // Already a collection — `->get()` here (no key) crashed every resort with more than 50 active employees.
                         $NonMaldivian = $managementEmployees->filter(fn ($e) => !Common::isLocal($e))->whereIn('rank', ['3','1']);

                         if ($maldivianCount < ($managementCount * $localRatioFraction)) {
                              $breachDesc = "Management positions at " . $resort->resort_name . " should have at least {$localRatioLabel}% Maldivian representation. Current ratio is " . $maldivianCount . "/" . $managementCount;
                              $row = $this->createComplianceOncePerDay([
                                   'resort_id' => $resort->resort_id,
                                   'module_name' => 'Senior HR and Management',
                                   'compliance_breached_name' => 'Management Non-Maldivian',
                                   'description' => $breachDesc,
                                   'reported_on' => Carbon::now(),
                                   'status' => 'Breached'
                              ]);
                              if ($row) {
                              $this->enrichComplianceWithAi($row, [
                                   'resort_name'        => $resort->resort_name,
                                   'management_count'   => $managementCount,
                                   'maldivian_count'    => $maldivianCount,
                                   'required_ratio_pct' => $localRatioMin,
                                   'current_ratio_pct'  => $managementCount > 0 ? round(($maldivianCount / $managementCount) * 100, 1) : 0,
                              ]);

                              if ($notify_person) event(new ResortNotificationEvent(Common::nofitication(
                                   $this->resort->resort_id,
                                   10,
                                   'Management Non-Maldivian',
                                   $breachDesc,
                                   0,
                                   $notify_person->id,
                                   'Senior HR and Management'
                              )));
                              $this->logReminder($row, $notify_person);
                              }
                         }

                         foreach ($NonMaldivian as $nonMaldivian) {
                              $row = $this->createComplianceOncePerDay([
                                   'resort_id' => $resort->resort_id,
                                   'employee_id' => $nonMaldivian->id,
                                   'module_name' => 'Senior HR and Management',
                                   'compliance_breached_name' => 'Management Non-Maldivian',
                                   'description' => "Management position at " . $resort->resort_name .
                                   " should be held by a Maldivian. Current holder is " . $nonMaldivian->resortAdmin->full_name . "(" . $nonMaldivian->position->position_title . ')',
                                   'reported_on' => Carbon::now(),
                                   'status' => 'Breached'
                              ]);
                              if ($row) {
                              $this->enrichComplianceWithAi($row, [
                                   'position'      => optional($nonMaldivian->position)->position_title,
                                   'nationality'   => $nonMaldivian->nationality,
                                   'rank'          => $nonMaldivian->rank,
                                   'resort_name'   => $resort->resort_name,
                              ]);

                              if ($notify_person) event(new ResortNotificationEvent(Common::nofitication(
                                   $this->resort->resort_id,
                                   10,
                                   'Management Non-Maldivian',
                                   "Management position at " . $resort->resort_name .
                                   " should be held by a Maldivian. Current holder is " . $nonMaldivian->resortAdmin->full_name . "(" . $nonMaldivian->position->position_title . ")",
                                   0,
                                   $notify_person->id,
                                   'Senior HR and Management'
                              )));
                              $this->logReminder($row, $notify_person);
                              }
                         }
                    }
                    // Senior HR and Management end
                    

                    // Pension Compliance start
               // WP9 — same grouping + payroll_category fix as the Senior
               // HR and Management check above.
               $payrollData = Payroll::where('resort_id', $resort->resort_id)
                    ->where('payroll_category', 'Permanent')
                    ->where(function ($q) use ($startOfLastMonth, $endOfLastMonth) {
                        $q->whereBetween('start_date', [$startOfLastMonth, $endOfLastMonth])
                          ->orWhereBetween('end_date', [$startOfLastMonth, $endOfLastMonth]);
                    })
                    ->first();
               if($payrollData)
               {
                    $payrollDeductions = PayrollDeduction::where('payroll_id', $payrollData->id)->get();
                    foreach(  $payrollDeductions as $deduction) 
                    {
                         $employee = Employee::where('id', $deduction->employee_id)->where('resort_id', $resort->resort_id)->first();
                         if ($employee) {
                              $grade = Common::resolveEmpGrade($resort->resort_id, $employee->rank, $employee->benefit_grid_level);
                              // Calculate age from date of birth
                              if ($employee->dob) {
                                         try {
                                            $age = Carbon::createFromFormat('d/m/Y', $employee->dob)->age;
                                        } catch (\Exception $e) {
                                            // If parsing fails, try another common format
                                            try {
                                                $age = Carbon::parse($employee->dob)->age;
                                            } catch (\Exception $e) {
                                                $age = 0; // Default value if parsing fails
                                            }
                                        }
                                        
                                        // Check if employee is eligible for pension (between 16 and 65 years)
                                        if ($age >= 16 && $age <= 65) {
                                             
                                             $basicSalary = $employee->basic_salary;
                                             $sevenPercentOfSalary = $basicSalary * (PolicyResolver::get('payroll.pension_employee_rate', $employee) / 100);
                                             
                                             if ($deduction->pension < $sevenPercentOfSalary) {
                                                  $row = $this->createComplianceOncePerDay([
                                                       'resort_id' => $resort->resort_id,
                                                       'employee_id' => $employee->id,
                                                       'module_name' => 'Pension Compliance',
                                                       'compliance_breached_name' => 'Pension Deduction Below 7%',
                                                       'description' => "Employee " . $employee->resortAdmin->full_name . " is eligible for pension (age " . $age . " years). Pension deduction is below the required 7% of basic salary (" . $basicSalary . ").",
                                                       'reported_on' => Carbon::now(),
                                                       'status' => 'Breached'
                                                  ]);
                                                  if ($row) {
                                                  $this->enrichComplianceWithAi($row, [
                                                       'age'                => $age,
                                                       'basic_salary'       => (float) $basicSalary,
                                                       'required_pension'   => (float) round($sevenPercentOfSalary, 2),
                                                       'actual_pension'     => (float) $deduction->pension,
                                                       'payroll_period'     => $startOfLastMonth . ' to ' . $endOfLastMonth,
                                                  ]);

                                                  if ($notify_person) event(new ResortNotificationEvent(Common::nofitication(
                                                       $this->resort->resort_id,
                                                       10,
                                                       'Pension Compliance',
                                                       "Employee " . $employee->resortAdmin->full_name . " is eligible for pension (age " . $age . " years). Pension deduction is below the required 7% of basic salary (" . $basicSalary . ").",
                                                       0,
                                                       $notify_person->id,
                                                       'Pension Deduction Below 7%'
                                                  )));
                                                  $this->logReminder($row, $notify_person);
                                                  }
                                             }
                                        }
                              }
                         }
                    }
               }
                    // Pension Compliance end


               // Without a Workforce Planning ratio config only the expat-local ratio
               // rule is skipped (xpat/local 0 fails its guard below). Was: return
               // here, which silently skipped every later rule (minimum wage,
               // breaks, weekly hours, visas, TIN…) for such resorts.
               $ManningandbudgetingConfigfiles = ManningandbudgetingConfigfiles::where('resort_id', $resort->resort_id)->first();
               $xpat = $ManningandbudgetingConfigfiles->xpat ?? 0;
               $local = $ManningandbudgetingConfigfiles->local ?? 0;

               // Get counts
               $totalEmployees = Employee::where('resort_id', $resort->resort_id)->count();
               $expatCount = Employee::where('resort_id', $resort->resort_id)
                    ->where('residency_type', 'expat')
                    ->count();

               $localCount = Employee::where('resort_id', $resort->resort_id)
                    ->where('residency_type', 'local')
                    ->count();

               $compliance = null;
                  // Expat-Local Ratio compliance check
                  if ($totalEmployees > 0 && $xpat > 0 && $local > 0) 
                  {
                         $total_ratio = $xpat + $local;
                         $expected_expat = ceil($totalEmployees * ($xpat / $total_ratio));
                         $expected_local = ceil($totalEmployees * ($local / $total_ratio));
                         
                         // Check if the actual counts violate the expected ratio
                         if ($expatCount > $expected_expat || $localCount < $expected_local) {
                               // Send notification to resort admin
                               if ($notify_person) event(new ResortNotificationEvent(Common::nofitication(
                                     $this->resort->resort_id,
                                     10,
                                     'Workforce Planning Expat-Local Ratio Compliance Breached',
                                     "Expat count ({$expatCount}) exceeds expected ({$expected_expat}) or Local count ({$localCount}) is below expected ({$expected_local}).",
                                     0,
                                     $notify_person->id,
                                     'Workforce Planning'
                               )));

                               $compliance = Compliance::firstOrCreate(
                                     [
                                          'resort_id' => $resort->resort_id,
                                          'employee_id' => null,
                                          'module_name' => 'Workforce Planning',
                                          'compliance_breached_name' => 'Expat-Local Ratio',
                                     ],
                                     [
                                          'description' => "Expat count ({$expatCount}) exceeds expected ({$expected_expat}) or Local count ({$localCount}) is below expected ({$expected_local})",
                                          'reported_on' => Carbon::now(),
                                          'status' => 'Breached',
                                     ]
                               );
                               $this->logReminder($compliance, $notify_person);
                         }
                  }
               // Expat-Local Ratio compliance End
               // Minumum wage compliance check
               ['MVR' => $minWageMVR, 'USD' => $minWageUSD] = self::minWage($resort->resort_id);

               $employeesBelowMinWageInMVR = Employee::where('resort_id', $resort->resort_id)
                    ->where('basic_salary', '<', $minWageMVR)
                    ->where('basic_salary_currency', 'MVR')
                    ->get();

               $employeesBelowMinWageInUSD = Employee::where('resort_id', $resort->resort_id)
                    ->where('basic_salary', '<', $minWageUSD) // Assuming you have a conversion rate set in your config
                    ->where('basic_salary_currency', 'USD')
                    ->get();
               $employeesBelowMinWage = $employeesBelowMinWageInMVR->merge($employeesBelowMinWageInUSD);
               if ($employeesBelowMinWage->isNotEmpty()) {
                    foreach ($employeesBelowMinWage as $employee)
                    {
                         $this->markBreachActive([
                              'resort_id' => $resort->resort_id,
                              'employee_id' => $employee->id,
                              'module_name' => 'Workforce Planning',
                              'compliance_breached_name' => 'Minimum Wage',
                         ]);
                         $compliance = Compliance::firstOrCreate(
                              [
                                   'resort_id' => $resort->resort_id,
                                   'employee_id' => $employee->id,
                                   'module_name' => 'Workforce Planning',
                                   'compliance_breached_name' => 'Minimum Wage',
                              ],
                              [
                                   'description' => "Employee {$employee->resortAdmin->full_name} has a basic salary below the minimum wage.",
                                   'reported_on' => Carbon::now(),
                                   'status' => 'Breached',
                              ]
                         );
                    }
               }
               // Minumum Wage Compliance End


               // . Time & Attendance
               // Time & Attendance Compliance Start
                
               $employeeIds = Employee::where('resort_id', $resort->resort_id)->where('status', 'active')->pluck('id')->toArray();


               // Check for employees working without breaks
               $attendacedata = ParentAttendace::where('resort_id',$resort->resort_id)->whereIn('Emp_id', $employeeIds)
                    ->whereDate('date', $today)
                    ->where('CheckingTime', '!=', null)
                    ->where('status', 'Present')
                    ->get();

               // List of employees who went 5+ hours without a break. Measured on the
               // shift's own clock: from check-in to check-out (or now, if still on
               // shift), wrapping past midnight, with each break splitting the shift.
               // The app's names are inverted: Break_OutTime = left work (break START),
               // Break_InTime = came back (break END, '' while still on break). Was: read non-existent
               // start_time/end_time columns (so every 5h+ shift breached) and
               // measured to "now" even after the employee had left.
               $employeesWithoutBreak = [];
               $nowMinutes = self::clockMinutes(Carbon::now()->format('H:i'));
               $breaksByAttendance = BreakAttendaces::whereIn('Parent_attd_id', $attendacedata->pluck('id'))
                    ->get(['Parent_attd_id', 'Break_InTime', 'Break_OutTime'])->groupBy('Parent_attd_id');

               foreach ($attendacedata as $attendance) 
               {
                    $start = self::clockMinutes($attendance->CheckingTime);
                    if ($start === null) {
                         continue;
                    }
                    $out = self::clockMinutes($attendance->CheckingOutTime);
                    $shiftLength = self::spanMinutes($start, $out ?? $nowMinutes);

                    $longestStretch = 0;
                    $cursor = 0; // minutes since check-in
                    $breaks = ($breaksByAttendance[$attendance->id] ?? collect())
                         ->map(fn ($b) => [self::clockMinutes($b->Break_OutTime), self::clockMinutes($b->Break_InTime)])
                         ->filter(fn ($b) => $b[0] !== null)
                         ->map(fn ($b) => [self::spanMinutes($start, $b[0]), $b[1] === null ? null : self::spanMinutes($start, $b[1])])
                         ->filter(fn ($b) => $b[0] <= $shiftLength)
                         ->sortBy(0);
                    foreach ($breaks as [$breakStart, $breakEnd]) {
                         $longestStretch = max($longestStretch, $breakStart - $cursor);
                         $cursor = max($cursor, $breakEnd === null || $breakEnd < $breakStart ? $shiftLength : $breakEnd); // still on break → covers the rest
                    }
                    $longestStretch = max($longestStretch, $shiftLength - $cursor);

                    if ($longestStretch >= 300) {
                         $employee = Employee::find($attendance->Emp_id);
                         if (!$employee) {
                              continue;
                         }
                         $hours = round($longestStretch / 60, 1);
                         $employeesWithoutBreak[] = [
                              'resort_id' => $resort->resort_id,
                              'employee_id' => $employee->id,
                              'module_name' => 'Time & Attendance',
                              'compliance_breached_name' => 'Without Mandatory Break',
                              'description' => "Employee " . optional($employee->resortAdmin)->full_name . " (" . optional($employee->position)->position_title . ") worked {$hours} hours without a break. Review schedule to ensure adherence to labor laws.",
                              'reported_on' => Carbon::now(),
                              'status' => 'Breached'
                         ];
                    }
               }

               // Insert all compliance breaches in one go
               if (!empty($employeesWithoutBreak)) 
               {
                    $this->insertComplianceOncePerDay($employeesWithoutBreak);
               }

               // Time & Attendance Compliance End

               // Weekly Working Hours Compliance Start

               // 48-hour weekly limit on NORMAL hours. Each Mon–Sat working week (Sunday
               // hours are not counted), last week and this week, is judged on its own. A day counts check-in →
               // check-out (overnight-safe) minus its completed breaks minus its
               // Approved overtime (Demo ENV spec §18) — Pending overtime still counts
               // until approved; the breach auto-resolves on the next run once it is.
               $startOfWeek = Carbon::now()->subWeek()->startOfWeek();
               $endOfWeek =  Carbon::now()->copy()->endOfWeek();

               $overworkedEmployees = [];
               $weeklyLimit = (float) PolicyResolver::get('compliance.weekly_hours_limit', null, null, $resort->resort_id);
               foreach (Common::weeklyNormalMinutes($resort->resort_id, $employeeIds, $startOfWeek->format('Y-m-d'), $endOfWeek->format('Y-m-d')) as $empId => $minutesByWeek)
               {
                    if (!$minutesByWeek || max($minutesByWeek) <= $weeklyLimit * 60) {
                         continue;
                    }
                    $worstWeek = array_search(max($minutesByWeek), $minutesByWeek, true);
                    $totalHoursWorked = round($minutesByWeek[$worstWeek] / 60, 1);

                    $employee = Employee::find($empId);
                    if (!$employee) {
                         continue;
                    }
                    $overworkedEmployees[] = [
                         'resort_id' => $resort->resort_id,
                         'employee_id' => $employee->id,
                         'module_name' => 'Time & Attendance',
                         'compliance_breached_name' => 'Weekly Working Hours Limit',
                         'description' => "Employee " . optional($employee->resortAdmin)->full_name . " (" . optional($employee->position)->position_title . ") worked {$totalHoursWorked} normal hours (breaks and approved overtime excluded) in the week of " . Carbon::parse($worstWeek)->format('d M Y') . ". Adjust the schedule to comply with the {$weeklyLimit}-hour weekly limit.",
                         'reported_on' => Carbon::now(),
                         'status' => 'Breached'
                    ];
               }

               if (!empty($overworkedEmployees)) {
                    $this->insertComplianceOncePerDay($overworkedEmployees);
               }

               // Weekly Working Hours Compliance End


               // vacancy compliance start
               $vacancies = Vacancies::where('resort_id', $resort->resort_id)->where('status', 'Active')->get();
               foreach ($vacancies as $vacancy) 
               {
                    $base_salary = $vacancy->budgeted_salary;    
                    $propsed_salary = $vacancy->propsed_salary;
                    // Usd
                    if($propsed_salary > $base_salary){
                         // Per-vacancy breach: there is no vacancy_id column, so the description
                         // (which embeds the position title) is what distinguishes one vacancy
                         // from another. Keep it in the match key; only reported_on must be excluded.
                         $compliance = Compliance::firstOrCreate(
                              [
                                   'resort_id' => $resort->resort_id,
                                   'employee_id' => null,
                                   'module_name' => 'Talent Acquisition',
                                   'compliance_breached_name' => 'Salary Compliance',
                                   'description' => "Vacancy {$vacancy->Getposition->position_title} has a proposed salary ({$propsed_salary}) exceeding the budgeted salary ({$base_salary}).",
                              ],
                              [
                                   'reported_on' => Carbon::now(),
                                   'status' => 'Breached',
                              ]
                         );
                    }
                    // Budget is in the vacancy's own unit; 0 = not budgeted yet, not a breach.
                    $minWage = $vacancy->amount_unit === 'MVR' ? $minWageMVR : $minWageUSD;
                    if($base_salary > 0 && $base_salary < $minWage){
                         // Per-vacancy breach (no vacancy_id column) — keep description in the match key.
                         $compliance = Compliance::firstOrCreate(
                              [
                                   'resort_id' => $resort->resort_id,
                                   'employee_id' => null,
                                   'module_name' => 'Talent Acquisition',
                                   'compliance_breached_name' => 'Minimum Wage Compliance',
                                   'description' => "Vacancy {$vacancy->Getposition->position_title} has a budgeted salary ({$base_salary}) below the minimum wage.",
                              ],
                              [
                                   'reported_on' => Carbon::now(),
                                   'status' => 'Breached',
                              ]
                         );
                    }
               }
               // Vacancy compliance end




          // Visa Module   
               $flag = 'all';
               $filterStart = Carbon::now()->startOfMonth();
               $filterEnd = Carbon::now()->endOfMonth();
               $overworkedEmployeesVisa = [];
               $Employee = Employee::with(['resortAdmin','position', 'department','VisaRenewal.VisaChild','WorkPermitMedicalRenewal.WorkPermitMedicalRenewalChild','WorkPermit','EmployeeInsurance.InsuranceChild','QuotaSlotRenewal'])->where('residency_type', 'expat')->where('resort_id', $this->resort->resort_id)->get()
               ->map(function ($employee) use (&$overworkedEmployeesVisa) 
               {

                    $employee->Emp_name        = $employee->resortAdmin->first_name . ' ' . $employee->resortAdmin->last_name;
                    $employee->Emp_id          = $employee->Emp_id;
                    $employee->Department_name = $employee->department->name;
                    $employee->Position_name   = $employee->position->position_title;
                    $employee->ProfilePic      = Common::getResortUserPicture($employee->resortAdmin->id);

                    $newVisaMArray = [];
                    $ExpiryDocument = [];
                    // Visa
                    $visa = $employee->VisaRenewal;
                    if ($visa && $this->isExpired($visa->end_date)) {
                         $employee->VisaExpiryDate = $this->getFormattedExpiryStatus($visa->end_date);
                         $employee->VisaExpiryExpiryAmt = $visa->Amt;
                         $newVisaMArray[] = [
                              'type' => 'Visa',
                              'ExpiryDate' => $this->getFormattedExpiryStatus($visa->end_date),
                              'amount' => $visa->Amt
                         ];
                    }

                    // Insurance
                    $insurance = $employee->EmployeeInsurance()
                         ->where('employee_id', $employee->id)
                         ->where('resort_id', $this->resort->resort_id)
                         ->orderBy('id', 'desc')
                         ->first();

                    if ($insurance && $this->isExpired($insurance->insurance_end_date)) {
                         $employee->InsuranceExpiryDate = $this->getFormattedExpiryStatus($insurance->insurance_end_date);
                         $employee->Premium = $insurance->Premium;
                         $newVisaMArray[] = [
                              'type' => 'Medical International Insurance',
                              'ExpiryDate' => $this->getFormattedExpiryStatus($insurance->insurance_end_date),
                              'amount' => $insurance->Premium
                         ];
                    }

                    // Work Permit
                    $currentWP = $employee->WorkPermit->where('Status', 'Unpaid')->filter(fn($item) => $this->isExpired($item->Due_Date))->sortByDesc('id')->first();
                    if($currentWP) 
                    {
                         $employee->WorkPermitExpiryDate = $this->getFormattedExpiryStatus($currentWP->Due_Date);
                         $employee->WorkPermitAmt = number_format($currentWP->Amt, 2);
                         $newVisaMArray[] = [ 'type' => 'Work Permit','ExpiryDate' => $this->getFormattedExpiryStatus($currentWP->Due_Date),'amount' => number_format($currentWP->Amt, 2)];
                    }
                    // Medical Test
                    $med = $employee->WorkPermitMedicalRenewal;
                    if ($med && $this->isExpired($med->end_date)) 
                    {
                         $employee->WorkPermitMedicalPermitExpiryDate = $this->getFormattedExpiryStatus($med->end_date);
                         $employee->WorkPermitMedicalPermitAmt = number_format($med->Amt, 2);
                         $newVisaMArray[] =  [
                                                  'type' => 'Work Permit Medical Test Fee',
                                                  'ExpiryDate' => $this->getFormattedExpiryStatus($med->end_date),
                                                  'amount' => number_format($med->Amt,2)
                                             ];
                    }
                    // Quota Slot
                    $currentQuota = $employee->QuotaSlotRenewal->filter(fn($item) => $this->isExpired($item->Due_Date))->where('Status', 'Unpaid')->first();
                         if ($currentQuota) 
                         {
                              $employee->QuotaSlotAmtForThisMonth = $this->getFormattedExpiryStatus($currentQuota->Due_Date);
                              $employee->QuotaSlotAmtForThisMonthAmt = $currentQuota->Amt;
                              $newVisaMArray[] = [
                                   'type' => 'Quota Slot',
                                   'ExpiryDate' => $this->getFormattedExpiryStatus($currentQuota->Due_Date),
                                   'amount' => number_format($currentQuota->Amt, 2)
                              ];
                         }
                         if (!empty($newVisaMArray)) 
                         {
                              $ExpiryDocument[$employee->Emp_name] = $newVisaMArray;
                              if (!empty($ExpiryDocument))
                              {    
                                   $overworkedEmployeesVisa[] = [
                                        'resort_id' => $this->resort->resort_id,
                                        'employee_id' => $employee->id,
                                        'module_name' => 'Visa',
                                        'compliance_breached_name' => 'Expired Visa Documents',
                                        'description' => $this->stringifyExpiryDocument($ExpiryDocument),
                                        'reported_on' => Carbon::now(),
                                        'status' => 'Breached'
                                   ];
                              }
                         }
                    return !empty($newVisaMArray) ? $employee : null;
               })->filter();
               if(!empty($overworkedEmployeesVisa))
               {
                    $this->insertComplianceOncePerDay($overworkedEmployeesVisa);
               }
          // VisaEnd

          // Incident Compliance Start
               $ministryHours = (int) PolicyResolver::get('compliance.ministry_notify_hours', null, null, $resort->resort_id);
               $fourtieenEightHoursAgo = Carbon::now()->subHours($ministryHours);
               $Incidentemployees= array();
               // Missing resort scope — every resort's compliance run pulled
               // EVERY resort's severe/high-priority incidents and wrote new
               // Compliance rows for those other resorts' employees. Same bug
               // as the People Module block above, just not fixed here yet.
               $incidents = incidents::with(['Investigation','victim.resortAdmin','victim.position','victim.department'])
                                   ->where('resort_id', $this->resort->resort_id)
                                   ->where('priority', 'high')
                                   ->where('severity', 'Severe')
                                   ->where('created_at', '<=', $fourtieenEightHoursAgo)
                                   ->whereHas( 'Investigation', function ($query) use ($fourtieenEightHoursAgo) {
                                        $query->where('Ministry_notified','No');
                                   })
                                    ->get()->map(function ($incident) use(&$Incidentemployees, $ministryHours) 
                                   {
                                        $incident->Fullname = $incident->victim->resortAdmin->first_name . ' ' . $incident->victim->resortAdmin->last_name;
                                        $incident->poistion = $incident->victim->position->position_title;
                                        $incident->department = $incident->victim->department->name;
                                             $Incidentemployees[] = [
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

                    if(!empty($Incidentemployees))
                    {
                         $this->insertComplianceOncePerDay($Incidentemployees);
                    }

          // End Incident Compliance Start
                    
          // On Bording
                    

          // Probation Compliance
               $EmployeeOnBording = array();
               $gracePeriods = [30, 90]; // Different grace periods to check

               foreach ($gracePeriods as $gracePeriod) 
               {
                    // Calculate cutoff date for current grace period
                    $cutoffDate = Carbon::now()->subDays($gracePeriod)->format('Y-m-d');
                    
                    // Build base query
                    $query = Employee::with(['resortAdmin', 'OnboardingAcknowledgements', 'position', 'department'])
                         ->where('resort_id', $this->resort->resort_id)
                         ->where('status', 'Active')
                         ->whereHas('OnboardingAcknowledgements', function ($query) {
                              $query->where('acknowledgement_type', 'Job Description Received?')
                                   ->where('status', 'no');
                         })
                         ->whereDate('joining_date', '<=', $cutoffDate);
                    
                    // Apply probation status condition based on grace period
                    if ($gracePeriod == 30) {
                         // For 30 days: check employees with active probation
                         $query->where('probation_status', 'Active');
                    } elseif ($gracePeriod == 90) {
                         // For 90 days: check employees with inactive probation
                         $query->where('probation_status', '!=', 'Active');
                    }
                    
                    // Execute query and process results
                    $employees = $query->get()->map(function ($employee) use (&$EmployeeOnBording, $gracePeriod) {
                         $employee->Emp_name = $employee->resortAdmin->first_name . ' ' . $employee->resortAdmin->last_name;
                         $employee->Emp_id = $employee->Emp_id;
                         $employee->Department_name = $employee->department->name;
                         $employee->Position_name = $employee->position->position_title;
                         $joiningDate = Carbon::parse($employee->joining_date)->format('d M Y');
                         $daysSinceJoining = (int) Carbon::parse($employee->joining_date)->diffInDays(Carbon::now(), true);
                         
                         // Create compliance record with grace period context
                         $probationStatus = $employee->probation_status == 'Active' ? 'Active Probation' : 'Inactive Probation';
                         $complianceDescription = "Employee {$employee->Emp_name} ({$employee->Position_name}) joined on {$joiningDate} ({$daysSinceJoining} days ago) and has not received the job description yet. Grace period: {$gracePeriod} days ({$probationStatus}).";
                         
                         $EmployeeOnBording[] = [
                              'resort_id' => $this->resort->resort_id,
                              'employee_id' => $employee->id,
                              'module_name' => 'On Boarding',
                              'compliance_breached_name' => 'Job Description Not Received',
                              'description' => $complianceDescription,
                              'reported_on' => Carbon::now(),
                              'status' => 'Breached',
                         ];
                         
                         return $employee;
                    });
               }
           


               // Insert all compliance records at once
               if (!empty($EmployeeOnBording)) 
               {                                                                           
                    $this->insertComplianceOncePerDay($EmployeeOnBording);
               }

          //End of On Bording
               
          // Start EmployeePromotion
               $EmployeePromotion = [];
               $query = Employee::with(['resortAdmin', 'promotions.newPosition', 'position', 'department'])
                         ->where('resort_id', $this->resort->resort_id)
                         ->where('status', 'Active')
                         ->whereHas('promotions', function ($query) {
                              $query->where('Jd_id',"=", null); // Check if Job Description is not received
                         })
                         ->get()
                         ->map(function ($employee) use (&$EmployeePromotion) {
                              $employee->Emp_name = $employee->resortAdmin->first_name . ' ' . $employee->resortAdmin->last_name;
                              $employee->Emp_id = $employee->Emp_id;
                              $employee->Department_name = $employee->department->name;
                              $employee->Position_name = $employee->position->position_title;

                              // Check if the employee has a promotion with a Job Description
                              if ($employee->promotions && $employee->promotions->count() > 0) 
                              {
                                   $employee->promotions->each(function ($promotion) use (&$EmployeePromotion, $employee) {
                                        if (!is_null($promotion->Jd_id)) {
                                             return; // already linked to a JD template
                                        }

                                        // Re-sync: Jd_id is written once at promotion creation
                                        // (PromotionController) and never updated, so a JD template
                                        // created for the position AFTER the promotion leaves this
                                        // NULL forever. If a template now exists for the new
                                        // position, back-fill it — the breach is then not raised
                                        // below and the auto-resolve sweep closes any open row.
                                        $jdTemplate = JobDescription::where('Resort_id', $this->resort->resort_id)
                                             ->where('Position_id', $promotion->new_position_id)
                                             ->first();
                                        if ($jdTemplate) {
                                             $promotion->Jd_id = $jdTemplate->id;
                                             $promotion->save();
                                             return; // JD template exists → not a breach
                                        }

                                        // No JD template exists for the new position → genuine breach.
                                        $employee->PromotionDate = Carbon::parse($promotion->created_at)->format('d M Y');
                                        $employee->PromotionPosition = $promotion->newPosition->position_title;
                                        $EmployeePromotion[] =
                                        [
                                             'resort_id' => $this->resort->resort_id,
                                             'employee_id' => $employee->id,
                                             'module_name' => 'Employee Promotion',
                                             'compliance_breached_name' => 'Job Description Not Received',
                                             'description' => "Employee {$employee->Emp_name} ({$employee->Position_name}) was promoted to {$employee->PromotionPosition} on {$employee->PromotionDate} but has not received the job description.",
                                             'reported_on' => Carbon::now(),
                                             'status' => 'Breached',
                                        ];
                                   });
                                 
                                 
                                   
                              }
                              return $employee;
                         });
    
                          if (!empty($EmployeePromotion)) 
                         {                                                                           
                              $this->insertComplianceOncePerDay($EmployeePromotion);
                         }



          
          
          // People Module Start
          
          $ResortSiteSettings = ResortSiteSettings::where('resort_id', $this->resort->resort_id)->first();
          // Missing resort scope — every other Employee::with(...) block in
          // this file has ->where('resort_id', $this->resort->resort_id),
          // this one didn't, so every resort's compliance run pulled EVERY
          // employee in the whole database and sent its own HR TIN/salary
          // notifications naming employees who belong to OTHER resorts.
          $employee = Employee::with(['resortAdmin','position','department','division','section','education','experiance','allowance','language','sosTeams','document','bankDetails'])
               ->where('resort_id', $this->resort->resort_id)
               ->get()
               ->map(function ($employee) use ($ResortSiteSettings) 
               {
                    $employee->Emp_name = $employee->resortAdmin->first_name . ' ' . $employee->resortAdmin->last_name;
                    $employee->Emp_id = $employee->Emp_id;
                    $employee->Department_name = $employee->department->name;
                    $employee->Position_name = $employee->position->position_title;
                    

                     $conversionRate = $ResortSiteSettings->DollertoMVR;
                         $basicMvr = $employee->basic_salary_currency === 'USD' ? $employee->basic_salary * $conversionRate : $employee->basic_salary;
                         $totalAllowanceMvr = 0;
                         foreach ($employee->allowance as $allowance) 
                         {
                              $amt = $allowance->amount ?? 0;
                              $unit = $allowance->amount_unit ?? 'USD';
                              $totalAllowanceMvr += $unit === 'USD' ? ($amt * $conversionRate) : $amt;
                         }
                    $totalMonthlyEarningMvr = $basicMvr + $totalAllowanceMvr;
                    $tin = $employee->tin ?? null;

                    $notify_person = Employee::where('resort_id', $this->resort->resort_id)->where('rank','3')->first();
                    if (!$notify_person)
                    {
                         // Fall back to the HR department's HOD/EXCOM, not any rank-2 HOD resort-wide.
                         $notify_person = Common::FindResortHR($this->resort->resort_id);
                    }
                    if($totalMonthlyEarningMvr >= 30000 && !$tin)
                    {
                         if ($notify_person) event(new ResortNotificationEvent(Common::nofitication(
                              $this->resort->resort_id,
                              10,
                              'TIN Required for Employee',
                              "{$employee->Emp_name} ({$employee->Emp_id} - {$employee->Position_name}) (RSWT: MVR {$totalMonthlyEarningMvr}/month) not registered. Submit MIRA 118 form.",
                              0,
                              $notify_person->id,
                              'People Management (TIN Requirement)'
                         )));
                         $this->markBreachActive([
                              'resort_id' => $this->resort->resort_id,
                              'employee_id' => $employee->id,
                              'module_name' => 'People Management',
                              'compliance_breached_name' => 'TIN Requirement',
                         ]);
                         $tinRow = Compliance::firstOrCreate(
                              [
                                   'resort_id' => $this->resort->resort_id,
                                   'employee_id' => $employee->id,
                                   'module_name' => 'People Management',
                                   'compliance_breached_name' => 'TIN Requirement',
                              ],
                              [
                                   'description' => "{$employee->Emp_name} ({$employee->Emp_id} - {$employee->Position_name}) (RSWT: MVR {$totalMonthlyEarningMvr}/month) not registered. Submit MIRA 118 form.",
                                   'reported_on' => Carbon::now(),
                                   'status' => 'Breached',
                              ]
                         );
                         $this->logReminder($tinRow, $notify_person);
                    }
                    return $employee;
               });

            
          // End Of People Module


          // Over Time check Employee eligible to do over time or not
          
               $employee = Employee::with(['resortAdmin','position','department','EmployeeAttandance'])->where('resort_id', $this->resort->resort_id)
               ->where('status', 'active')    
               ->whereHas('resortAdmin', function ($query) {
                    $query->where('status', 'Active');
               }) 
               ->get()
               ->map(function ($employee) 
               {
                    $employee->Emp_name = $employee->resortAdmin->first_name . ' ' . $employee->resortAdmin->last_name;
                    $employee->Emp_id = $employee->Emp_id;
                    $employee->Department_name = $employee->department->name;
                    $employee->Position_name = $employee->position->position_title;

                    // Overtime eligibility is an employee-level fact, so record at most one
                    // breach per employee regardless of how many approved-OT attendance rows exist.
                    $hasApprovedOvertime = $employee->EmployeeAttandance
                         ->contains(fn ($attendance) => $attendance->OTStatus == "Approved");

                    if ($hasApprovedOvertime && $employee->entitled_overtime == "no") {
                         $this->markBreachActive([
                              'resort_id' => $this->resort->resort_id,
                              'employee_id' => $employee->id,
                              'module_name' => 'Time and Attendance',
                              'compliance_breached_name' => 'Over Time Not Eligible',
                         ]);
                         Compliance::firstOrCreate(
                              [
                                   'resort_id' => $this->resort->resort_id,
                                   'employee_id' => $employee->id,
                                   'module_name' => 'Time and Attendance',
                                   'compliance_breached_name' => 'Over Time Not Eligible',
                              ],
                              [
                                   'description' => "{$employee->Emp_name} ({$employee->Emp_id} - {$employee->Position_name}) is not eligible for overtime.",
                                   'reported_on' => Carbon::now(),
                                   'status' => 'Breached',
                              ]
                         );
                    }
                    // Check if the employee is eligible for overtime
                  
                    return $employee;
               });

               // Extra leave day if a public holiday falls during annual leave
               $employees     =    Employee::with(['EmployeeLeave'])
                                        ->where('resort_id', $this->resort->resort_id)
                                        ->where('status', 'Active')
                                        ->get()->map(function ($employee) {
                                             $complianceRecords       =    [];
                                             
                                             // Process each leave for this employee
                                             foreach ($employee->EmployeeLeave as $leave) {
                                                  $startDate          =    Carbon::parse($leave->from_date);
                                                  $endDate            =    Carbon::parse($leave->to_date);
                                                  
                                                  // Get holidays within this leave period
                                                  $holidays           =    ResortHoliday::select([
                                                                                'resortholidays.id',
                                                                                'resortholidays.PublicHolidaydate as date',
                                                                                'resortholidays.PublicHolidayName as title',
                                                                           ])
                                                                           ->where('resort_id', $this->resort->resort_id)
                                                                           ->whereRaw("DATE(PublicHolidaydate) BETWEEN ? AND ?", [
                                                                                $startDate->format('Y-m-d'),
                                                                                $endDate->format('Y-m-d')
                                                                           ])
                                                                           ->get();
                                                  
                                                  // Create compliance records for overlapping holidays
                                                  foreach ($holidays as $holiday)    {
                                                       $complianceRecords[]               =    [
                                                            'resort_id'                   =>   $this->resort->resort_id,
                                                            'employee_id'                 =>   $employee->id,
                                                            'module_name'                 =>   'Leave',
                                                            'compliance_breached_name'    =>   'Leave taken on holiday',
                                                            'description'                 =>   'In leave request ' . $startDate->format('Y-m-d') . ' to ' . $endDate->format('Y-m-d') . ', the ' . $holiday->title . ' on ' . $holiday->date . ' has been included in the leave.',
                                                            'reported_on'                 =>   Carbon::now(),
                                                            'status'                      =>   'Breached',
                                                       ];
                                                  }
                                             }
                                             
                                             // Bulk insert compliance records if any
                                             if (!empty($complianceRecords)) {
                                                  $this->insertComplianceOncePerDay($complianceRecords);
                                             }
                                             
                                             return $employee;
                                        });

               // Check for overlap with leave or notice periods.
                $employees     =    Employee::with(['EmployeeResignation','EmployeeLeave'])
                                        ->where('resort_id', $this->resort->resort_id)
                                        ->where('status', 'Active')
                                       ->whereHas('EmployeeResignation', function($query) {
                                             $query->where('status', 'Approved');
                                        })->get()->map(function ($employee) {
                                             $complianceRecords                      =    [];
                                             
                                             // Process each resignation for this employee
                                             foreach ($employee->EmployeeResignation as $resignation) {

                                                  $resignationDate    =    Carbon::parse($resignation->resignation_date);
                                                  $lastWorkingDay     =    Carbon::parse($resignation->last_working_day);

                                                  foreach ($employee->EmployeeLeave as $leave) {
                                                       $leaveStart    =    Carbon::parse($leave->from_date);
                                                       $leaveEnd      =    Carbon::parse($leave->to_date);
                                                       if (($leaveStart->between($resignationDate, $lastWorkingDay) || $leaveEnd->between($resignationDate, $lastWorkingDay) || ($leaveStart->lte($resignationDate) && $leaveEnd->gte($lastWorkingDay)))) {
                                                            $complianceRecords[]               =    [
                                                                 'resort_id'                   =>   $this->resort->resort_id,
                                                                 'employee_id'                 =>   $employee->id,
                                                                 'module_name'                 =>   'Resignation',
                                                                 'compliance_breached_name'    =>   'Leave taken on notice period',
                                                                 'description'                 =>   'In leave request ' . $leaveStart->format('Y-m-d') . ' to ' . $leaveEnd->format('Y-m-d') . ', the employee has taken leave during their notice period (resignation date: ' . $resignationDate->format('Y-m-d') . ', last working day: ' . $lastWorkingDay->format('Y-m-d') . ').',
                                                                 'reported_on'                 =>   Carbon::now(),
                                                                 'status'                      =>   'Breached',
                                                            ];
                                                       }
                                                  }
                                             }
                                           
                                           // Bulk insert compliance records if any
                                            if (!empty($complianceRecords)) {
                                                  $this->insertComplianceOncePerDay($complianceRecords);
                                             }
                                             
                                             return $employee;
                                        });

          // Job Description not signed / declined (also synced live on every
          // record status change — JobDescriptionEmployeeRecord::saved).
          $jdEmpIds = JobDescriptionEmployeeRecord::where('resort_id', $resort->resort_id)->distinct()->pluck('employee_id');
          foreach ($jdEmpIds as $jdEmpId) {
               foreach (JobDescriptionEmployeeRecord::syncCompliance($resort->resort_id, $jdEmpId) as $breach) {
                    $this->markBreachActive(['resort_id' => $resort->resort_id, 'employee_id' => $jdEmpId,
                         'module_name' => 'Job Description', 'compliance_breached_name' => $breach]);
               }
          }

          // Auto-close breaches that were NOT re-detected this run (now fixed).
          $this->resolveStaleBreaches($resort->resort_id);

          Cache::forever("compliance:last_run:{$resort->resort_id}", now()->toDateTimeString());
     }

     // Keys (resort|employee|module|breach) of every breach re-detected during
     // the current checkCompliance() run. Used by resolveStaleBreaches() to
     // auto-close breaches that no longer fire. Reset at the start of each run.
     private $activeBreachKeys = [];

     // Breach types that are safe to auto-resolve: evaluated on EVERY compliance
     // run and driven by employee attributes, so non-detection reliably means
     // the underlying issue was fixed. Payroll-gated breaches (Service Charge,
     // Pension) are intentionally excluded — they only run when last month's
     // payroll row exists, so their absence does NOT prove the breach is fixed.
     // NOTE: only breaches generated INSIDE checkCompliance() may be listed
     // here. 'Medical certificates Required' is deliberately omitted — it is
     // produced by the separate test() method, not the production run, so the
     // sweep would never mark it active and would wrongly resolve it.
     private const AUTO_RESOLVABLE_BREACHES = [
          'TIN Requirement',
          'Minimum Wage',
          'Extended Probation Period',
          'Over Time Not Eligible',
          'Overtime Agreement Lacked',
          'Job Description Not Received',
          'Job Description Not Signed',
          'Job Description Declined',
          'Without Mandatory Break',
          'Weekly Working Hours Limit',
          // Fixed record = renewed visa document / ministry notified (also closed by their daily/hourly commands).
          'Expired Visa Documents',
          'Ministry is not Notified yet',
     ];

     /**
      * Build the canonical active-breach key for an employee-keyed breach.
      * Null-employee breaches are skipped — they never surface on the compliance
      * list (list() requires whereHas('employee')) so they are out of scope for
      * auto-resolve. Accepts either an attributes array or explicit parts.
      */
     private function markBreachActive(array $row): void
     {
          $employeeId = $row['employee_id'] ?? null;
          if ($employeeId === null) {
               return;
          }
          $this->activeBreachKeys[implode('|', [
               $row['resort_id'] ?? '',
               $employeeId,
               trim((string) ($row['module_name'] ?? '')),
               trim((string) ($row['compliance_breached_name'] ?? '')),
          ])] = true;
     }

     /**
      * Auto-close employee-keyed breaches that were NOT re-detected during this
      * run — i.e. the underlying issue was fixed (e.g. a TIN was entered). Only
      * breach types in AUTO_RESOLVABLE_BREACHES are touched, and only rows still
      * Pending (manually dismissed rows are left as-is). Resolved rows get
      * Dismissal_status='Resolved' (distinct from manual 'Rejected') so they
      * drop off the list while staying auditable.
      */
     private function resolveStaleBreaches($resortId): void
     {
          $open = Compliance::where('resort_id', $resortId)
               ->whereNotNull('employee_id')
               ->where('Dismissal_status', 'Pending')
               ->whereIn('compliance_breached_name', self::AUTO_RESOLVABLE_BREACHES)
               ->get();

          foreach ($open as $row) {
               $key = implode('|', [
                    $row->resort_id,
                    $row->employee_id,
                    trim((string) $row->module_name),
                    trim((string) $row->compliance_breached_name),
               ]);
               if (!isset($this->activeBreachKeys[$key])) {
                    $row->status           = 'Resolved';
                    $row->Dismissal_status = 'Resolved';
                    $row->save();
               }
          }
     }

     /**
      * Dedup guard for breaches generated by checkCompliance().
      *
      * checkCompliance() appends breaches on every run and never clears prior
      * rows, so without a guard each run re-creates the same breaches. This
      * returns true when an identical breach (same resort, employee, module,
      * breach name and description) has already been reported today — allowing a
      * genuinely new breach to still be recorded on a later day.
      */
     private function complianceReportedToday(array $row)
     {
          $query = Compliance::query()
               ->where('resort_id', $row['resort_id'])
               ->where('module_name', $row['module_name'])
               ->where('compliance_breached_name', $row['compliance_breached_name'])
               ->whereDate('reported_on', Carbon::today());

          if (array_key_exists('employee_id', $row) && $row['employee_id'] !== null) {
               $query->where('employee_id', $row['employee_id']);
          } else {
               $query->whereNull('employee_id');
          }

          // Some breaches (leave-on-holiday, promotions) legitimately produce
          // several rows per employee that differ only by description, so the
          // description is part of the identity when present.
          if (array_key_exists('description', $row) && $row['description'] !== null) {
               $query->where('description', $row['description']);
          }

          return $query->exists();
     }

     /**
      * Create a breach only if an identical one has not already been reported
      * today. Returns the new row, or null if it was skipped as a duplicate (so
      * the caller can skip AI enrichment and notifications too).
      */
     private function createComplianceOncePerDay(array $attributes)
     {
          // Record that this breach is still active this run (drives auto-resolve).
          $this->markBreachActive($attributes);

          if ($this->complianceReportedToday($attributes)) {
               return null;
          }

          return Compliance::create($attributes);
     }

     /**
      * Bulk-insert a batch of breaches, dropping any that were already reported
      * today so re-running the compliance check does not duplicate them.
      */
     private function insertComplianceOncePerDay(array $rows)
     {
          $fresh = [];
          $seen = [];
          foreach ($rows as $row) {
               // Record that this breach is still active this run (drives auto-resolve).
               $this->markBreachActive($row);

               // Skip rows already queued in this same batch (the DB check below
               // can't catch those, as they are not persisted yet).
               $key = implode('|', [
                    $row['resort_id'] ?? '',
                    $row['employee_id'] ?? '',
                    $row['module_name'] ?? '',
                    $row['compliance_breached_name'] ?? '',
                    $row['description'] ?? '',
               ]);
               if (isset($seen[$key])) {
                    continue;
               }
               $seen[$key] = true;

               if (!$this->complianceReportedToday($row)) {
                    $fresh[] = $row;
               }
          }

          if (!empty($fresh)) {
               Compliance::insert(Compliance::withDefaultSeverity($fresh));
          }
     }

     public function isExpired($date)
     {
          return  Carbon::parse($date)->lt(Carbon::today());
     }
     function stringifyExpiryDocument(array $expiryDocument, bool $asArray = true)
     {
         $out = [];
          foreach ($expiryDocument as $employeeName => $docs) 
          {

               // Build the part after "EmployeeName: "
               $docParts = array_map(function ($doc) {
                    return sprintf(
                         '%s — %s, MVR %s',
                         $doc['type'],
                         $doc['ExpiryDate'],
                         $doc['amount']
                    );
               }, $docs);

               $out = $employeeName . ': ' . implode('; ', $docParts);
          }

          // Return as‑is (separate strings) or one single string
          return $asArray ? $out : implode("\n", $out);
     }
     function getFormattedExpiryStatus($endDate)
     {
          $start = Carbon::today();
          $end = Carbon::parse($endDate);
          $daysDiff = (int) $start->diffInDays($end, false);
          if ($daysDiff < 0) 
          {
               return $end->format('d M Y')."  (Expired " . abs($daysDiff) . " days ago)";
          }
          else
          {
               return $end->format('d M Y')."  (Expires in " . ($daysDiff ) . " days)";
          }


     }
     public function download(Request $request)
     {
          abort_unless($this->canViewCompliance(), 403, 'Unauthorized access'); // audit run-5 W6
          $resort   = $this->resort;
          $resortId = $resort->resort_id;

          // Same scoping as list(): constrain the eager-loaded employee
          // to the current resort so a cross-resort employee_id can't
          // leak another resort's name/picture into the downloaded file.
          $query = Compliance::where('resort_id', $resortId)->with([
               'employee' => function ($q) use ($resortId) {
                    $q->where('resort_id', $resortId)->with('resortAdmin');
               },
          ]);
          
          if ($request->searchTerm != null) {
               $searchTerm = $request->searchTerm;
               $query->whereHas('employee', function ($q) use ($searchTerm) {   
                    $q->whereHas('resortAdmin', function ($Qname) use ($searchTerm) {
                         $Qname->where('id', 'LIKE', "%{$searchTerm}%")
                              ->orWhere('first_name', 'LIKE', "%{$searchTerm}%")     
                              ->orWhere('last_name', 'LIKE', "%{$searchTerm}%")
                              ->orWhere(DB::raw("CONCAT(first_name, ' ', last_name)"), 'LIKE', "%{$searchTerm}%");
                    });
               });
          }
          
          if ($request->status != null) {
               $query->where('status', $request->status);
          }
          
          if ($request->filled('module_name')) {
               $query->whereIn('module_name', (array) $request->module_name);
          }
          
          if ($request->filled('compliance_breached_name')) {
               $query->whereIn('compliance_breached_name', (array) $request->compliance_breached_name);
          }
          
          if ($request->severity != null) {
               $query->where('severity_ai', $request->severity);
          }

          // Filter out rows whose employee isn't in this resort (cross-resort
          // data corruption guard — see list() for the rationale).
          $compliances = $query
               ->whereHas('employee', function ($q) use ($resortId) {
                    $q->where('resort_id', $resortId)->whereHas('resortAdmin');
               })
               ->where('Dismissal_status', 'Pending')->notSnoozed()
               ->get();
          
          // Transform data similar to how the DataTable displays it
          $formattedData = [];
          foreach ($compliances as $index => $compliance) {
               $formattedData[] = [
                    'no' => $index + 1,
                    'module_name' => $compliance->module_name,
                    'compliance_breached_name' => $compliance->compliance_breached_name,
                    'employee_id' => $compliance->employee ? $compliance->employee->Emp_id : 'N/A',
                    'employee_name' => $compliance->employee?->resortAdmin?->full_name ?? 'N/A',
                    'description' => $compliance->description,
                    'reported_on' => $compliance->reported_on ? Carbon::parse($compliance->reported_on)->format('Y-m-d H:i:s') : 'N/A',
                    'status' => $compliance->status
               ];
          }
          
          // Generate PDF
          $data = [
               'compliances' => $formattedData,
               'title' => 'Compliance Report',
               'date' => Carbon::now()->format('Y-m-d')
          ];
          
          $pdf = PDF::loadView('resorts.people.compliance.pdf', $data);
          return $pdf->download('compliance-report-' . Carbon::now()->format('Y-m-d') . '.pdf');
     }


     public function Calendar()
     {
          abort_unless($this->canViewCompliance(), 403, 'Unauthorized access'); // audit run-5 W6
          $resort = $this->resort;
         
          $compliances = Compliance::where('resort_id', $resort->resort_id)
               ->with(['employee.resortAdmin'])
               ->get()
               ->map(function ($compliance) {
                    return [
                         'title' => $compliance->compliance_breached_name,
                         'start' => Carbon::parse($compliance->reported_on)->format('Y-m-d'),
                         'end' => Carbon::parse($compliance->reported_on)->format('Y-m-d'),
                         'description' => $compliance->description,
                         'employee_name' => $compliance->employee?->resortAdmin?->full_name ?? 'N/A',
                         'status' => $compliance->status
                    ];
               });

          $page_title = 'Compliance Calendar';
          return view('resorts.people.compliance.calendar', compact('compliances', 'page_title'));
     }

     public function DismissCompliance(Request $request, $id)
     {
          // Same gate the list uses to show the Dismiss button.
          // N8 (run-4): 'people.compliances.edit' is not a module_pages row, so
          // checkRouteWisePermission() never refused anyone — HR only.
          if (!Common::canManageEmployeeRecords()) {
               return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
          }
          $request->validate(['reason' => 'nullable|string|max:255']);

          // Scoped by resort_id: the base64 id is enumerable.
          $compliance = Compliance::where('id', base64_decode($id))
              ->where('resort_id', $this->resort->resort_id)
              ->where('Dismissal_status', 'Pending')
              ->first();
          if (!$compliance) {
               return response()->json(['success' => false, 'message' => 'Compliance not found.'], 404);
          }
          $compliance->Dismissal_status = 'Rejected';
          $compliance->dismissal_reason = $request->input('reason');
          $compliance->save();
          Compliance::audit($compliance, 'dismissed', $request->input('reason'), $this->resort->id);

          return response()->json(['success' => true, 'message' => 'Compliance dismissed successfully.'], 200);
     }

     /** Undo a manual dismiss. Auto-resolved rows ('Resolved') are not touched. */
     public function RestoreCompliance($id)
     {
          // N8 (run-4): 'people.compliances.edit' is not a module_pages row, so
          // checkRouteWisePermission() never refused anyone — HR only.
          if (!Common::canManageEmployeeRecords()) {
               return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
          }
          $compliance = Compliance::where('id', base64_decode($id))
              ->where('resort_id', $this->resort->resort_id)
              ->where('Dismissal_status', 'Rejected')
              ->first();
          if (!$compliance) {
               return response()->json(['success' => false, 'message' => 'Compliance not found.'], 404);
          }
          $compliance->Dismissal_status = 'Pending';
          $compliance->dismissal_reason = null;
          $compliance->save();
          Compliance::audit($compliance, 'restored', null, $this->resort->id);

          return response()->json(['success' => true, 'message' => 'Compliance restored.'], 200);
     }

     /** Snooze an open breach for 1–90 days with a reason; it drops off the list until then (the nightly run keeps checking it). */
     public function SnoozeCompliance(Request $request, $id)
     {
          if (!Common::canManageEmployeeRecords()) {
               return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
          }
          $data = $request->validate(['days' => 'required|integer|min:1|max:90', 'reason' => 'required|string|max:255']);
          $compliance = Compliance::where('id', base64_decode($id))->where('resort_id', $this->resort->resort_id)
               ->where('Dismissal_status', 'Pending')->first();
          if (!$compliance) {
               return response()->json(['success' => false, 'message' => 'Compliance not found.'], 404);
          }
          $compliance->snoozed_until = now()->addDays((int) $data['days']);
          $compliance->save();
          Compliance::audit($compliance, 'snoozed', $data['reason'], $this->resort->id, $compliance->snoozed_until);
          return response()->json(['success' => true, 'message' => 'Snoozed until ' . $compliance->snoozed_until->format('d M Y') . '.']);
     }

     /** HR marks a breach fixed by hand (Resolved, same marking as the auto-resolve), with a note. */
     public function ResolveCompliance(Request $request, $id)
     {
          if (!Common::canManageEmployeeRecords()) {
               return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
          }
          $data = $request->validate(['reason' => 'required|string|max:255']);
          $compliance = Compliance::where('id', base64_decode($id))->where('resort_id', $this->resort->resort_id)
               ->where('Dismissal_status', 'Pending')->first();
          if (!$compliance) {
               return response()->json(['success' => false, 'message' => 'Compliance not found.'], 404);
          }
          $compliance->status = 'Resolved';
          $compliance->Dismissal_status = 'Resolved';
          $compliance->snoozed_until = null;
          $compliance->save();
          Compliance::audit($compliance, 'resolved', $data['reason'], $this->resort->id);
          return response()->json(['success' => true, 'message' => 'Marked as resolved.']);
     }

     /** Audit trail of manual actions on one breach (newest first). */
     public function events($id)
     {
          abort_unless($this->canViewCompliance(), 403, 'Unauthorized access');
          $resortId = $this->resort->resort_id;
          $compliance = Compliance::where('resort_id', $resortId)->findOrFail((int) $id);
          $rows = DB::table('compliance_events as ev')
               ->leftJoin('resort_admins as a', function ($j) use ($resortId) {
                    $j->on('a.id', '=', 'ev.acted_by')->where('a.resort_id', $resortId);
               })
               ->where('ev.resort_id', $resortId)->where('ev.compliance_id', $compliance->id)
               ->orderByDesc('ev.id')->limit(50)
               ->get(['ev.action', 'ev.reason', 'ev.until', 'ev.created_at', 'a.first_name', 'a.last_name']);
          return response()->json(['success' => true, 'data' => $rows->map(fn ($r) => [
               'action' => $r->action,
               'reason' => $r->reason,
               'until'  => $r->until ? Carbon::parse($r->until)->format('d M Y') : null,
               'at'     => Carbon::parse($r->created_at)->format('d M Y, H:i'),
               'by'     => trim($r->first_name . ' ' . $r->last_name) ?: 'System',
          ])]);
     }

    /** "HH:MM" or "HH:MM:SS" → minutes after midnight; null when empty or malformed (e.g. "48:00"). */
    private static function clockMinutes(?string $time): ?int
    {
        if (!is_string($time) || !preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($time), $m)) {
            return null;
        }
        [$h, $min] = [(int) $m[1], (int) $m[2]];
        return ($h > 24 || $min > 59 || ($h === 24 && $min > 0)) ? null : $h * 60 + $min;
    }

    /** Minutes from one clock time to the next, wrapping past midnight (overnight shifts). */
    private static function spanMinutes(int $from, int $to): int
    {
        return $to >= $from ? $to - $from : $to + 1440 - $from;
    }
}
