<?php

namespace App\Http\Controllers\Resorts;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Models\Resort;
use App\Models\Settings;
use App\Services\Wisdom\WisdomAccess;
use App\Services\Wisdom\OpenRouterClient;

/**
 * Wisdom AI — in-app HR chatbot endpoints.
 *
 * Conversations are kept in the session only (ephemeral; cleared on logout or
 * via the "clear" action). All three actions are gated by the user's tier;
 * users with no access get a 403.
 */
class WisdomChatController extends Controller
{
    /** Session key holding the running conversation. */
    const SESSION_KEY = 'wisdom_ai_history';

    /** Keep only the most recent N messages to bound prompt size. */
    const MAX_HISTORY = 20;

    /**
     * Usage limits (config services.wisdom_ai): the per-minute burst cap is the
     * 'wisdom-chat' limiter (RouteServiceProvider); the daily allowance, the
     * in-flight cap and the resort's monthly budget are checked here. Every
     * message that reaches the provider is logged to wisdom_usage — the daily
     * count is its successful rows, the budget is its summed cost.
     */
    public function chat(Request $request, OpenRouterClient $client)
    {
        // A multi-part question can take up to OpenRouterClient::TIME_BUDGET (110 s) of lookups; give PHP room to finish.
        @set_time_limit(150);
        $ctx = WisdomAccess::context();
        if (!$ctx) {
            return response()->json(['success' => false, 'message' => 'You do not have access to Wisdom AI.'], 403);
        }

        $validated = $request->validate([
            'message' => 'required|string|max:2000',
        ]);
        $message = trim($validated['message']);
        if ($message === '') {
            return response()->json(['success' => false, 'message' => 'Message cannot be empty.'], 422);
        }

        // ponytail: count-then-call, so two in-flight requests at limit-1 can overshoot by one.
        $usage = self::usage();
        if ($usage['remaining'] <= 0) {
            return self::limited('daily_limit', "You've reached today's limit of {$usage['limit']} messages. It resets at midnight.", $usage, (int) now()->diffInSeconds(now()->addDay()->startOfDay(), true));
        }

        // Owner rule 4: USD 10 platform default; a blank or 0 per-organization value means "use the default", never "no cap".
        $budget = (float) (Resort::whereKey($ctx['resort_id'])->value('wisdom_monthly_budget') ?: config('services.wisdom_ai.resort_monthly_budget'));
        if ($budget > 0) {
            $ctx['budget_left'] = $budget - $this->monthSpend($ctx['resort_id']);   // OpenRouterClient re-checks it between rounds
            if ($ctx['budget_left'] <= 0) {
                return self::limited('resort_budget', "Your organization's monthly WAI allowance has been reached. Please contact your administrator.", $usage, (int) now()->diffInSeconds(now()->addMonthNoOverflow()->startOfMonth(), true));
            }
        }

        $userId = Auth::guard('resort-admin')->id();
        $lock = null;
        for ($slot = 0; $slot < config('services.wisdom_ai.max_in_flight', 2) && !$lock; $slot++) {
            $candidate = Cache::lock("wisdom-inflight:{$userId}:{$slot}", 300);
            $lock = $candidate->get() ? $candidate : null;
        }
        if (!$lock) {
            return self::limited('rate_limited', 'Please wait for your current question to finish before sending another.', $usage, 5);
        }

        $history = session(self::SESSION_KEY, []);
        $history[] = ['role' => 'user', 'content' => $message];
        $history = $this->trim($history);

        // Persist the user turn up-front so a failed AI call can still be retried
        // against a coherent conversation.
        session([self::SESSION_KEY => $history]);

        // Audit N5: was the session already stored when this question started? Then a logout during the provider call
        // (file/cache drivers) shows up as a missing session below.
        $sessionStored = session()->getHandler()->read(session()->getId()) !== '';

        $started = microtime(true);
        $result = ['ok' => false, 'error' => 'Something went wrong.'];
        try {
            $result = $client->chat($ctx, $history);
        } catch (\Throwable $e) {
            Log::error('Wisdom AI chat failed', ['error' => $e->getMessage()]);
        } finally {
            $lock->release();
            // Spend is recorded even when the call throws part-way (rounds already paid for). Owner rule 6: a canned
            // "could not finish" reply (exhausted) is saved as not ok — it costs money but not a daily question.
            $this->recordUsage($client, $ctx, $userId, !empty($result['ok']) && empty($result['exhausted']), $started, $budget);
        }

        if (!$result['ok']) {
            return self::loggedOutMeanwhile($sessionStored) ?? response()->json([
                'success' => false,
                'message' => $result['error'] ?? 'Something went wrong.',
                'usage'   => self::usage(),
            ], 502);
        }

        // Audit N5: whatever fails after the provider call, the logged-out check below still runs.
        try {
            [$reply, $label, $source] = self::splitSourceTag($result['reply']);
            // Owner rule 5 (audit M7): a "who might resign" answer always carries the fixed disclaimer, whatever the model wrote.
            if (collect($client->trace)->contains(fn ($t) => ($t[1]['dataset'] ?? null) === 'employee_risk_signals')) {
                $reply = rtrim($reply) . "\n\n" . self::RISK_DISCLAIMER;
            }
            // How-to question whose module WAI couldn't tell: the UI shows the user's own modules as chips.
            $modules = null;
            if (preg_match('/\[\[\s*pick_module\s*\]\]/i', $reply)) {
                $reply = rtrim(preg_replace('/\n?\[\[\s*pick_module\s*\]\]/i', '', $reply));
                $modules = \App\Services\Wisdom\ModuleGuide::modules() ?: null;
            }
            // Keep what the answer was based on (lookups only — tool, dataset, filters; never the data) so a follow-up
            // like "which of them…" can narrow the same lookup instead of guessing from the answer text.
            $lookups = implode('; ', array_map(fn ($t) => $t[0] . ' ' . json_encode($t[1], JSON_UNESCAPED_UNICODE) . ' → ' . $t[2], $client->trace));
            $history[] = array_filter(['role' => 'assistant', 'content' => $reply, 'lookups' => mb_substr($lookups, 0, 2000) ?: null]);
            session([self::SESSION_KEY => $this->trim($history)]);

            [$people, $pick] = self::peopleCards($ctx, array_keys($client->peopleRefs), $reply, $client->peoplePick);
        } catch (\Throwable $e) {
            Log::error('Wisdom AI reply handling failed', ['error' => $e->getMessage()]);
            return self::loggedOutMeanwhile($sessionStored) ?? response()->json([
                'success' => false,
                'message' => 'Something went wrong.',
                'usage'   => self::usage(),
            ], 502);
        }

        if ($ended = self::loggedOutMeanwhile($sessionStored)) {
            return $ended;
        }

        return response()->json(array_filter([
            'success'    => true,
            'reply'      => $reply,
            // Photo cards for the people the reply names (from this turn's lookups); people_pick = "which one?".
            'people'      => $people ?: null,
            'people_pick' => $pick ?: null,
            'tier'       => $ctx['tier'],
            'tier_label' => $ctx['tier_label'],
            'usage'      => self::usage(),
            // Policy / employment-law answers only (leader dashboard shows them when present).
            'label'      => $label,
            'source'     => $source,
            'modules'    => $modules,
        ], fn ($v) => $v !== null));
    }

    /** One wisdom_usage row per question that reached the provider (empty usage = never called, e.g. missing API key). */
    private function recordUsage(OpenRouterClient $client, array $ctx, $userId, bool $ok, float $started, float $budget): void
    {
        if (!$client->usage) {
            return;
        }
        try {
            DB::table('wisdom_usage')->insert([
                'resort_id'         => $ctx['resort_id'],
                'user_id'           => $userId,
                'tier'              => $ctx['tier'],
                'ok'                => $ok,
                'prompt_tokens'     => $client->usage['prompt_tokens'],
                'completion_tokens' => $client->usage['completion_tokens'],
                'cached_tokens'     => $client->usage['cached_tokens'],
                'cost'              => $client->usage['cost'],
                'tool_calls'        => $client->usage['tool_calls'],
                'duration_ms'       => (int) ((microtime(true) - $started) * 1000),
                'created_at'        => now(),
            ]);
            if ($budget > 0) {
                $this->alertBudget($ctx, $budget);
            }
        } catch (\Throwable $e) {
            Log::error('Wisdom AI usage log failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Audit N5: the user logged out while WAI was answering. With the file/cache session drivers this request would
     * otherwise save the session again at the end and sign the browser back in. 401 makes the chat screen reload.
     */
    private static function loggedOutMeanwhile(bool $sessionStored): ?\Illuminate\Http\JsonResponse
    {
        if (!$sessionStored || session()->getHandler()->read(session()->getId()) !== '') {
            return null;
        }
        session()->invalidate();
        return response()->json(['success' => false, 'message' => 'Your session has ended. Please sign in again.'], 401);
    }

    /**
     * Cards for the employees the reply names: {id, emp_id, name, role, dept, photo}. Matched by full name against the
     * asker's own resort and department scope (so it works whatever tool found them — several older tools return names
     * without ids), plus the ids this turn's lookups returned. Only the asker's resort and department scope; photo = the app's own profile-picture URL (signed / short-lived on
     * cloud storage), left out when the person has none. people_pick when a name lookup matched several people.
     */
    private static function peopleCards(array $ctx, array $empCodes, string $reply, bool $pick): array
    {
        if ($reply === '') {
            return [[], false];
        }
        $rows = DB::table('employees as e')
            ->leftJoin('resort_admins as ra', fn ($j) => $j->on('ra.id', '=', 'e.Admin_Parent_id')->where('ra.resort_id', '=', $ctx['resort_id']))
            ->leftJoin('resort_departments as d', fn ($j) => $j->on('d.id', '=', 'e.Dept_id')->where('d.resort_id', '=', $ctx['resort_id']))
            ->leftJoin('resort_positions as p', fn ($j) => $j->on('p.id', '=', 'e.Position_id')->where('p.resort_id', '=', $ctx['resort_id']))
            ->where('e.resort_id', $ctx['resort_id'])->whereNull('e.deleted_at')
            ->where(fn ($q) => $q->whereIn('e.Emp_id', array_slice($empCodes, 0, 300) ?: ['-'])->orWhereIn('e.status', ['Active', 'Onboarding', 'Offboarding']))
            ->when(isset($ctx['dept_ids']), fn ($q) => $q->whereIn('e.Dept_id', array_map('intval', (array) $ctx['dept_ids']) ?: [0]))
            ->get(['e.id', 'e.Emp_id', 'e.Admin_Parent_id', 'd.name as dept', 'p.position_title as role',
                DB::raw("TRIM(CONCAT(COALESCE(ra.first_name,''),' ',COALESCE(ra.last_name,''))) as name")]);

        // Only the people the answer actually talks about, in the order it mentions them. Audit L2: a name shared by two
        // people gets a card only for the one this turn's lookups returned (never both).
        $refs = array_flip($empCodes);
        $shared = $rows->countBy(fn ($r) => mb_strtolower($r->name));
        $named = $rows->filter(fn ($r) => $r->name !== '' && mb_stripos($reply, $r->name) !== false
                && (isset($refs[$r->Emp_id]) || $shared[mb_strtolower($r->name)] === 1))
            ->sortBy(fn ($r) => mb_stripos($reply, $r->name))->take($pick ? 10 : 8)->values();
        $default = url(config('settings.default_picture'));
        $cards = $named->map(function ($r) use ($default) {
            $photo = \App\Helpers\Common::getResortUserPicture($r->Admin_Parent_id);
            return array_filter(['id' => (int) $r->id, 'emp_id' => $r->Emp_id, 'name' => $r->name, 'role' => $r->role,
                'dept' => $r->dept, 'photo' => ($photo && $photo !== $default) ? $photo : null], fn ($v) => $v !== null && $v !== '');
        })->all();
        return [$cards, $pick && count($cards) > 1];
    }

    public function history(Request $request)
    {
        $ctx = WisdomAccess::context();
        if (!$ctx) {
            return response()->json(['success' => false, 'message' => 'No access.'], 403);
        }

        return response()->json([
            'success'    => true,
            'messages'   => array_map(fn ($m) => ['role' => $m['role'], 'content' => $m['content']], array_values(session(self::SESSION_KEY, []))),
            'tier'       => $ctx['tier'],
            'tier_label' => $ctx['tier_label'],
            'user_name'  => $ctx['user_name'],
            'can_db'     => $ctx['can_db'],
            'can_payroll'=> $ctx['can_payroll'],
            'usage'      => self::usage(),
        ]);
    }

    public function clear(Request $request)
    {
        if (!WisdomAccess::hasAccess()) {
            return response()->json(['success' => false, 'message' => 'No access.'], 403);
        }

        session()->forget(self::SESSION_KEY);
        return response()->json(['success' => true]);
    }

    /** Today's allowance for the logged-in user, shared by both bots. The app clock is Maldives time, so "today" ends at Maldives midnight. */
    public static function usage(): array
    {
        $user  = Auth::guard('resort-admin')->user();
        $limit = (int) (Resort::whereKey($user->resort_id)->value('wisdom_daily_limit')
            ?: (config('services.wisdom_ai.daily_limits')[WisdomAccess::tier()] ?? 50));
        $used  = DB::table('wisdom_usage')->where('resort_id', $user->resort_id)->where('user_id', $user->id)
            ->where('ok', true)->where('created_at', '>=', today())->count();

        return [
            'limit'     => $limit,
            'used'      => min($used, $limit),
            'remaining' => max(0, $limit - $used),
            'resets_at' => today()->addDay()->toIso8601String(),
        ];
    }

    /** Appended to every answer built on employee_risk_signals (owner rule 5). */
    const RISK_DISCLAIMER = '*These are warning signs worth a conversation, not proof and not a prediction that anyone will resign. Sick leave is a legal right, not misconduct.*';

    /** The law sources the model may name in its source tag (the law library documents) — a tag naming anything else is dropped. */
    private const SOURCES = [
        'employment_act'         => 'Maldives Employment Act (Law No. 2/2008, as amended)',
        'pension_act'            => 'Maldives Pension Act (Act No. 8/2009, as amended)',
        'ewt'                    => 'Income Tax Act (Law No. 25/2019) — MIRA EWT guide',
        'income_tax_regulation'  => 'Income Tax Regulation 2020/R-21',
        'minimum_wage_order'     => 'Minimum Wage Order (in force 1 Jan 2022)',
        'expatriates_regulation' => 'Employment of Expatriates Regulation 2023/R-111',
        'hr_guidance'            => 'General HR practice — confirm against your company policy',
    ];

    /**
     * Pulls the model's trailing "[[topic: … | source: key]]" line off a reply (see the
     * SOURCE TAG prompt rule). Returns [reply without the tag, label|null, source|null].
     * The tag only labels law and general HR guidance; company-policy answers cite their
     * document and page in the reply itself (PolicyLibrary passages).
     * A cut-off tag (small reply budget) is stripped too.
     */
    public static function splitSourceTag(string $reply): array
    {
        $label = $source = null;
        if (preg_match('/\n?\[\[\s*topic:\s*([a-z][a-z \-]{0,30}?)\s*\|\s*source:\s*([a-z_]+)\s*\]\]\s*$/i', $reply, $m)) {
            $reply = substr($reply, 0, strlen($reply) - strlen($m[0]));
            $key = strtolower($m[2]);
            if (isset(self::SOURCES[$key])) {
                $label = ($key === 'hr_guidance' ? 'HR guidance' : 'Employment law') . ' · ' . strtolower(trim($m[1]));
                $source = self::SOURCES[$key];
            }
        }
        $reply = preg_replace('/\n?\[\[\s*topic:[^\]]*\]?\]?\s*$/i', '', $reply); // partial / malformed tag
        return [rtrim($reply), $label, $source];
    }

    /** The 429 body the chat screens read: `message` is shown as the assistant's reply. */
    public static function limited(string $code, string $message, array $usage, int $retryAfter)
    {
        $retryAfter = max(1, $retryAfter);
        return response()->json([
            'success'     => false,
            'code'        => $code,
            'message'     => $message,
            'retry_after' => $retryAfter,
            'usage'       => $usage,
        ], 429, ['Retry-After' => $retryAfter]);
    }

    private function monthSpend($resortId): float
    {
        return (float) DB::table('wisdom_usage')->where('resort_id', $resortId)
            ->where('created_at', '>=', now()->startOfMonth())->sum('cost');
    }

    /** Mail the platform owner once per resort per month when spend crosses 80% of the budget. */
    private function alertBudget(array $ctx, float $budget): void
    {
        $spent = $this->monthSpend($ctx['resort_id']);
        if ($spent < 0.8 * $budget || !Cache::add("wisdom-budget-alert:{$ctx['resort_id']}:" . now()->format('Y-m'), 1, now()->endOfMonth())) {
            return;
        }
        $to = config('services.wisdom_ai.budget_alert_email') ?: optional(Settings::first())->admin_email;
        if (!$to) {
            Log::warning('Wisdom AI budget alert has no recipient', ['resort_id' => $ctx['resort_id']]);
            return;
        }
        $html = sprintf(
            "<p>Wisdom AI spend for %s (organization id %d) is USD %.2f this month, %d%% of its USD %.2f monthly budget.</p><p>AI calls stop at 100%%; raise the budget on the organization's edit page in the admin console.</p>",
            e($ctx['resort_name']), $ctx['resort_id'], $spent, (int) floor($spent / $budget * 100), $budget
        );
        Mail::send('emails.commonEmail', [
            'mainbody'   => $html,
            'resortName' => $ctx['resort_name'],
            'resortLogo' => \App\Helpers\Common::GetResortLogo($ctx['resort_id']),
        ], fn ($m) => $m->to($to)->subject("Wisdom AI budget 80% reached — {$ctx['resort_name']}"));
    }

    private function trim(array $history): array
    {
        if (count($history) > self::MAX_HISTORY) {
            $history = array_slice($history, -self::MAX_HISTORY);
        }
        return $history;
    }
}
