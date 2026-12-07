<?php

namespace Tests\Feature;

use App\Events\ResortNotificationEvent;
use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Models\ApplicantOfferContract;
use App\Models\ResortAdmin;
use App\Models\TaDocumentTemplate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Security audit run-5, Talent Acquisition: U3, U5, N3/W7, P24 and the two broken legit flows. */
class SecurityRound5TalentTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private const PDF = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();   // fakes the StorageHelper disk
        Storage::fake('public');
        $this->withoutMiddleware(ThrottleRequests::class);
        Mail::fake();
    }

    private function otherResortId(): int
    {
        return (int) DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
    }

    private function applicant(int $resortId, string $email = 'r5.candidate@example.test'): int
    {
        return DB::table('applicant_form_data')->insertGetId([
            'resort_id' => $resortId, 'Parent_v_id' => 0, 'marital_status' => 'Single', 'terms_conditions' => 1, 'NotiesPeriod' => 0,
            'first_name' => 'Round', 'last_name' => 'Five', 'email' => $email, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function statusRow(int $applicant, int $rank, string $status): int
    {
        return DB::table('applicant_wise_statuses')->insertGetId(['Applicant_id' => $applicant, 'As_ApprovedBy' => $rank, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function pdfUpload(string $name = 'cv.pdf'): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'r5'); file_put_contents($tmp, self::PDF);
        return new UploadedFile($tmp, $name, 'application/pdf', null, true);
    }

    /** Swap the StorageHelper disk for one whose write fails ('write') or reads back other bytes ('read'). */
    private function breakDisk(string $mode): void
    {
        $real = StorageHelper::disk();
        $broken = new class($real, $mode) {
            public function __construct(private $real, private string $mode) {}
            public function put(...$a) { return $this->mode === 'write' ? false : $this->real->put(...$a); }
            public function get($path) { return $this->mode === 'read' ? Common::encryptFileBytes('not the same bytes') : $this->real->get($path); }
            public function __call($m, $a) { return $this->real->$m(...$a); }
        };
        (new \ReflectionClass(StorageHelper::class))->setStaticPropertyValue('cachedDisk', $broken);
    }

    // U3 + N18
    public function test_offline_interview_is_hr_only_and_documents_are_private()
    {
        $oi = DB::table('offline_interviews')->insertGetId(['resort_id' => $this->resortId, 'wizard_status' => 'In Progress', 'current_step' => 2, 'created_at' => now(), 'updated_at' => now()]);

        $this->as('employee')->postJson(route('offline-interview.saveStep3'), ['offline_interview_id' => $oi, 'documents' => [$this->pdfUpload()]])->assertStatus(403);
        $this->as('employee')->postJson(route('offline-interview.finalize'), ['offline_interview_id' => $oi, 'is_selected' => 'Yes'])->assertStatus(403);
        $this->as('employee')->getJson(route('offline-interview.index'))->assertStatus(403);
        $this->assertFalse(DB::table('offline_interview_documents')->where('offline_interview_id', $oi)->exists());

        $this->as('hr')->post(route('offline-interview.saveStep3'), ['offline_interview_id' => $oi, 'documents' => [$this->pdfUpload()]])->assertOk();
        $doc = DB::table('offline_interview_documents')->where('offline_interview_id', $oi)->first();
        $this->assertSame([], Storage::disk('public')->allFiles(), 'nothing may land on the public disk');
        $this->assertStringEndsWith('.pdf.enc', $doc->file_path);
        $this->assertStringContainsString('/private/talent_acquisition/offline/oi-' . $oi . '/', $doc->file_path);
        $this->assertStringNotContainsString('%PDF', StorageHelper::get($doc->file_path));

        $res = $this->as('hr')->get(route('offline-interview.document', $doc->id))->assertOk();
        $this->assertSame(self::PDF, $res->getContent());
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->as('employee')->get(route('offline-interview.document', $doc->id))->assertStatus(403);

        $foreignOi = DB::table('offline_interviews')->insertGetId(['resort_id' => $this->otherResortId(), 'created_at' => now(), 'updated_at' => now()]);
        $foreignDoc = DB::table('offline_interview_documents')->insertGetId(['offline_interview_id' => $foreignOi, 'category' => 'documents', 'original_name' => 'x.pdf', 'file_path' => $doc->file_path, 'created_at' => now(), 'updated_at' => now()]);
        $this->as('hr')->get(route('offline-interview.document', $foreignDoc))->assertNotFound();

        // the new login's email must be free and well-formed
        $this->as('hr')->postJson(route('offline-interview.finalize'), ['offline_interview_id' => $oi, 'is_selected' => 'Yes', 'override_email' => 'gm@demo.thewisdom.ai'])
            ->assertStatus(422)->assertJsonValidationErrors('override_email');
        $this->as('hr')->postJson(route('offline-interview.finalize'), ['offline_interview_id' => $oi, 'is_selected' => 'Yes', 'override_email' => 'not an email'])
            ->assertStatus(422)->assertJsonValidationErrors('override_email');
        $this->assertNull(DB::table('offline_interviews')->where('id', $oi)->value('created_employee_id'));
    }

    // U5
    public function test_private_store_throws_unless_the_object_reads_back_intact()
    {
        $this->breakDisk('write');
        $this->assertThrows(fn () => ApplicantOfferContract::storeFile($this->resortId, 'contract', 1, self::PDF, 'pdf'), \RuntimeException::class);
        $this->assertThrows(fn () => TaDocumentTemplate::storeFile($this->resortId, 'contract', self::PDF), \RuntimeException::class);

        $this->breakDisk('read');
        $this->assertThrows(fn () => ApplicantOfferContract::storeFile($this->resortId, 'contract', 1, self::PDF, 'pdf'), \RuntimeException::class);
    }

    // U5: the move command keeps the public copy and the old path when the private write fails
    public function test_move_command_leaves_row_and_public_copy_when_the_write_fails()
    {
        $legacy = 'offer_letters/' . $this->resortId . '/offer_letter_r5.pdf';
        Storage::disk('public')->put($legacy, self::PDF);
        $row = ApplicantOfferContract::create([
            'applicant_id' => $this->applicant($this->resortId), 'applicant_status_id' => 0, 'resort_id' => $this->resortId,
            'type' => 'offer_letter', 'status' => 'Sent', 'token' => Str::uuid()->toString(), 'file_path' => $legacy,
        ]);

        $this->breakDisk('read');
        $this->artisan('ta:move-offer-files')->assertExitCode(1);
        $this->assertSame($legacy, $row->fresh()->file_path);
        $this->assertTrue(Storage::disk('public')->exists($legacy));
    }

    // U3 backfill: old offline-interview documents move off the public disk; the offer-letter link follows.
    public function test_offline_interview_files_move_to_private_storage()
    {
        $oi = DB::table('offline_interviews')->insertGetId(['resort_id' => $this->resortId, 'created_at' => now(), 'updated_at' => now()]);
        $paths = [];
        foreach ([1, 2, 3] as $i) {   // more than one row: a moved row must not make the loop skip the next
            $paths[$i] = "offline_interviews/{$oi}/oi_r5_{$i}.pdf";
            Storage::disk('public')->put($paths[$i], self::PDF . $i);
            DB::table('offline_interview_documents')->insert(['offline_interview_id' => $oi, 'original_name' => "doc{$i}.pdf",
                'file_path' => $paths[$i], 'category' => 'documents', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('offline_interviews')->where('id', $oi)->update(['offer_letter_path' => $paths[3]]);

        $this->artisan('ta:move-offline-interview-files')->assertExitCode(0);

        foreach ([1, 2, 3] as $i) {
            $new = DB::table('offline_interview_documents')->where('offline_interview_id', $oi)->where('original_name', "doc{$i}.pdf")->value('file_path');
            $this->assertStringEndsWith('.pdf.enc', $new);
            $this->assertStringContainsString('/private/talent_acquisition/offline/oi-' . $oi . '/', $new);
            $this->assertSame(self::PDF . $i, ApplicantOfferContract::readFile($new));
            $this->assertFalse(Storage::disk('public')->exists($paths[$i]));
        }
        $this->assertStringEndsWith('.enc', DB::table('offline_interviews')->where('id', $oi)->value('offer_letter_path'));
    }

    // N3/W7
    public function test_interview_request_needs_hr_or_the_round_holder_and_a_matching_status_row()
    {
        $mine = $this->applicant($this->resortId);
        $other = $this->applicant($this->resortId, 'r5.other@example.test');
        $statusId = $this->statusRow($mine, 3, 'Sortlisted');
        $othersStatus = $this->statusRow($other, 3, 'Sortlisted');
        $url = route('resort.ta.InterviewRequest');
        $body = ['ApplicantID' => base64_encode($mine), 'ApplicantStatus_id' => base64_encode($statusId), 'TimeSlotsFormdate' => now()->addDays(3)->toDateString(),
            'ResortInterviewtime' => '10:00', 'ApplicantInterviewtime' => '10:00'];

        $this->as('employee')->postJson($url, $body)->assertStatus(403);
        $this->as('hr')->postJson($url, ['ApplicantStatus_id' => base64_encode($othersStatus)] + $body)->assertStatus(404);
        $this->as('hr')->postJson($url, ['ApplicantID' => base64_encode($this->applicant($this->otherResortId()))] + $body)->assertStatus(404);
        $this->assertFalse(DB::table('applicant_inter_view_details')->whereIn('Applicant_id', [$mine, $other])->exists());
    }

    // N3/W7
    public function test_interview_link_needs_hr_or_the_interviewer_and_only_takes_https()
    {
        $applicant = $this->applicant($this->resortId);
        $statusId = $this->statusRow($applicant, 3, 'Sortlisted');
        $hrAdmin = ResortAdmin::where('email', 'hr@demo.thewisdom.ai')->firstOrFail();
        $id = DB::table('applicant_inter_view_details')->insertGetId(['resort_id' => $this->resortId, 'Applicant_id' => $applicant, 'ApplicantStatus_id' => $statusId,
            'Status' => 'Pending Review', 'InterViewDate' => now()->addDay()->toDateString(), 'interviewer_id' => $hrAdmin->id, 'MeetingLink' => 'https://meet.example/a', 'created_at' => now(), 'updated_at' => now()]);
        $url = route('resort.ta.AddInterViewLink');

        $this->as('employee')->postJson($url, ['Interview_id' => base64_encode($id), 'MeetingLink' => 'https://evil.example'])->assertStatus(403);
        $this->assertSame('https://meet.example/a', DB::table('applicant_inter_view_details')->where('id', $id)->value('MeetingLink'));

        $this->as('hr')->postJson($url, ['Interview_id' => base64_encode($id), 'MeetingLink' => 'javascript:alert(1)']);
        $this->assertSame('', (string) DB::table('applicant_inter_view_details')->where('id', $id)->value('MeetingLink'));
    }

    // Broken legit use (a)
    public function test_gm_may_move_an_applicant_in_the_gm_round()
    {
        $applicant = $this->applicant($this->resortId);
        $statusId = $this->statusRow($applicant, 8, 'Sortlisted');
        $body = ['ApplicantID' => base64_encode($applicant), 'applicantstatusid' => $statusId, 'Rank' => 'Round', 'interviewRound' => 'GM Round'];
        $url = route('resort.ta.ApprovedOrSortApplicantWiseStatus');

        $this->as('employee')->postJson($url, $body)->assertStatus(403);
        $this->assertNotSame(403, $this->as('gm')->postJson($url, $body)->status());
        // the HOD of some department does not hold the GM round
        $this->as('hod.kitchen')->postJson($url, $body)->assertStatus(403);
    }

    private function contract(int $applicant, int $statusId): ApplicantOfferContract
    {
        return ApplicantOfferContract::create([
            'applicant_id' => $applicant, 'applicant_status_id' => $statusId, 'resort_id' => $this->resortId,
            'type' => 'contract', 'status' => 'Sent', 'token' => Str::uuid()->toString(),
            'file_path' => ApplicantOfferContract::storeFile($this->resortId, 'contract', $applicant, self::PDF, 'pdf'),
            'token_expires_at' => ApplicantOfferContract::tokenExpiry(),
        ]);
    }

    // P24
    public function test_a_superseded_contract_link_cannot_be_accepted_or_rejected()
    {
        $applicant = $this->applicant($this->resortId);
        $statusId = $this->statusRow($applicant, 3, 'Contract Sent');
        $old = $this->contract($applicant, $statusId);
        $this->contract($applicant, $statusId);

        $this->post(route('resort.contract.accept', $old->token))->assertRedirect()->assertSessionHas('error');
        $this->post(route('resort.contract.reject', $old->token))->assertRedirect()->assertSessionHas('error');
        $this->assertSame('Sent', $old->fresh()->status);
        $this->assertSame('Contract Sent', DB::table('applicant_wise_statuses')->where('id', $statusId)->value('status'));
    }

    // P24: the applicant status only moves from Contract Sent
    public function test_contract_reject_does_not_revive_an_applicant_hr_moved_on()
    {
        $applicant = $this->applicant($this->resortId);
        $statusId = $this->statusRow($applicant, 3, 'Rejected');
        $contract = $this->contract($applicant, $statusId);

        $this->post(route('resort.contract.reject', $contract->token))->assertRedirect();
        $this->assertSame('Rejected', DB::table('applicant_wise_statuses')->where('id', $statusId)->value('status'));
    }

    // Broken legit use (b)
    public function test_contract_accept_with_a_taken_email_tells_the_candidate_and_hr()
    {
        $applicant = $this->applicant($this->resortId, 'hr@demo.thewisdom.ai');   // a live login of this resort
        // Verify-2 L8: acceptance needs an approved vacancy first, so the email check is what refuses this one.
        $position = \App\Models\ResortPosition::where('resort_id', $this->resortId)->where('position_title', 'Room Attendant')->firstOrFail();
        $vid = DB::table('vacancies')->insertGetId([
            'Resort_id' => $this->resortId, 'budgeted' => 'Budgeted', 'department' => $position->dept_id, 'position' => $position->id, 'rank' => 1,
            'required_starting_date' => now()->toDateString(), 'reporting_to' => 0, 'division' => 0, 'employee_type' => 'Permanant',
            'budgeted_salary' => 0, 'propsed_salary' => 0, 'service_charge' => 'NO', 'uniform' => 'NO', 'recruitment' => '', 'status' => 'Active',
            'Total_position_required' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $tap = DB::table('t_anotification_parents')->insertGetId(['Resort_id' => $this->resortId, 'V_id' => $vid, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('t_anotification_children')->insert(['Parent_ta_id' => $tap, 'Approved_By' => Common::TaFinalApproval($this->resortId), 'status' => 'ForwardedToNext', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('applicant_form_data')->where('id', $applicant)->update(['Parent_v_id' => $vid]);
        $statusId = $this->statusRow($applicant, 3, 'Contract Sent');
        $contract = $this->contract($applicant, $statusId);
        $employees = DB::table('employees')->where('resort_id', $this->resortId)->count();
        Event::fake([ResortNotificationEvent::class]);   // forget the seeding's notifications

        $this->post(route('resort.contract.accept', $contract->token))->assertRedirect()
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'already linked to an existing account'));
        $this->assertSame('Sent', $contract->fresh()->status);
        $this->assertSame('Contract Sent', DB::table('applicant_wise_statuses')->where('id', $statusId)->value('status'));
        $this->assertSame($employees, DB::table('employees')->where('resort_id', $this->resortId)->count());
        Event::assertDispatched(ResortNotificationEvent::class);
    }
}
