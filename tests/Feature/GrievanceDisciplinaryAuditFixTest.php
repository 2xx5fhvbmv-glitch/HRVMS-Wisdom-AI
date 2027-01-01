<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\GrivanceSubmissionModel;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Grievance & disciplinary audit 2026-12-23 (new_docs/consolidated-issues.md, module 9): C1, C2, H1, H2, H4, H5, H6. */
class GrievanceDisciplinaryAuditFixTest extends TestCase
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

    private function grievance(array $extra = []): int
    {
        $cat = DB::table('grievance_categories')->insertGetId(['resort_id' => $this->resortId, 'Category_Name' => 'GDA', 'created_at' => now(), 'updated_at' => now()]);
        $sub = DB::table('grievance_subcategories')->insertGetId(['resort_id' => $this->resortId, 'Grievance_Cat_id' => $cat, 'Sub_Category_Name' => 'GDA', 'created_at' => now(), 'updated_at' => now()]);
        return DB::table('grivance_submission_models')->insertGetId($extra + [
            'resort_id' => $this->resortId, 'Grivance_id' => 'GR-' . random_int(90000, 99999), 'Committee_id' => 0, 'Grivance_Cat_id' => $cat,
            'Grivance_Sub_cat' => $sub, 'Employee_id' => $this->emp('employee')->id, 'grievance_informally' => 'No', 'Gm_Resoan' => '',
            'status' => 'pending', 'SentToGM' => 'No', 'Grivance_Submission_Type' => 'NotApplicable', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function committeeWith(string $login): int
    {
        $committee = DB::table('grievance_committee_member_parents')->insertGetId(['resort_id' => $this->resortId, 'Grivance_CommitteeName' => 'GDA', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('grievance_committee_member_children')->insert(['resort_id' => $this->resortId, 'Parent_id' => $committee, 'Committee_Member_Id' => $this->emp($login)->id, 'created_at' => now(), 'updated_at' => now()]);
        return $committee;
    }

    // C2: a deleted case's number is never handed out again, and a filed case can't be deleted.
    public function test_c2_case_numbers_are_never_reused_and_cases_are_not_deleted()
    {
        $gid = $this->grievance(['Grivance_id' => 'GR-88888']);
        GrivanceSubmissionModel::find($gid)->delete();   // an older soft delete
        DB::beginTransaction();
        $this->assertSame('GR-88889', Common::getGriveanceID());
        DB::rollBack();

        $live = $this->grievance();
        $this->as('hr')->deleteJson(route('GrievanceAndDisciplinery.grivance.DestroyGrivance', base64_encode($live)))->assertStatus(422);
        $this->assertNotNull(GrivanceSubmissionModel::find($live));
    }

    // C1: an appeal on a confidential grievance does not name the complainant to HR.
    public function test_c1_appeal_list_masks_a_confidential_complainant()
    {
        $gid = $this->grievance(['Grivance_Submission_Type' => 'Yes']);
        $employee = $this->emp('employee');
        DB::table('grievance_appeals')->insert([
            'resort_id' => $this->resortId, 'grievance_id' => $gid, 'appeal_no' => 'APL-GDA', 'submitted_by' => $employee->id,
            'submitted_at' => now(), 'status' => 'Pending', 'reason' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $res = $this->as('hr')->get(route('GrievanceAndDisciplinery.Appeals.List'), $this->ajax)->assertOk();
        $row = collect($res->json('data'))->firstWhere('AppealNo', 'APL-GDA');
        $this->assertSame('Confidential', $row['Submitter']);
        $this->assertStringNotContainsString((string) $employee->resortAdmin->last_name, $res->getContent());
    }

    // H4 + H5: a committee member doesn't close a grievance; a closed one is locked.
    public function test_h4_h5_only_hr_closes_and_a_closed_grievance_is_locked()
    {
        $committee = $this->committeeWith('supervisor');
        $gid = $this->grievance(['Assigned' => 'Yes', 'Committee_id' => $committee, 'status' => 'in_review']);
        DB::table('grivance_investigation_models')->insert(['resort_id' => $this->resortId, 'Grievance_s_id' => $gid, 'Committee_id' => $committee, 'created_at' => now(), 'updated_at' => now()]);
        $post = ['Grievant_form_id' => $gid, 'flag' => 'EditModeForCommittee', 'outcome_type' => 'Resolved', 'inves_find_recommendations' => ['findings text long enough']];

        $this->as('supervisor')->postJson(route('GrievanceAndDisciplinery.grivance.InvestigationReportStore'), $post)->assertForbidden();
        $this->assertSame('in_review', DB::table('grivance_submission_models')->where('id', $gid)->value('status'));

        DB::table('grivance_submission_models')->where('id', $gid)->update(['status' => 'resolved']);
        $this->as('hr')->postJson(route('GrievanceAndDisciplinery.grivance.InvestigationReportStore'), ['Grievant_form_id' => $gid, 'flag' => 'AssignToComittee', 'assign_to' => $committee])
            ->assertStatus(422);
        $this->assertSame('resolved', DB::table('grivance_submission_models')->where('id', $gid)->value('status'));
    }

    // H6: the complainant is never on their own case's committee.
    public function test_h6_complainant_cannot_be_on_the_committee()
    {
        $committee = $this->committeeWith('employee');
        $gid = $this->grievance();
        $this->as('hr')->postJson(route('GrievanceAndDisciplinery.grivance.InvestigationReportStore'), ['Grievant_form_id' => $gid, 'flag' => 'AssignToComittee', 'assign_to' => $committee])
            ->assertStatus(422);
        $this->assertFalse(Common::canAccessGrievance(GrivanceSubmissionModel::find($gid), $this->emp('employee')));
    }

    // H1 + H2: the HR Director sees a case someone else raised; a case can't be saved without its category.
    public function test_h1_h2_hr_head_sees_every_case_and_a_case_needs_its_category()
    {
        DB::table('disciplinary_submits')->insert([
            'resort_id' => $this->resortId, 'Disciplinary_id' => 'Disciplinary-GDA1', 'Employee_id' => $this->emp('employee')->id,
            'Category_id' => 0, 'SubCategory_id' => 0, 'Offence_id' => 0, 'Action_id' => 0, 'Severity_id' => 0,
            'status' => 'In_Review', 'Assigned' => 'Yes', 'created_by' => $this->emp('hod.housekeeping')->Admin_Parent_id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $ids = collect($this->as('hr')->get(route('GrievanceAndDisciplinery.Disciplinary.DisciplinaryIndex'), $this->ajax)->assertOk()->json('data'))
            ->pluck('Disciplinary_Id')->all();
        $this->assertContains('Disciplinary-GDA1', $ids);   // and the row with no category didn't break the list

        $before = DB::table('disciplinary_submits')->where('resort_id', $this->resortId)->count();
        $this->as('hr')->postJson(route('GrievanceAndDisciplinery.Disciplinary.StoreDisciplinary'), [
            'Employee_id' => base64_encode($this->emp('employee')->id), 'Action_id' => base64_encode(1), 'priority_level' => 'Medium',
        ])->assertStatus(422)->assertJsonValidationErrors(['Category_id', 'Offence_id', 'Severity_id'], 'errors');
        $this->assertSame($before, DB::table('disciplinary_submits')->where('resort_id', $this->resortId)->count());
    }

    // H6: nobody raises a disciplinary case against themselves.
    public function test_h6_no_disciplinary_case_against_yourself()
    {
        $this->as('hr')->postJson(route('GrievanceAndDisciplinery.Disciplinary.StoreDisciplinary'), [
            'Employee_id' => base64_encode($this->emp('hr')->id), 'Category_id' => 'x', 'Offence_id' => 'x', 'Action_id' => 'x',
            'Severity_id' => 'x', 'priority_level' => 'Medium',
        ])->assertStatus(422);
    }
}
