<?php

namespace Tests\Feature;

use App\Jobs\ClassifyUploadedDocument;
use App\Jobs\GenerateAiInsight;
use App\Services\Ai\AiComplete;
use App\Services\Ai\DocumentSorter;
use App\Services\Leave\LeaveInsights;
use App\Services\Visa\VisaAi;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Wave C applied AI, part one (Developer 5): forecast narrative, plain-English Xpat filter, e-ticket reading, receipt
 * matching, bulk document sorting, seasonal leave patterns, leave risk brief, approval inbox priority.
 * Every AI endpoint is faked and stray requests throw — never a real call.
 */
class WaveCAiPartOneTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        Mail::fake();
        Http::swap(new Factory());
        Http::fake([]);
        Http::preventStrayRequests();
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.base_url' => 'https://openrouter.test/api/v1',
            'services.openrouter.model' => 'test/standard',
            'services.openrouter.vision_model' => 'test/vision',
            'services.openrouter.tiers.fast' => 'test/fast',
            'app.file_encryption_key' => 'wave-c-test-secret',
        ]);
        DB::table('employees')->whereNotNull('device_token')->update(['device_token' => null]); // never a real push
    }

    private function aiReplies(array $json): void
    {
        Http::fake(['openrouter.test/*' => Http::response([
            'model' => 'test/x', 'choices' => [['message' => ['content' => json_encode($json)]]],
            'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 10, 'cost' => 0.0001],
        ])]);
    }

    private function category(string $type = 'Annual Leave'): int
    {
        return DB::table('leave_categories')->insertGetId(['resort_id' => $this->resortId, 'leave_type' => $type, 'number_of_days' => 30,
            'color' => '#000', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function leave(int $empId, int $categoryId, string $from, string $to, string $status = 'Pending'): int
    {
        return DB::table('employees_leaves')->insertGetId(['resort_id' => $this->resortId, 'emp_id' => $empId, 'leave_category_id' => $categoryId,
            'from_date' => $from, 'to_date' => $to, 'total_days' => Carbon::parse($from)->diffInDays(Carbon::parse($to), true) + 1,
            'reason' => 'test', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_ai_complete_caches_by_hash_records_usage_and_uses_the_task_tier()
    {
        $this->aiReplies(['summary' => 'ok']);
        $a = AiComplete::complete('visa.forecast_narrative', $this->resortId, 'sys', 'user', '{"summary":""}');
        $b = AiComplete::complete('visa.forecast_narrative', $this->resortId, 'sys', 'user', '{"summary":""}');
        $this->assertSame(['summary' => 'ok'], $a);
        $this->assertSame($a, $b);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['model'] === 'test/fast' && ($r['usage']['include'] ?? false) === true);
        $usage = DB::table('ai_usage')->where('feature', 'visa.forecast_narrative')->where('resort_id', $this->resortId)->orderBy('id')->get();
        $this->assertCount(2, $usage);
        $this->assertSame(0, (int) $usage[0]->cache_hit);
        $this->assertSame(1, (int) $usage[1]->cache_hit);

        // Http::fake stubs stack and the first match wins, so start from a fresh factory for the outage.
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(['openrouter.test/*' => Http::response('down', 502)]);
        $this->assertNull(AiComplete::complete('leave.risk_brief', $this->resortId, 'sys', 'other', ''));
        $this->assertNull(AiComplete::complete('leave.risk_brief', $this->resortId, 'sys', 'other', ''));
        $this->assertSame(0, DB::table('ai_processing_cache')->where('resort_id', $this->resortId)->where('purpose', 'ai.leave.risk_brief')->count());
    }

    public function test_forecast_narrative_never_calls_ai_on_the_page_and_shows_the_stored_summary_after_the_job()
    {
        Queue::fake();
        $cf = ['currency' => 'MVR', 'overdue' => ['count' => 1, 'amount' => 500],
            'windows' => [30 => ['total' => 1000, 'by_type' => ['visa' => ['label' => 'Visa renewals', 'amount' => 1000, 'count' => 2]]],
                          90 => ['total' => 3000, 'by_type' => ['visa' => ['label' => 'Visa renewals', 'amount' => 3000, 'count' => 5]]]]];

        $first = VisaAi::forecastNarrative($this->resortId, $cf);
        $this->assertFalse($first['ai']);
        $this->assertStringContainsString('Next 30 days: MVR 1,000', $first['text']);
        Http::assertNothingSent();
        Queue::assertPushed(GenerateAiInsight::class, 1);
        VisaAi::forecastNarrative($this->resortId, $cf);
        Queue::assertPushed(GenerateAiInsight::class, 1); // locked: no second job

        $this->aiReplies(['summary' => 'MVR 1,000 is due this month, mostly visa renewals.']);
        Queue::pushed(GenerateAiInsight::class)->first()->handle();
        $shown = VisaAi::forecastNarrative($this->resortId, $cf);
        $this->assertTrue($shown['ai']);
        $this->assertSame('MVR 1,000 is due this month, mostly visa renewals.', $shown['text']);
    }

    public function test_xpat_filter_keeps_only_whitelisted_keys_and_real_values()
    {
        $expat = DB::table('employees')->where('resort_id', $this->resortId)->where('residency_type', 'expat')->whereNotNull('nationality')->first();
        $this->assertNotNull($expat);
        $dept = DB::table('resort_departments')->where('id', $expat->Dept_id)->first();

        $this->aiReplies(['nationality' => [strtoupper($expat->nationality), 'Atlantean'], 'department' => [$dept->name, 'Nowhere'],
            'document' => 'work_permit', 'within_days' => 60, 'raw_sql' => 'DROP TABLE employees']);
        $res = $this->as('hr')->postJson(route('resort.visa.ai.xpatFilter'), ['q' => 'work permits expiring in 60 days'])->assertOk()->json();
        $this->assertSame([$expat->nationality], $res['filter']['nationality']);
        $this->assertSame([(int) $dept->id], $res['filter']['department_ids']);
        $this->assertSame('work_permit', $res['filter']['document']);
        $this->assertArrayNotHasKey('raw_sql', $res['filter']);
        $this->assertContains('Work Permit due within 60 days', $res['chips']);

        // The list re-validates whatever the browser sends back.
        $this->assertSame([], VisaAi::validateFilter($this->resortId, json_encode(['document' => 'salary', 'department_ids' => [999999999], 'nationality' => ['x']])));
        $f = ['document' => 'insurance', 'within_days' => 30];
        $this->assertTrue(VisaAi::matchesDue($f, ['insurance' => now()->addDays(10)->toDateString()]));
        $this->assertFalse(VisaAi::matchesDue($f, ['insurance' => now()->addDays(40)->toDateString()]));
        $this->assertFalse(VisaAi::matchesDue($f, ['insurance' => now()->subDay()->toDateString()]));
        $this->assertTrue(VisaAi::matchesDue($f + ['overdue' => true], ['insurance' => now()->subDay()->toDateString()]));
    }

    public function test_receipt_is_matched_deterministically_and_only_marked_paid_when_hr_confirms()
    {
        $emp = DB::table('employees')->where('resort_id', $this->resortId)->where('residency_type', 'expat')->first();
        $wpId = DB::table('work_permits')->insertGetId(['resort_id' => $this->resortId, 'employee_id' => $emp->id, 'Month' => '3', 'Currency' => 'MVR',
            'Amt' => '1250', 'Due_Date' => now()->addDays(5)->toDateString(), 'Status' => 'Unpaid', 'created_at' => now(), 'updated_at' => now()]);
        $otherId = DB::table('work_permits')->insertGetId(['resort_id' => $this->resortId, 'employee_id' => $emp->id, 'Month' => '4', 'Currency' => 'MVR',
            'Amt' => '999', 'Due_Date' => now()->addDays(5)->toDateString(), 'Status' => 'Unpaid', 'created_at' => now(), 'updated_at' => now()]);
        $liabilityId = DB::table('visa_liability_entries')->insertGetId(['resort_id' => $this->resortId, 'employee_id' => $emp->id, 'fee_type' => 'work_permit',
            'total' => 1250, 'paid' => 0, 'source_table' => 'work_permits', 'source_id' => $wpId, 'created_at' => now(), 'updated_at' => now()]);

        $this->aiReplies(['amount' => '1,250.00', 'currency' => 'MVR', 'date' => now()->toDateString(), 'reference' => 'RC-77', 'fee_type' => 'work_permit']);
        $res = $this->as('hr')->post(route('resort.visa.ai.readReceipt'), ['file' => UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF receipt 1')])
            ->assertOk()->json();
        $this->assertSame(1250.0, (float) $res['receipt']['amount']);
        $ids = array_column($res['candidates'], 'id');
        $this->assertContains($wpId, $ids);
        $this->assertNotContains($otherId, $ids);
        $this->assertSame($liabilityId, $res['candidates'][array_search($wpId, $ids)]['liability_entry_id']);
        $this->assertSame('Unpaid', DB::table('work_permits')->where('id', $wpId)->value('Status')); // proposal only

        $this->as('hr')->post(route('resort.visa.ai.receiptConfirm'), ['type' => 'work_permit', 'id' => $wpId, 'receipt_number' => 'RC-77',
            'payment_date' => now()->subDay()->toDateString()])->assertOk()->assertJson(['success' => true]);
        $row = DB::table('work_permits')->find($wpId);
        $this->assertSame('Paid', $row->Status);
        $this->assertSame('RC-77', $row->ReceiptNumber);
        $this->assertSame(now()->subDay()->toDateString(), Carbon::parse($row->Payment_Date)->toDateString());
        $this->assertEquals(1250, (float) DB::table('visa_liability_entries')->where('id', $liabilityId)->value('paid'));
        $this->as('hr')->post(route('resort.visa.ai.receiptConfirm'), ['type' => 'work_permit', 'id' => $wpId, 'receipt_number' => 'RC-77'])->assertStatus(422);
    }

    public function test_document_sorting_uses_the_file_name_first_and_queues_one_job_per_file()
    {
        $emp = DB::table('employees')->where('resort_id', $this->resortId)->whereNotNull('Emp_id')->first();
        DB::table('employees')->where('id', $emp->id)->update(['passport_number' => 'ZX9988776']);
        $parked = DocumentSorter::park($this->resortId, 'tok-a', '%PDF a', 'pdf');

        $state = DocumentSorter::classify($this->resortId, $parked, 'ZX9988776_passport.pdf');
        $this->assertSame('passport', $state['doc_type']);
        $this->assertSame('file name', $state['source']);
        $this->assertSame([(int) $emp->id], array_column($state['employees'], 'id'));
        Http::assertNothingSent(); // the name settled it

        $this->aiReplies(['doc_type' => 'medical', 'passport_number' => 'ZX 9988776', 'person_name' => 'Someone']);
        $read = DocumentSorter::classify($this->resortId, $parked, 'scan001.pdf');
        $this->assertSame('medical', $read['doc_type']);
        $this->assertSame('document', $read['source']);
        $this->assertSame([(int) $emp->id], array_column($read['employees'], 'id'));

        Queue::fake();
        $res = $this->as('hr')->post(route('FileManage.aiSort.upload'), ['files' => [
            UploadedFile::fake()->createWithContent('one.pdf', '%PDF 1'), UploadedFile::fake()->createWithContent('two.pdf', '%PDF 2'),
        ]])->assertStatus(202)->json();
        $this->assertCount(2, $res['files']);
        Queue::assertPushed(ClassifyUploadedDocument::class, 2);
        $status = $this->as('hr')->get(route('FileManage.aiSort.status', ['tokens' => array_column($res['files'], 'token')]))->assertOk()->json();
        $this->assertSame('queued', $status['files'][$res['files'][0]['token']]['status']);
        $this->assertArrayNotHasKey('path', $status['files'][$res['files'][0]['token']]);

        $this->as('employee')->post(route('FileManage.aiSort.upload'), ['files' => [UploadedFile::fake()->createWithContent('x.pdf', 'x')]])->assertStatus(403);
    }

    public function test_parked_uploads_are_encrypted_discardable_purged_after_a_day_and_filed_once()
    {
        // Storage is faked by the demo organisation (StorageHelper disk), so nothing reaches Wasabi.
        Queue::fake();
        $res = $this->as('hr')->post(route('FileManage.aiSort.upload'), ['files' => [UploadedFile::fake()->createWithContent('passport.pdf', '%PDF secret passport')]])
            ->assertStatus(202)->json();
        $token = $res['files'][0]['token'];
        $path = DocumentSorter::state($this->resortId, $token)['path'];
        $this->assertStringEndsWith('.enc', $path);
        $stored = (string) \App\Helpers\StorageHelper::get($path);
        $this->assertStringNotContainsString('secret passport', $stored);
        $this->assertSame('%PDF secret passport', DocumentSorter::parkedBytes($path));

        // A second filing of the same upload while the first holds the lock is refused.
        $lock = \Illuminate\Support\Facades\Cache::lock("ai-sort-file:{$this->resortId}:{$token}", 120);
        $this->assertTrue($lock->get());
        $emp = DB::table('employees')->where('resort_id', $this->resortId)->first();
        $this->as('hr')->post(route('FileManage.aiSort.file'), ['token' => $token, 'employee_id' => $emp->id, 'doc_type' => 'passport'])->assertStatus(409);
        $lock->release();

        // Discard deletes the parked file and the suggestion.
        $this->as('hr')->post(route('FileManage.aiSort.discard'), ['token' => $token])->assertOk();
        $this->assertFalse(\App\Helpers\StorageHelper::exists($path));
        $this->assertNull(DocumentSorter::state($this->resortId, $token));

        // The daily purge removes parked files older than 24h (and stray unencrypted ones), keeps fresh ones.
        $fresh = DocumentSorter::park($this->resortId, 'fresh', 'x', 'pdf');
        $old = "ai-sort/{$this->resortId}/" . now()->subHours(30)->format('YmdHis') . '-old.pdf.enc';
        \App\Helpers\StorageHelper::put($old, 'x');
        $legacy = "ai-sort/{$this->resortId}/legacy-uuid.pdf";
        \App\Helpers\StorageHelper::put($legacy, 'plain');
        $this->artisan('files:purge-ai-sort')->assertSuccessful();
        $this->assertTrue(\App\Helpers\StorageHelper::exists($fresh));
        $this->assertFalse(\App\Helpers\StorageHelper::exists($old));
        $this->assertFalse(\App\Helpers\StorageHelper::exists($legacy));
    }

    public function test_seasonal_patterns_find_the_peak_and_queue_the_summary()
    {
        Queue::fake();
        $cat = $this->category();
        $emp = DB::table('employees')->where('resort_id', $this->resortId)->first();
        $peak = now()->startOfMonth()->subMonths(3);
        foreach (range(0, 8) as $i) {
            $this->leave($emp->id, $cat, $peak->copy()->addDays($i)->toDateString(), $peak->copy()->addDays($i)->toDateString(), 'Approved');
        }
        $this->leave($emp->id, $cat, now()->startOfMonth()->subMonths(10)->toDateString(), now()->startOfMonth()->subMonths(10)->toDateString(), 'Approved');

        $data = LeaveInsights::seasonal($this->resortId);
        $this->assertEquals(10, $data['total_days']);
        $this->assertSame([$peak->format('Y-m')], $data['peaks']);
        $this->assertCount(24, $data['months']);

        $summary = LeaveInsights::seasonalSummary($this->resortId, $data);
        $this->assertFalse($summary['ai']);
        $this->assertNotEmpty($summary['bullets']);
        Queue::assertPushed(GenerateAiInsight::class, fn ($j) => $j->task === 'leave.seasonal_summary');
        Http::assertNothingSent();

        $this->as('hr')->get(route('leave.ai.seasonal'))->assertOk()->assertJsonStructure(['data' => ['peaks', 'months'], 'bullets', 'ai']);
    }

    public function test_risk_signals_are_deterministic_and_the_brief_is_queued_then_shown()
    {
        Queue::fake();
        $cat = $this->category('Sick Leave');
        $emp = DB::table('employees')->where('resort_id', $this->resortId)->whereNotNull('Dept_id')->first();
        $colleague = DB::table('employees')->where('resort_id', $this->resortId)->where('Dept_id', $emp->Dept_id)->where('id', '!=', $emp->id)->first();
        $from = now()->addDays(10)->toDateString();
        $to = now()->addDays(12)->toDateString();
        $id = $this->leave($emp->id, $cat, $from, $to);
        if ($colleague) {
            $this->leave($colleague->id, $cat, $from, $from, 'Approved');
        }
        foreach ([30, 50, 70] as $ago) {
            $d = now()->addDays(10)->subDays($ago)->toDateString();
            $this->leave($emp->id, $cat, $d, $d, 'Approved');
        }

        $leave = DB::table('employees_leaves')->find($id);
        $s = LeaveInsights::riskSignals($leave);
        $this->assertSame($colleague ? 1 : 0, $s['coverage']['others_away']);
        $this->assertSame(3, $s['sick_pattern']['count_90d']);
        $this->assertSame('high', $s['sick_pattern']['level']);
        $this->assertCount(count($s), LeaveInsights::signalLines($s));

        LeaveInsights::queueRiskBrief([$id]);
        Queue::assertPushed(GenerateAiInsight::class, fn ($j) => $j->task === 'leave.risk_brief' && !str_contains($j->user, (string) $emp->Emp_id));
        $this->assertNull(LeaveInsights::riskCard($leave)['brief']);
        Http::assertNothingSent();

        $this->aiReplies(['brief' => 'Third sick leave in 90 days. Cover is thin that week.']);
        Queue::pushed(GenerateAiInsight::class)->first(fn ($j) => $j->task === 'leave.risk_brief')->handle();
        $this->assertSame('Third sick leave in 90 days. Cover is thin that week.', LeaveInsights::riskCard($leave)['brief']);
    }

    public function test_priority_ranks_urgent_leave_above_routine()
    {
        $annual = $this->category();
        $sick = $this->category('Emergency Leave');
        $emp = DB::table('employees')->where('resort_id', $this->resortId)->first();
        $urgent = DB::table('employees_leaves')->find($this->leave($emp->id, $sick, now()->addDay()->toDateString(), now()->addDays(2)->toDateString()));
        $routine = DB::table('employees_leaves')->find($this->leave($emp->id, $annual, now()->addDays(40)->toDateString(), now()->addDays(45)->toDateString()));
        DB::table('employees_leaves')->where('id', $routine->id)->update(['travel_warnings' => null]);

        $p1 = LeaveInsights::priority($urgent);
        $p2 = LeaveInsights::priority($routine);
        $this->assertGreaterThan($p2['score'], $p1['score']);
        $this->assertStringContainsStringIgnoringCase('starts tomorrow', $p1['reason']); // reason is ucfirst'd
        $this->assertSame('Routine', $p2['reason']);
        $this->assertSame('low', $p2['label']);
        Http::assertNothingSent();
    }

    public function test_ticket_is_read_compared_with_the_employee_and_saved_only_on_confirm()
    {
        $cat = $this->category();
        $emp = DB::table('employees as e')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')->where('e.resort_id', $this->resortId)
            ->where('ra.email', 'not like', 'hr@%')->select('e.*', 'ra.first_name', 'ra.last_name')->first();
        $id = $this->leave($emp->id, $cat, now()->addDays(20)->toDateString(), now()->addDays(30)->toDateString());
        $this->aiReplies(['passenger_name' => strtoupper($emp->last_name . '/' . $emp->first_name . ' MR'), 'pnr' => 'ab-12c9',
            'outbound' => ['date' => now()->addDays(20)->toDateString(), 'from' => 'MLE', 'to' => 'BOM', 'flight' => '6E1132'],
            'return' => ['date' => now()->addDays(30)->toDateString(), 'from' => 'BOM', 'to' => 'MLE']]);

        $res = $this->as('hr')->post(route('leave.ai.readTicket'), ['leave_id' => $id, 'file' => UploadedFile::fake()->createWithContent('ticket.pdf', '%PDF ticket')])
            ->assertOk()->json();
        $this->assertTrue($res['ticket']['name_matches']);
        $this->assertSame('AB12C9', $res['ticket']['pnr']);
        $this->assertNull(DB::table('employees_leaves')->where('id', $id)->value('departure_date'));

        $this->as('hr')->post(route('leave.ai.applyTicket'), ['leave_id' => $id, 'departure_date' => now()->addDays(20)->toDateString(),
            'arrival_date' => now()->addDays(30)->toDateString(), 'pnr' => 'AB12C9'])->assertOk();
        $this->assertSame(now()->addDays(20)->toDateString(), Carbon::parse(DB::table('employees_leaves')->where('id', $id)->value('departure_date'))->toDateString());
        $this->assertSame('AB12C9', DB::table('leave_travel_requests')->where('leave_request_id', $id)->value('booking_reference'));

        $this->assertContains($this->as('employee')->post(route('leave.ai.applyTicket'), ['leave_id' => $id, 'arrival_date' => now()->toDateString()])->status(), [403, 404]);
        $this->assertSame(now()->addDays(30)->toDateString(), Carbon::parse(DB::table('employees_leaves')->where('id', $id)->value('arrival_date'))->toDateString());
    }
}
