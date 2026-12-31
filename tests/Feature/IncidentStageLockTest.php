<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** QA module 18 (Incidents): stages move only through their own actions; signed cases are locked; cancel, never erase. */
class IncidentStageLockTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
    }

    private function incident(string $status = 'Reported'): int
    {
        $reporter = $this->emp('employee');
        return DB::table('incidents')->insertGetId([
            'resort_id' => $this->resortId, 'incident_id' => 'QA' . uniqid(), 'incident_name' => 'Slip in kitchen',
            'reporter_id' => $reporter->id, 'victims' => (string) $reporter->id, 'involved_employees' => (string) $reporter->id,
            'incident_date' => now()->toDateString(), 'incident_time' => '10:00:00', 'isWitness' => 'No',
            'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function committee(): int
    {
        return DB::table('incident_committee')->insertGetId([
            'resort_id' => $this->resortId, 'commitee_name' => 'Safety', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_assign_ignores_a_typed_stage_and_gm_needs_hr_to_send_the_case()
    {
        $id = $this->incident();
        $this->as('hr')->postJson(route('incident.assign'), [
            'incident_id' => $id, 'priority' => 'High', 'assigned_commiteee' => [$this->committee()], 'status' => 'Approved',
        ])->assertOk();
        $this->assertSame('Assigned To', DB::table('incidents')->where('id', $id)->value('status'));

        // GM cannot decide a case HR never sent; HR cannot send one with no investigation.
        $this->as('gm')->postJson(route('incident.investigation.approvedorreject'), ['id' => $id, 'status' => 'approved'])->assertStatus(422);
        $this->as('hr')->postJson(route('incident.investigation.approve'), ['incident_id' => $id])->assertStatus(422);

        // HR department head records the investigation without being on the committee (rule 4).
        $this->as('hr')->postJson(route('incident.investigation.store'), [
            'incident_id' => $id, 'investFind' => 'Wet floor', 'status' => 'Resolved',
        ])->assertOk();
        $this->assertSame('Investigation In Progress', DB::table('incidents')->where('id', $id)->value('status'));

        $this->as('hr')->postJson(route('incident.investigation.approve'), ['incident_id' => $id])->assertOk();
        $this->as('gm')->postJson(route('incident.investigation.approvedorreject'), ['id' => $id, 'status' => 'banana'])->assertStatus(422);
        $this->as('gm')->postJson(route('incident.investigation.approvedorreject'), ['id' => $id, 'status' => 'rejected'])->assertStatus(422);
        $this->as('gm')->postJson(route('incident.investigation.approvedorreject'), ['id' => $id, 'status' => 'approved', 'remarks' => 'ok'])->assertOk();
        $this->assertSame('Approved', DB::table('incidents')->where('id', $id)->value('status'));

        // Locked after approval: no second decision, no re-send, no edits, no delete.
        $this->as('gm')->postJson(route('incident.investigation.approvedorreject'), ['id' => $id, 'status' => 'rejected', 'remarks' => 'x'])->assertStatus(422);
        $this->as('hr')->postJson(route('incident.investigation.approve'), ['incident_id' => $id])->assertStatus(422);
        $this->as('hr')->postJson(route('incident.investigation.store'), ['incident_id' => $id, 'investFind' => 'changed'])->assertStatus(422);
        $this->as('hr')->postJson(route('incident.delete'), ['id' => base64_encode($id)])->assertStatus(422);
        $this->assertDatabaseHas('incidents', ['id' => $id, 'status' => 'Approved']);

        // HR closes it.
        $this->as('hr')->postJson(route('incident.resolve'), ['incident_id' => $id])->assertOk();
        $this->assertSame('Resolved', DB::table('incidents')->where('id', $id)->value('status'));
    }

    public function test_only_an_untouched_new_incident_can_be_deleted()
    {
        $fresh = $this->incident();
        $this->as('hr')->postJson(route('incident.delete'), ['id' => base64_encode($fresh)])->assertOk()->assertJson(['success' => true]);
        $this->assertDatabaseMissing('incidents', ['id' => $fresh]);

        $touched = $this->incident();
        DB::table('incident_employee_statements')->insert([
            'incident_id' => $touched, 'employee_id' => $this->emp('employee')->id, 'statement' => 's', 'status' => 'submitted',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->as('hr')->postJson(route('incident.delete'), ['id' => base64_encode($touched)])->assertStatus(422);
        $this->assertDatabaseHas('incidents', ['id' => $touched]);
    }
}
