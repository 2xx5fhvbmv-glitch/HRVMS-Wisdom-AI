<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Http\Controllers\Resorts\ReportController;
use App\Models\Employee;
use App\Models\GrivanceSubmissionModel;
use App\Models\ResortAdmin;
use App\Models\ResortPosition;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Security verify round 4, developer 2: W2-F/R11-M3, W1-A, R11-M4, R11-M5, R11-D1, R11-L5, W1-B, W2-B, W2-C, W2-D. */
class SecurityVerify4DevTwoTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
    }

    private function api(string $login): ResortAdmin
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $admin = ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail();
        Passport::actingAs($admin, [], 'api');
        return $admin;
    }

    private function building(string $name = 'V4 Block', ?int $resortId = null): int
    {
        return DB::table('building_models')->insertGetId(['resort_id' => $resortId ?? $this->resortId, 'BuildingName' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function maintenance(int $raisedBy, ?int $assignedTo, string $status): int
    {
        return DB::table('maintanace_requests')->insertGetId([
            'resort_id' => $this->resortId, 'Request_id' => uniqid('V4-'), 'building_id' => $this->building(), 'FloorNo' => 1, 'RoomNo' => '101', 'Raised_By' => $raisedBy,
            'Assigned_To' => $assignedTo, 'descriptionIssues' => 'V4 leak', 'date' => now()->toDateString(), 'priority' => 'Low',
            'Status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Same shape as SecurityVerify3DevOneTest::vacancyChain. */
    private function vacancyChain(int $positionId, array $statuses, string $type = 'Permanant'): array
    {
        DB::table('job_advertisements')->updateOrInsert(['Resort_id' => $this->resortId], ['FinalApproval' => 8, 'created_at' => now(), 'updated_at' => now()]);
        $hod = $this->emp('hod.housekeeping');
        $pos = DB::table('resort_positions')->where('id', $positionId)->first();
        $vacancy = DB::table('vacancies')->insertGetId([
            'Resort_id' => $this->resortId, 'position' => $positionId, 'department' => $pos->dept_id, 'Total_position_required' => 1,
            'budgeted' => 'Yes', 'required_starting_date' => now()->addMonth()->toDateString(), 'reporting_to' => $hod->id, 'rank' => (int) $pos->Rank,
            'division' => 0, 'employee_type' => $type, 'budgeted_salary' => 0, 'propsed_salary' => 0, 'service_charge' => 'NO', 'uniform' => 'NO',
            'recruitment' => 'Internal', 'status' => 'Active', 'created_by' => $hod->Admin_Parent_id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $parent = DB::table('t_anotification_parents')->insertGetId(['Resort_id' => $this->resortId, 'V_id' => $vacancy, 'created_at' => now(), 'updated_at' => now()]);
        $child = [];
        foreach ($statuses as $rank => $status) {
            $child[$rank] = DB::table('t_anotification_children')->insertGetId(['Parent_ta_id' => $parent, 'status' => $status, 'Approved_By' => $rank, 'created_at' => now(), 'updated_at' => now()]);
        }
        return [$vacancy, $parent, $child];
    }

    private function chainStatus(int $childId): string
    {
        return (string) DB::table('t_anotification_children')->where('id', $childId)->value('status');
    }

    // W2-F / R11-M3: HR (EXCOM/HOD/Manager of HR) sees every grievance; the case's committee sees it once assigned; the
    // GM once it is escalated; nobody else (not another department's HOD).
    public function test_w2f_grievance_seen_by_hr_its_committee_and_gm_after_escalation()
    {
        $committee = DB::table('grievance_committee_member_parents')->insertGetId(['resort_id' => $this->resortId, 'Grivance_CommitteeName' => 'V4', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('grievance_committee_member_children')->insert(['resort_id' => $this->resortId, 'Parent_id' => $committee, 'Committee_Member_Id' => $this->emp('supervisor')->id, 'created_at' => now(), 'updated_at' => now()]);
        // Real category rows: the detail page inner-joins them (a missing one is a 404, not the 403 under test).
        $cat = DB::table('grievance_categories')->insertGetId(['resort_id' => $this->resortId, 'Category_Name' => 'V4', 'created_at' => now(), 'updated_at' => now()]);
        $sub = DB::table('grievance_subcategories')->insertGetId(['resort_id' => $this->resortId, 'Grievance_Cat_id' => $cat, 'Sub_Category_Name' => 'V4', 'created_at' => now(), 'updated_at' => now()]);
        $gid = DB::table('grivance_submission_models')->insertGetId([
            'resort_id' => $this->resortId, 'Grivance_id' => 'GV4-1', 'Committee_id' => 0, 'Grivance_Cat_id' => $cat, 'Grivance_Sub_cat' => $sub,
            'Employee_id' => $this->emp('employee')->id, 'grievance_informally' => 'No', 'Gm_Resoan' => '', 'status' => 'pending',
            'SentToGM' => 'No', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $g = fn () => GrivanceSubmissionModel::find($gid);
        $sees = fn (string $login) => Common::canAccessGrievance($g(), $this->emp($login));

        foreach (['hr', 'hr.manager'] as $login) {
            $this->assertTrue($sees($login), $login);
        }
        foreach (['supervisor', 'gm', 'hod.fnb', 'hod.housekeeping', 'excom'] as $login) {
            $this->assertFalse($sees($login), "{$login} before assignment");
        }

        DB::table('grivance_investigation_models')->insert(['resort_id' => $this->resortId, 'Grievance_s_id' => $gid, 'Committee_id' => $committee, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue($sees('supervisor'), 'committee member of this case');
        // A committee member without the Grievance page tick still opens their list (the route middleware no longer
        // refuses before the controller's page-tick-or-committee check); a non-member without the tick does not.
        $page = DB::table('module_pages')->where('internal_route', 'GrievanceAndDisciplinery.grivance.GrivanceIndex')->value('id');
        DB::table('resort_interal_pages_permissions')->where('resort_id', $this->resortId)->where('page_id', $page)
            ->whereIn('position_id', [$this->emp('supervisor')->Position_id, $this->emp('hod.frontoffice')->Position_id])->delete();
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->as('supervisor')->get(route('GrievanceAndDisciplinery.grivance.GrivanceIndex'), $ajax)->assertOk();
        $this->as('hod.frontoffice')->get(route('GrievanceAndDisciplinery.grivance.GrivanceIndex'), $ajax)->assertForbidden();
        $this->assertFalse($sees('gm'), 'GM before escalation');
        DB::table('grivance_submission_models')->where('id', $gid)->update(['SentToGM' => 'Yes']);
        $this->assertTrue($sees('gm'), 'GM after escalation');
        $this->assertFalse($sees('hod.housekeeping'), 'the complainant\'s own HOD');
        $this->assertNotContains($gid, Common::scopeGrievancesForViewer(GrivanceSubmissionModel::query(), $this->emp('hod.fnb'))->pluck('id')->all());

        $key = base64_encode($gid);
        $this->as('hod.housekeeping')->get(route('GrievanceAndDisciplinery.config.Investigationinfo', $key))->assertForbidden();
        $this->as('hod.housekeeping')->get(route('GrievanceAndDisciplinery.grivance.downloadReportPdf', $key))->assertForbidden();
        $this->as('hod.housekeeping')->postJson(route('GrievanceAndDisciplinery.grivance.InvestigationReportStore'), ['Grievant_form_id' => $gid, 'flag' => 'AssignToComittee', 'assign_to' => $committee])
            ->assertForbidden();
        // A committee member sees the case but does not delegate it.
        $this->as('supervisor')->postJson(route('GrievanceAndDisciplinery.grivance.InvestigationReportStore'), ['Grievant_form_id' => $gid, 'flag' => 'AssignToComittee', 'assign_to' => $committee])
            ->assertForbidden();
    }

    // W1-A: the maintenance lists use the detail page's rule — an F&B HOD sees no Housekeeping request assigned to Engineering.
    public function test_w1a_maintenance_lists_follow_the_detail_rule_for_fnb_hod()
    {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $open = $this->maintenance($this->emp('employee')->id, null, 'Open');
        $assigned = $this->maintenance($this->emp('employee')->id, $this->emp('hod.engineering')->id, 'Assigned');
        $ids = fn (string $login, string $route) => collect($this->as($login)->get(route($route), $ajax)->assertOk()->json('data'))->pluck('id')->map(fn ($v) => (int) $v)->all();

        foreach (['hr', 'hod.housekeeping'] as $login) {
            $this->assertContains($open, $ids($login, 'resort.accommodation.HrGetMaintananceRequest'), $login);
            $this->assertContains($assigned, $ids($login, 'resort.accommodation.HODtableassignTask'), $login);
        }
        $this->assertNotContains($open, $ids('hod.fnb', 'resort.accommodation.HrGetMaintananceRequest'));
        $this->assertNotContains($assigned, $ids('hod.fnb', 'resort.accommodation.HODtableassignTask'));
        $this->assertContains($assigned, $ids('hod.engineering', 'resort.accommodation.HODtableassignTask'), 'the assignee');

        // The shared rule itself: a request merely RAISED by someone in my reporting line is not mine to see.
        $sees = fn (string $login, int $id) => Common::scopeMaintenanceRequestsForViewer(\App\Models\MaintanaceRequest::where('maintanace_requests.id', $id), $this->emp($login))->exists();
        DB::table('employees')->where('id', $this->emp('employee')->id)->update(['reporting_to' => $this->emp('manager')->id]);
        $this->assertFalse($sees('manager', $open));
        DB::table('maintanace_requests')->where('id', $open)->update(['Assigned_To' => $this->emp('employee')->id]);
        $this->assertTrue($sees('manager', $open), 'assigned to someone in my reporting line');
        // Engineering leaders action every request; the GM sees all (founder M6 / hasFullDataAccess).
        $unassigned = $this->maintenance($this->emp('employee')->id, null, 'pending');
        foreach (['hod.engineering', 'gm'] as $login) {
            $this->assertTrue($sees($login, $unassigned), $login);
        }
        $this->assertFalse($sees('hod.fnb', $unassigned));
    }

    // R11-M4: the by-id applicant endpoints are department-scoped.
    public function test_r11m4_applicant_by_id_endpoints_are_department_scoped()
    {
        $kitchen = $this->emp('hod.kitchen');
        $vacancy = DB::table('vacancies')->insertGetId(['Resort_id' => $this->resortId, 'department' => $kitchen->Dept_id, 'position' => $kitchen->Position_id,
            'status' => 'Active', 'Total_position_required' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $applicant = DB::table('applicant_form_data')->insertGetId(['resort_id' => $this->resortId, 'Parent_v_id' => $vacancy, 'first_name' => 'Vfour',
            'last_name' => 'Applicant', 'notes' => 'V4 private note', 'created_at' => now(), 'updated_at' => now()]);
        $url = route('resort.ta.getApplicantWiseNotes', base64_encode($applicant));

        $this->as('hod.fnb')->getJson($url)->assertNotFound()->assertJsonMissing(['notes' => 'V4 private note']);
        $this->as('hod.kitchen')->getJson($url)->assertOk()->assertJsonPath('notes', 'V4 private note');
        $this->as('hr')->getJson($url)->assertOk()->assertJsonPath('notes', 'V4 private note');
        $this->as('hod.fnb')->get(route('resort.ta.TaUserApplicantsSideBar', base64_encode($applicant)))->assertNotFound();
    }

    // R11-M5: report PDFs and the resignation page follow their list's viewer rule.
    public function test_r11m5_report_pdfs_and_resignation_page_refuse_outsiders()
    {
        $reporter = $this->emp('employee');
        $incident = DB::table('incidents')->insertGetId(['resort_id' => $this->resortId, 'incident_id' => 'INC-V4', 'incident_name' => 'V4 slip',
            'reporter_id' => $reporter->id, 'victims' => '[]', 'incident_date' => now()->toDateString(), 'incident_time' => '10:00', 'category' => 0,
            'subcategory' => 0, 'involved_employees' => '[]', 'status' => 'Approved', 'created_by' => 0, 'modified_by' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->as('hod.fnb')->get(route('incident.downloadReportPdf', base64_encode($incident)))->assertForbidden();
        $this->assertNotSame(403, $this->as('hod.housekeeping')->get(route('incident.downloadReportPdf', base64_encode($incident)))->status());

        // Advance salary approval PDF: HR / Finance / GM only (refused before the record is even looked up).
        $this->as('hod.fnb')->get(route('people.advance-salary.downloadApprovalPdf', 999999999))->assertForbidden();
        $this->as('hr')->get(route('people.advance-salary.downloadApprovalPdf', 999999999))->assertNotFound();

        $resignation = DB::table('employee_resignation')->insertGetId(['resort_id' => $this->resortId, 'employee_id' => $reporter->id, 'reason' => 0,
            'resignation_date' => now()->toDateString(), 'hod_id' => $this->emp('hod.housekeeping')->id, 'hr_id' => $this->emp('hr')->id,
            'status' => 'Pending', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['hod.fnb', 'supervisor'] as $login) {
            $this->as($login)->get(route('people.employee-resignation.show', base64_encode($resignation)))->assertForbidden();
            $this->as($login)->get(route('people.employee-resignation.downloadApprovalPdf', base64_encode($resignation)))->assertForbidden();
        }
        $this->assertNotSame(403, $this->as('hod.housekeeping')->get(route('people.employee-resignation.show', base64_encode($resignation)))->status());
        // HR department heads see every resignation, incl. a legacy row with no hod_id / hr_id (list and page).
        DB::table('employee_resignation')->where('id', $resignation)->update(['hod_id' => null, 'hr_id' => null]);
        foreach (['hr', 'hr.manager'] as $login) {
            $this->assertNotSame(403, $this->as($login)->get(route('people.employee-resignation.show', base64_encode($resignation)))->status(), $login);
            $ids = collect($this->as($login)->get(route('people.employee-resignation.index'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json('data'))
                ->pluck('id')->map(fn ($v) => (int) $v)->all();
            $this->assertContains($resignation, $ids, $login);
        }
    }

    // R11-D1: salary and passport/personal report columns are restricted; L&D leadership is department-scoped in reports.
    public function test_r11d1_restricted_report_columns_and_ld_scope()
    {
        $fields = function (string $login) {
            $this->as($login);
            $c = new ReportController;
            $m = new \ReflectionMethod($c, 'reportFieldCatalog');
            return $m->invoke($c)['People & Employees']['Employees']['fields'] ?? [];
        };
        $hr = $fields('hr');
        $this->assertContains('Basic Salary', $hr);
        $this->assertContains('Passport Number', $hr);
        $fin = $fields('finance');
        $this->assertContains('Basic Salary', $fin);
        $this->assertNotContains('Passport Number', $fin);
        $hod = $fields('hod.fnb');
        $this->assertContains('Employee Name', $hod);
        $this->assertNotContains('Basic Salary', $hod);
        $this->assertNotContains('Passport Number', $hod);

        // An L&D Manager has hasFullDataAccess (training screens) but reports cover their own department only.
        $fnb = $this->emp('hod.fnb');
        DB::table('resort_positions')->where('id', $fnb->Position_id)->update(['position_title' => 'L&D Manager']);
        $this->as('hod.fnb');
        $this->assertTrue(Common::hasFullDataAccess());
        $this->assertSame([(int) $fnb->Dept_id], Common::canRunReport('general'));
        // ...and the predefined module reports (not L&D's own) refuse them too.
        $this->as('hod.fnb')->get(route('resort.report.accommodation.index'))->assertForbidden();
        $this->as('hod.fnb')->get(route('resort.report.employee.index'))->assertForbidden();
        $this->as('hr');
        $this->assertNull(Common::canRunReport('general'));
        $this->assertNotSame(403, $this->as('hr')->get(route('resort.report.accommodation.index'))->status());

        // Pay reports (custom 'payroll' entities, Payroll and Salary Advance reports): HR / Finance HOD/EXCOM only.
        $this->as('finance');
        $this->assertNull(Common::canRunReport('payroll'));
        $this->assertNotSame(403, $this->as('finance.manager')->get(route('resort.report.payroll.index'))->status());
        DB::table('employees')->where('id', $this->emp('finance.manager')->id)->update(['rank' => 4]);
        $this->as('finance.manager');
        $this->assertFalse(Common::canRunReport('payroll'));
        $this->as('finance.manager')->get(route('resort.report.payroll.index'))->assertForbidden();
        $this->as('finance.manager')->get(route('resort.report.salary_advance_loan.index'))->assertForbidden();
    }

    // R11-L5: a job-ad link can only be generated for this resort's vacancy, and must point at this application.
    public function test_r11l5_job_ad_link_needs_own_vacancy_and_own_host()
    {
        $other = DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $this->assertNotNull($other);
        $foreignVacancy = DB::table('vacancies')->insertGetId(['Resort_id' => $other, 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
        $foreignParent = DB::table('t_anotification_parents')->insertGetId(['Resort_id' => $other, 'V_id' => $foreignVacancy, 'created_at' => now(), 'updated_at' => now()]);
        $foreignChild = DB::table('t_anotification_children')->insertGetId(['Parent_ta_id' => $foreignParent, 'status' => 'Active', 'Approved_By' => 8, 'created_at' => now(), 'updated_at' => now()]);
        [, , $own] = $this->vacancyChain($this->emp('supervisor')->Position_id, [3 => 'Approved', 7 => 'Approved', 8 => 'ForwardedToNext']);
        $post = fn ($child, $link) => $this->as('hr')->postJson(route('resort.ta.GenrateAdvLink'),
            ['ta_child_id' => $child, 'link' => $link, 'link_Expiry_date' => now()->addMonth()->format('d/m/Y')]);

        $post($foreignChild, url('/apply/x'))->assertNotFound();
        $post($own[8], 'https://evil.example/apply')->assertStatus(422);
        $post($own[8], 'javascript:alert(1)')->assertStatus(422);
        $this->assertFalse(DB::table('application_links')->whereIn('ta_child_id', [$foreignChild, $own[8]])->exists());
    }

    // W1-B: free beds / room capacity stay hidden from department-scoped heads in the bed-assign endpoints; the
    // amenities list never pairs a room with another resort's building.
    public function test_w1b_room_inventory_siblings_and_building_join()
    {
        $building = $this->building();
        $fnb = Employee::where('resort_id', $this->resortId)->where('Dept_id', $this->emp('hod.fnb')->Dept_id)->where('id', '!=', $this->emp('hod.fnb')->id)->firstOrFail();
        $type = DB::table('accommodation_types')->insertGetId(['resort_id' => $this->resortId, 'AccommodationName' => 'V4 Type', 'created_at' => now(), 'updated_at' => now()]);
        $room = DB::table('available_accommodation_models')->insertGetId(['resort_id' => $this->resortId, 'BuildingName' => $building, 'Floor' => 1,
            'Accommodation_type_id' => $type, 'RoomType' => (int) $fnb->rank, 'RoomNo' => '101', 'blockFor' => 'Male', 'Capacity' => 2, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('assing_accommodations')->insert(['resort_id' => $this->resortId, 'available_a_id' => $room, 'emp_id' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $beds = fn () => $this->postJson('/api/accommodation/emp-list-with-available-bed', ['room_type' => 6, 'available_a_id' => $room])->assertOk()->json('accomodation_data.bed_data');

        $this->api('hr');
        $this->assertCount(1, $beds());
        $this->assertNotEmpty($this->getJson("/api/accommodation/hr-bed-assign/{$fnb->id}")->assertOk()->json('bed_assign'));
        $this->api('hod.fnb');
        $this->assertSame([], $beds());
        $this->assertSame([], $this->getJson("/api/accommodation/hr-bed-assign/{$fnb->id}")->assertOk()->json('bed_assign'));

        // A room of this resort whose BuildingName points at another resort's building: no foreign building name.
        $other = DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $foreign = $this->building('V4 Foreign Tower', $other);
        $cat = DB::table('inventory_category_models')->insertGetId(['resort_id' => $this->resortId, 'CategoryName' => 'V4', 'created_at' => now(), 'updated_at' => now()]);
        $item = DB::table('inventory_modules')->insertGetId(['resort_id' => $this->resortId, 'Inv_Cat_id' => $cat, 'ItemName' => 'V4 Fan', 'ItemCode' => 'F1', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$building, $foreign] as $b) {
            $r = DB::table('available_accommodation_models')->insertGetId(['resort_id' => $this->resortId, 'BuildingName' => $b, 'Floor' => 1,
                'Accommodation_type_id' => $type, 'RoomNo' => '2' . $b, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('available_accommodation_inv_items')->insert(['Available_Acc_id' => $r, 'Item_id' => $item, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('assing_accommodations')->insert(['resort_id' => $this->resortId, 'available_a_id' => $r, 'emp_id' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        $rows = collect($this->as('hr')->get(route('resort.accommodation.Aminities'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json('data'));
        $this->assertTrue($rows->contains(fn ($r) => str_starts_with((string) $r['Location'], 'V4 Block')));
        $this->assertFalse($rows->contains(fn ($r) => str_contains((string) $r['Location'], 'V4 Foreign Tower')));
    }

    // W2-B: hold and reject wait for earlier stages; a held request resumes on approve; no hire into a Closed or full vacancy.
    public function test_w2b_stage_order_hold_resume_and_hire_checks()
    {
        $pos = $this->emp('supervisor')->Position_id;
        [, $parent, $c] = $this->vacancyChain($pos, [3 => 'Active', 7 => 'Active', 8 => 'Active']);
        $this->as('finance')->postJson(route('resort.ta.HiringNotification'), ['ta_id' => $c[7], 'HoldDate' => now()->addWeek()->toDateString()])->assertStatus(422);
        $this->as('finance')->postJson(route('resort.ta.RejectionVcancies'), ['Rejectio_ta_id' => $c[7], 'New_Vacancy_Rejected' => 'no'])->assertStatus(422);
        $this->assertSame('Active', $this->chainStatus($c[7]), 'HR has not approved yet');

        DB::table('t_anotification_children')->where('id', $c[3])->update(['status' => 'Approved']);
        $this->as('finance')->postJson(route('resort.ta.HiringNotification'), ['ta_id' => $c[7], 'HoldDate' => now()->addWeek()->toDateString()])->assertOk();
        $this->assertSame('Hold', $this->chainStatus($c[7]));
        $this->as('finance')->postJson(route('resort.ta.ApprovedVcancies'), ['ta_id' => $parent, 'Child_ta_id' => $c[7]])->assertOk();
        $this->assertNotSame('Hold', $this->chainStatus($c[7]), 'resumed');

        // Hire checks (the shared helper every hire path calls, then Mark as Recruited end to end).
        $form = ['first_name' => 'Vfour', 'last_name' => 'Casual', 'passport_number' => 'V4P123', 'nationality' => 'Maldivian', 'reporting_to' => $this->emp('hr')->id];
        [$closed] = $this->vacancyChain($pos, [3 => 'Approved', 7 => 'Approved', 8 => 'ForwardedToNext'], 'Casual/Agency');
        DB::table('vacancies')->where('id', $closed)->update(['status' => 'Closed']);
        $this->assertNotNull(Common::vacancyHireBlockReason($this->resortId, $closed));
        $this->as('hr')->postJson(route('resort.vacancies.markRecruited', $closed), $form)->assertStatus(422)
            ->assertJsonPath('message', 'This vacancy is closed. Reopen it before hiring into it.');

        [$full] = $this->vacancyChain($pos, [3 => 'Approved', 7 => 'Approved', 8 => 'ForwardedToNext'], 'Casual/Agency');
        $this->assertNull(Common::vacancyHireBlockReason($this->resortId, $full));
        DB::table('employees')->where('id', $this->emp('supervisor')->id)->update(['vacancy_id' => $full]);
        $this->as('hr')->postJson(route('resort.vacancies.markRecruited', $full), $form)->assertStatus(422)
            ->assertJsonPath('message', 'This vacancy\'s headcount (1) is already filled.');
        $this->assertSame(1, DB::table('employees')->where('vacancy_id', $full)->count());
    }

    // W2-C: rank 4 in Engineering/HR and demoting a privileged position are HR-head only; title stamping is HR-head only;
    // FindResortHR never picks a departed HR head.
    public function test_w2c_rank_protection_title_stamp_and_active_hr()
    {
        $engDept = $this->emp('hod.engineering')->Dept_id;
        $engPos = ResortPosition::where('resort_id', $this->resortId)->where('dept_id', $engDept)->whereNotIn('Rank', [1, 2, 3, 4, 7, 8])->firstOrFail();
        $hrPos = ResortPosition::find($this->emp('hr.manager')->Position_id);
        $refused = function (callable $save) {
            try {
                $save();
            } catch (HttpException $e) {
                return $e->getStatusCode() === 403;
            }
            return false;
        };

        $this->as('hod.fnb');
        $this->assertTrue($refused(fn () => tap($engPos->fresh())->forceFill(['Rank' => 4])->save()), 'rank 4 in Engineering');
        $this->assertTrue($refused(fn () => tap($hrPos->fresh())->forceFill(['Rank' => 6])->save()), 'demoting an HR HOD position');
        $this->assertSame((int) $engPos->Rank, (int) $engPos->fresh()->Rank);
        $this->assertSame((int) $hrPos->Rank, (int) $hrPos->fresh()->Rank);

        // Title stamping (Security Officer = rank 10) is for the HR head only.
        DB::table('resort_positions')->where('id', $engPos->id)->update(['position_title' => 'Security Officer', 'employee_category' => null]);
        $this->assertSame(6, (int) Common::GetResortPositionWiseRank($engPos->id, 6, $this->resortId));
        $this->as('hr');
        $this->assertSame(10, (int) Common::GetResortPositionWiseRank($engPos->id, 6, $this->resortId));

        $head = Common::FindResortHR($this->resortId);
        $this->assertNotNull($head);
        DB::table('employees')->where('id', $head->id)->update(['status' => 'Inactive']);
        $this->assertNotSame($head->id, optional(Common::FindResortHR($this->resortId))->id);
    }

    // W2-D: array names are a 400/422, never a 500; an unchanged legacy emergency-contact name doesn't block a save.
    public function test_w2d_profile_array_input_and_unchanged_emergency_names()
    {
        $this->api('employee');
        $this->postJson('api/resort/profile-personal-update', ['first_name' => ['x'], 'last_name' => 'Ok', 'personal_phone' => '+960 7654321'])->assertStatus(400);
        $this->postJson('api/resort/profile-personal-update', ['first_name' => 'Ok', 'last_name' => 'Ok', 'personal_phone' => ['+960']])->assertStatus(400);
        $this->as('employee')->postJson(route('resort.Updateuser.profile'), ['first_name' => ['x'], 'last_name' => 'Ok'])->assertStatus(422);

        $emp = $this->emp('employee');
        DB::table('employees')->where('id', $emp->id)->update(['emg_cont_first_name' => 'Ali2', 'emg_cont_last_name' => 'Legacy3']);
        $save = fn (array $names) => $this->as('hr')->postJson(route('employee.update.emergency-contacts'), $names + ['employee_id' => $emp->id, 'emg_cont_no' => '+960 7000001']);
        $save(['emg_cont_first_name' => 'Ali2', 'emg_cont_last_name' => 'Legacy3'])->assertOk()->assertJsonPath('success', true);
        $this->assertSame('+9607000001', str_replace(' ', '', (string) DB::table('employees')->where('id', $emp->id)->value('emg_cont_no')));
        $save(['emg_cont_first_name' => 'R2D2', 'emg_cont_last_name' => 'Legacy3'])->assertStatus(422);
        $save(['emg_cont_first_name' => ['x'], 'emg_cont_last_name' => 'Legacy3'])->assertStatus(422);
    }

    // W2-D: web training attendance history — HR / L&D, the employee, their reporting line; a trainer sees only their sessions.
    public function test_w2d_training_attendance_history_access()
    {
        $emp = $this->emp('employee');
        $program = fn ($name, $trainer = null) => DB::table('learning_programs')->insertGetId(['resort_id' => $this->resortId, 'name' => $name, 'trainer' => $trainer, 'created_at' => now(), 'updated_at' => now()]);
        $schedule = fn ($p) => DB::table('training_schedules')->insertGetId(['resort_id' => $this->resortId, 'training_id' => $p, 'start_date' => now()->toDateString(),
            'end_date' => now()->toDateString(), 'status' => 'Ongoing', 'created_at' => now(), 'updated_at' => now()]);
        $mine = $schedule($program('V4 Taught', $this->emp('hod.fnb')->id));
        $other = $schedule($program('V4 Other'));
        foreach ([$mine, $other] as $s) {
            DB::table('training_attendance')->insert(['training_schedule_id' => $s, 'employee_id' => $emp->id, 'attendance_date' => now()->toDateString(), 'status' => 'Present', 'created_at' => now(), 'updated_at' => now()]);
        }
        $url = route('attendance.history.data', base64_encode($emp->id));
        $rows = fn (string $login) => collect($this->as($login)->getJson($url)->assertOk()->json('data'))->pluck('training_schedule_id')->map(fn ($v) => (int) $v)->sort()->values()->all();

        $this->as('hod.frontoffice')->getJson($url)->assertForbidden();
        $this->as('hod.frontoffice')->get(route('attendance.history.page', base64_encode($emp->id)))->assertForbidden();
        $this->assertSame([$mine, $other], $rows('hr'));
        $this->assertSame([$mine, $other], $rows('employee'));
        $this->assertSame([$mine], $rows('hod.fnb'), 'trainer: own sessions only');
        DB::table('employees')->where('id', $emp->id)->update(['reporting_to' => $this->emp('hod.frontoffice')->id]);
        $this->assertSame([$mine, $other], $rows('hod.frontoffice'), 'reporting line');
    }

    // Learning feedback response (sibling of the interview viewResponse): HR / L&D / GM or the participant who gave it.
    public function test_learning_feedback_response_is_not_resort_wide()
    {
        $emp = $this->emp('employee');
        $form = DB::table('training_feedback_form')->insertGetId(['resort_id' => $this->resortId, 'form_name' => 'V4', 'form_structure' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $resp = DB::table('training_feedback_responses')->insertGetId(['form_id' => $form, 'training_id' => 0, 'participant_id' => $emp->id, 'responses' => '{"q1":"V4 candid"}', 'created_at' => now(), 'updated_at' => now()]);
        $url = route('feedback-form.viewResponse', [base64_encode($form), base64_encode($resp)]);
        $this->as('hod.frontoffice')->getJson($url)->assertForbidden()->assertDontSee('V4 candid');
        $this->as('hr')->getJson($url)->assertOk()->assertSee('V4 candid');
        $this->as('employee')->getJson($url)->assertOk();
    }
}
