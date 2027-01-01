<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\disciplinarySubmit;
use App\Models\ResortAdmin;
use App\Services\CaseDeadlines;
use App\Services\DisciplinaryApproval;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Grievance N4 (approval before an action takes effect), N3 (due dates), M8 (dead settings hidden), M9 (appeal gaps). */
class DisciplinaryApprovalTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
    }

    private function row(string $table, array $data): int
    {
        return DB::table($table)->insertGetId($data + ['resort_id' => $this->resortId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Raise a case on the real endpoint; returns the row. */
    private function raise(string $by, int $accusedId): object
    {
        $cat = $this->row('disciplinary_categories_models', ['DisciplinaryCategoryName' => 'Conduct']);
        $this->as($by)->postJson(route('GrievanceAndDisciplinery.Disciplinary.StoreDisciplinary'), [
            'Employee_id' => base64_encode($accusedId), 'priority_level' => 'High', 'incident_description' => 'Late three times',
            'Category_id' => base64_encode($cat),
            'Offence_id' => base64_encode($this->row('offenses_models', ['disciplinary_cat_id' => $cat, 'OffensesName' => 'Late'])),
            'Action_id' => base64_encode($this->row('action_stores', ['ActionName' => 'Written warning'])),
            'Severity_id' => base64_encode($this->row('severity_stores', ['SeverityName' => 'Minor'])),
            'Expiry_date' => now()->addMonths(3)->format('d/m/Y'),
        ])->assertOk();
        return DB::table('disciplinary_submits')->where('resort_id', $this->resortId)->latest('id')->first();
    }

    private function decide(string $by, int $id, string $decision, ?string $reason = null)
    {
        return $this->as($by)->postJson(route('GrievanceAndDisciplinery.Disciplinary.Decision'), ['id' => base64_encode($id), 'decision' => $decision, 'reason' => $reason]);
    }

    private function state(int $id): string
    {
        return DB::table('disciplinary_submits')->where('id', $id)->value('approval_status');
    }

    private function alerts(int $employeeId, string $like): int
    {
        return DB::table('resort_notifications')->where('user_id', $employeeId)->where('message', 'like', "%{$like}%")->count();
    }

    /** Someone in the HOD's department who is not the HOD. */
    private function staffOf(string $hod): int
    {
        $h = $this->emp($hod);
        return DB::table('employees')->where('resort_id', $this->resortId)->where('Dept_id', $h->Dept_id)->where('id', '!=', $h->id)->where('rank', 6)->value('id');
    }

    public function test_department_head_then_hr_then_gm_and_only_then_the_employee()
    {
        $accused = $this->staffOf('hod.housekeeping');
        $case = $this->raise('hod.housekeeping', $accused);
        $no = $case->Disciplinary_id;
        $this->assertSame('awaiting_hr', $case->approval_status);
        $this->assertSame(1, $this->alerts($this->emp('hr')->id, $no));
        $this->assertSame(0, $this->alerts($accused, $no));
        $this->assertNull(disciplinarySubmit::find($case->id));   // dashboards, app, calendar, WAI read through this

        // Raiser and approver cannot jump the queue.
        $this->decide('hod.housekeeping', $case->id, 'confirm')->assertForbidden();
        $this->decide('gm', $case->id, 'approve')->assertForbidden();

        // HR sees it waiting, opens it, confirms it.
        $list = $this->as('hr')->get(route('GrievanceAndDisciplinery.Disciplinary.DisciplinaryIndex', ['waiting' => 1]), $this->ajax)->assertOk()->json('data');
        $this->assertSame([$no], array_column($list, 'Disciplinary_Id'));
        $this->assertTrue($list[0]['WaitingForMe']);
        $page = route('GrievanceAndDisciplinery.Disciplinary.Investigation', base64_encode($case->id));
        $this->as('hr')->get($page)->assertOk()->assertSee('Confirm case')->assertDontSee('id="uploadFile"', false);
        $this->decide('hr', $case->id, 'approve')->assertForbidden();
        $this->decide('hr', $case->id, 'confirm')->assertOk();
        $this->assertSame('awaiting_approval', $this->state($case->id));
        $this->assertSame(1, $this->alerts($this->emp('gm')->id, $no));
        $this->assertSame(0, $this->alerts($accused, $no));

        // Default approver = the GM.
        $this->as('gm')->get($page)->assertOk()->assertSee('Approve action');
        $this->as('gm')->get(route('GrievanceAndDisciplinery.Disciplinary.DisciplinaryIndex'))->assertOk()->assertSee('waiting for you to confirm or approve');
        $this->decide('gm', $case->id, 'approve')->assertOk();
        $this->assertSame('approved', $this->state($case->id));
        $this->assertSame(1, $this->alerts($accused, $no));
        $this->assertSame(1, $this->alerts($this->emp('hod.housekeeping')->id, 'was approved'));
        $this->assertNotNull(disciplinarySubmit::find($case->id));
        $this->decide('gm', $case->id, 'approve')->assertForbidden();   // once
        $this->as('hr')->get($page)->assertOk()->assertDontSee('id="caseApproval"', false);
    }

    public function test_the_accused_never_sees_a_waiting_or_rejected_case_in_the_app()
    {
        $me = $this->emp('employee');
        $case = $this->raise('hr', $me->id);
        $this->assertSame('awaiting_approval', $case->approval_status);   // HR raising it is HR's confirmation

        $detail = '/api/disciplinary/disciplinary-details/' . base64_encode($case->id);
        Passport::actingAs($me->resortAdmin, [], 'api');
        $this->assertStringNotContainsString($case->Disciplinary_id, $this->getJson('/api/disciplinary/disciplinary-dashboard')->getContent());
        $this->assertStringNotContainsString($case->Disciplinary_id, $this->getJson($detail)->getContent());

        $this->decide('gm', $case->id, 'reject')->assertStatus(422);   // a reason is needed
        $this->decide('gm', $case->id, 'reject', 'No evidence')->assertOk();
        $this->assertSame(['rejected', 'No evidence'], [$this->state($case->id), DB::table('disciplinary_submits')->where('id', $case->id)->value('approval_reason')]);
        $this->assertSame(0, $this->alerts($me->id, $case->Disciplinary_id));
        $this->assertSame(1, $this->alerts($this->emp('hr')->id, 'was not approved'));

        $case = $this->raise('hr', $me->id);
        $this->decide('gm', $case->id, 'approve')->assertOk();
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) $route->flushController();
        Passport::actingAs($me->resortAdmin, [], 'api');
        $res = $this->getJson('/api/disciplinary/disciplinary-dashboard')->assertOk();
        $this->assertStringContainsString($case->Disciplinary_id, $res->getContent());
        $this->assertStringNotContainsString('approval_status', $res->getContent());
    }

    public function test_conflicts_and_the_configured_approver()
    {
        // Setting: only the known roles are accepted. HR head = the approver.
        $save = fn ($role) => $this->as('hr')->postJson(route('GrievanceAndDisciplinery.config.DiscriplineryApprovalRole'), ['Approval_role_id' => $role]);
        $save(2)->assertStatus(422);
        $save(101)->assertOk();
        $case = $this->raise('hr', $this->emp('employee')->id);
        $this->decide('gm', $case->id, 'approve')->assertForbidden();
        $this->decide('hr', $case->id, 'approve')->assertOk();   // HR and really the configured approver

        // Against the HR head: straight to the GM, whatever the setting; the HR head sees nothing.
        $hr = $this->emp('hr');
        $case = $this->raise('admin', $hr->id);
        $this->assertSame('awaiting_approval', $case->approval_status);
        $this->decide('hr', $case->id, 'approve')->assertForbidden();
        $this->assertSame(0, $this->alerts($hr->id, $case->Disciplinary_id));
        $seen = $this->as('hr')->get(route('GrievanceAndDisciplinery.Disciplinary.DisciplinaryIndex'), $this->ajax)->json('data');
        $this->assertNotContains($case->Disciplinary_id, array_column($seen, 'Disciplinary_Id'));
        $this->assertNotSame(200, $this->as('hr')->get(route('GrievanceAndDisciplinery.Disciplinary.Investigation', base64_encode($case->id)))->status());
        $this->decide('gm', $case->id, 'approve')->assertOk();

        // Against the GM: only the master admin.
        $gm = $this->emp('gm');
        $case = $this->raise('admin', $gm->id);
        $this->decide('gm', $case->id, 'approve')->assertForbidden();
        $this->decide('hr', $case->id, 'approve')->assertForbidden();
        $this->assertSame(0, $this->alerts($gm->id, $case->Disciplinary_id));
        $this->decide('admin', $case->id, 'approve')->assertOk();

        // Nobody active in the role -> the GM.
        DB::table('disciplinary_approval_roles')->where('resort_id', $this->resortId)->update(['Approval_role_id' => 9]);
        DB::table('employees')->where('resort_id', $this->resortId)->where('rank', 9)->update(['status' => 'Inactive']);
        $this->assertSame([$gm->id], DisciplinaryApproval::approverIds(new disciplinarySubmit(['resort_id' => $this->resortId, 'Employee_id' => $this->emp('employee')->id])));

        // Another organization's user can do nothing.
        $other = new ResortAdmin(['resort_id' => $this->resortId + 1]);
        $other->is_master_admin = 1;
        $this->assertNull(DisciplinaryApproval::stepFor(disciplinarySubmit::withoutGlobalScopes()->find($case->id), $other));
    }

    private function grievance(array $extra = []): int
    {
        $cat = $this->row('grievance_categories', ['Category_Name' => 'Pay']);
        return $this->row('grivance_submission_models', $extra + [
            'Grivance_id' => 'GR-' . random_int(90000, 99999), 'Committee_id' => 0, 'Grivance_Cat_id' => $cat, 'Grivance_Sub_cat' => 0,
            'Employee_id' => $this->emp('employee')->id, 'grievance_informally' => 'No', 'Gm_Resoan' => '', 'Priority' => 'High',
            'status' => 'pending', 'SentToGM' => 'No', 'Grivance_Submission_Type' => 'NotApplicable',
        ]);
    }

    public function test_due_date_reminds_hr_once_and_the_gm_once_and_names_nobody()
    {
        $cat = $this->row('grievance_categories', ['Category_Name' => 'Safety']);
        $this->row('grivance_resoultion_time_line_models', ['HighPriority' => 5, 'MediumPriority' => 10, 'LowPriority' => 20]);
        $this->row('grivance_escaltion_models', ['Grievance_Cat_id' => $cat, 'resolved_duration' => 2]);
        $filed = now()->subDays(5)->startOfDay();
        $gid = $this->grievance(['Grivance_id' => 'GR-77001', 'Grivance_Cat_id' => $cat, 'Employee_id' => null, 'Grivance_Submission_Type' => 'No', 'created_at' => $filed, 'updated_at' => $filed]);
        $this->grievance(['Grivance_id' => 'GR-77002', 'created_at' => now()->subDays(4)]);                         // not due
        $this->grievance(['Grivance_id' => 'GR-77003', 'created_at' => now()->subDays(40), 'status' => 'resolved']); // closed
        $hidden = $this->raise('hod.housekeeping', $this->staffOf('hod.housekeeping'));
        DB::table('disciplinary_submits')->where('id', $hidden->id)->update(['created_at' => now()->subDays(60)]);
        $hr = $this->emp('hr')->id;
        $gm = $this->emp('gm')->id;
        $before = $this->alerts($hr, $hidden->Disciplinary_id);

        $this->artisan('grievance:remind-overdue')->assertExitCode(0);
        $this->artisan('grievance:remind-overdue')->assertExitCode(0);
        $this->assertSame([1, 0], [$this->alerts($hr, 'GR-77001'), $this->alerts($gm, 'GR-77001')]);
        $this->assertSame([0, 0], [$this->alerts($hr, 'GR-77002'), $this->alerts($hr, 'GR-77003')]);
        $this->assertSame($before, $this->alerts($hr, $hidden->Disciplinary_id));   // not approved = not running

        $case = \App\Models\GrivanceSubmissionModel::find($gid);
        $this->assertFalse(CaseDeadlines::isOverdue($case, CaseDeadlines::days($this->resortId)));   // the due day itself
        $this->assertSame($filed->toDateTimeString(), $case->getRawOriginal('updated_at'));

        $this->travel(2)->days();
        $this->artisan('grievance:remind-overdue')->assertExitCode(0);
        $this->artisan('grievance:remind-overdue')->assertExitCode(0);
        $this->assertSame([1, 1], [$this->alerts($hr, 'GR-77001'), $this->alerts($gm, 'GR-77001')]);
        $this->assertTrue(CaseDeadlines::isOverdue($case, CaseDeadlines::days($this->resortId)));

        $text = implode(' ', DB::table('resort_notifications')->where('message', 'like', '%GR-7700%')->pluck('message')->all());
        $this->assertDoesNotMatchRegularExpression('/anonym|confiden/i', $text);
        $rows = collect($this->as('hr')->get(route('GrievanceAndDisciplinery.grivance.GrivanceIndex'), $this->ajax)->assertOk()->json('data'));
        $this->assertTrue((bool) $rows->first(fn ($r) => str_contains(json_encode($r), 'GR-77001'))['Overdue']);
        $this->as('hr')->get(route('GrievanceAndDisciplinery.Hrdashboard'))->assertOk()->assertSee('Open cases past their due date')
            ->assertViewHas('expiredOffense', 2);   // GR-77001 and GR-77002 (6 days old, 5 allowed)
    }

    public function test_appeal_gaps_are_closed()
    {
        $me = $this->emp('employee');
        $gid = $this->grievance();
        $file = fn () => $this->as('hr')->postJson(route('GrievanceAndDisciplinery.Appeals.Store'), ['grievance_id' => $gid, 'reason' => 'Please look again at my case']);
        $file()->assertStatus(422);   // not decided

        DB::table('grivance_submission_models')->where('id', $gid)->update(['status' => 'rejected']);
        $file()->assertOk();
        $appeal = DB::table('grievance_appeals')->where('grievance_id', $gid)->latest('id')->first();
        $id = base64_encode($appeal->id);
        $this->assertGreaterThan(0, $this->alerts($this->emp('hr')->id, $appeal->appeal_no));   // the HR head

        $hearing = DB::table('grievance_appeal_hearings')->insertGetId(['appeal_id' => $appeal->id, 'hearing_date' => now()->addDay(), 'status' => 'Scheduled', 'created_at' => now(), 'updated_at' => now()]);
        $decide = fn ($d, $f = null) => $this->as('hr')->postJson(route('GrievanceAndDisciplinery.Appeals.Decide', $id), array_filter(['decision' => $d, 'final_status' => $f]));
        $decide('Upheld', 'Resolved')->assertStatus(422);
        $decide('Upheld')->assertOk();
        $this->assertSame('Rejected', DB::table('grievance_appeals')->where('id', $appeal->id)->value('status'));
        $this->assertSame(['rejected', 'Appeal Upheld'], array_values((array) DB::table('grivance_submission_models')->where('id', $gid)->first(['status', 'outcome_type'])));
        $this->as('hr')->postJson(route('GrievanceAndDisciplinery.Appeals.UpdateHearingStatus', $id), ['hearing_id' => $hearing, 'status' => 'Completed'])->assertStatus(422);
        $file()->assertStatus(422);   // a rejected appeal is final

        DB::table('grievance_appeals')->where('id', $appeal->id)->update(['status' => 'In_Hearing', 'decision' => null]);
        $decide('Overturned')->assertOk();
        $this->assertSame(['resolved', 'Appeal Overturned'], array_values((array) DB::table('grivance_submission_models')->where('id', $gid)->first(['status', 'outcome_type'])));
    }

    public function test_settings_page_shows_the_approver_and_hides_the_dead_screens()
    {
        $this->as('hr')->get(route('GrievanceAndDisciplinery.config.index'))->assertOk()
            ->assertSee('WHO APPROVES DISCIPLINARY ACTIONS')->assertDontSee('Hearing and Investigation Template')
            ->assertDontSee('id="DisciplinaryDeleationRule"', false)->assertDontSee('id="RightToBeAccompaniedForm"', false);
    }
}
