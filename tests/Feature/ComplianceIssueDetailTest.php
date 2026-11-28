<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** People › Compliance issue panel: the read-only reminder history endpoint. */
class ComplianceIssueDetailTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    private function issue(int $resortId): int
    {
        return DB::table('compliances')->insertGetId(['resort_id' => $resortId, 'module_name' => 'People', 'compliance_breached_name' => 'TIN Requirement',
            'Dismissal_status' => 'Pending', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_returns_only_this_resorts_reminders_for_the_issue()
    {
        if (!Schema::hasTable('compliance_reminders')) {
            $this->markTestSkipped('compliance_reminders migration not run yet.');
        }
        $id = $this->issue($this->resortId);
        $other = $this->issue($this->resortId);
        $hr = $this->emp('hr');
        DB::table('compliance_reminders')->insert([
            ['compliance_id' => $id, 'resort_id' => $this->resortId, 'sent_to' => $hr->id, 'sent_by' => null, 'sent_at' => now()->subDay()],
            ['compliance_id' => $id, 'resort_id' => $this->resortId, 'sent_to' => $hr->id, 'sent_by' => null, 'sent_at' => now()],
            ['compliance_id' => $other, 'resort_id' => $this->resortId, 'sent_to' => $hr->id, 'sent_by' => null, 'sent_at' => now()],
            // Same issue id under another resort must never show.
            ['compliance_id' => $id, 'resort_id' => $this->resortId + 100000, 'sent_to' => $hr->id, 'sent_by' => null, 'sent_at' => now()],
        ]);

        $rows = $this->as('hr')->getJson(route('people.compliance.reminders', $id))->assertOk()->json('data');
        $this->assertCount(2, $rows);
        $this->assertSame('Automatic check', $rows[0]['sent_by']);
        $this->assertNotSame('', $rows[0]['sent_to']);
    }

    public function test_another_resorts_issue_is_not_found()
    {
        $foreignResort = DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        if (!$foreignResort) {
            $this->markTestSkipped('Needs a second resort.');
        }
        $this->as('hr')->getJson(route('people.compliance.reminders', $this->issue($foreignResort)))->assertNotFound();
    }

    public function test_a_user_without_compliance_access_is_forbidden()
    {
        $id = $this->issue($this->resortId);
        $line = $this->emp('employee');
        DB::table('resort_interal_pages_permissions')->where('resort_id', $this->resortId)->where('position_id', $line->Position_id)->delete();
        $this->as('employee')->getJson(route('people.compliance.reminders', $id))->assertForbidden();
    }
}
