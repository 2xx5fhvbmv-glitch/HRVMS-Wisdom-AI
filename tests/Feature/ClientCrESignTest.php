<?php

namespace Tests\Feature;

use App\Models\ResortAdmin;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Client CR item 5: "Documents to sign" — policies + do's & don'ts, signed per document version, HR sees counts. */
class ClientCrESignTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();   // Storage::fake on the configured disk
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    private function policyFile(string $name, string $body): int
    {
        $folder = DB::table('filemangement_systems')->insertGetId([
            'resort_id' => $this->resortId, 'Folder_unique_id' => substr(md5(uniqid('', true)), 0, 10), 'UnderON' => 0,
            'Folder_Name' => 'Company Policies', 'Folder_Type' => 'uncategorized', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $path = "{$this->resortId}/policies/{$name}";
        \App\Helpers\StorageHelper::disk()->put($path, $body);
        return DB::table('child_file_management')->insertGetId([
            'resort_id' => $this->resortId, 'Parent_File_ID' => $folder, 'File_Name' => $name, 'NewFileName' => $name,
            'is_secure' => 0, 'File_Type' => 'pdf', 'File_Size' => 1, 'File_Path' => $path, 'File_Extension' => 'pdf',
            'File_Upload_By' => $this->emp('hr')->resortAdmin->id, 'unique_id' => 'cr5' . uniqid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_employee_signs_policy_and_dos_donts_and_a_changed_document_asks_again()
    {
        $file = $this->policyFile('leave-policy.pdf', '%PDF-1.4 leave');
        DB::table('onboarding_dos_donts')->insert(['resort_id' => $this->resortId, 'kind' => 'do', 'text' => 'Wear your badge',
            'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $page = $this->as('employee')->get(route('resort.acknowledgements.index'))->assertOk();
        $page->assertSee('leave-policy.pdf')->assertSee("Do&#039;s &amp; don&#039;ts", false)->assertSee('Waiting for your signature')
            ->assertDontSee('Signed by staff');
        $this->as('employee')->get(route('resort.acknowledgements.file', $file))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->as('employee')->postJson(route('resort.acknowledgements.store'), ['subject_type' => 'policy-file', 'subject_id' => $file,
            'method' => 'type', 'typed_name' => 'Demo Employee', 'accept' => 1])->assertOk();
        $this->as('employee')->get(route('resort.acknowledgements.index'))->assertSee('Signed ' . now()->format('d M Y'));

        // HR sees how many staff signed each document.
        $this->as('hr')->get(route('resort.acknowledgements.index'))->assertOk()->assertSee('Signed by staff');

        // Mobile: same list; the do's & don'ts change -> unsigned again.
        $this->app['auth']->forgetGuards();
        Passport::actingAs(ResortAdmin::where('email', 'employee@demo.thewisdom.ai')->firstOrFail(), [], 'api');
        $this->postJson('/api/acknowledgements', ['subject_type' => 'onboarding-dos-donts', 'subject_id' => $this->resortId,
            'method' => 'type', 'typed_name' => 'Demo Employee', 'accept' => 1])->assertCreated();
        $signed = collect($this->getJson('/api/acknowledgements/pending')->assertOk()->json('data'))->keyBy('subject_type');
        $this->assertNotNull($signed['onboarding-dos-donts']['signed_at']);
        DB::table('onboarding_dos_donts')->where('resort_id', $this->resortId)->update(['text' => 'Wear your badge at all times']);
        $after = collect($this->getJson('/api/acknowledgements/pending')->json('data'))->keyBy('subject_type');
        $this->assertNull($after['onboarding-dos-donts']['signed_at']);
        $this->assertNotNull($after['policy-file']['signed_at']);
    }

    public function test_preview_refuses_files_outside_company_policies()
    {
        $hr = $this->emp('hr');
        $folder = DB::table('filemangement_systems')->insertGetId(['resort_id' => $this->resortId, 'Folder_unique_id' => 'x' . uniqid(),
            'UnderON' => 0, 'Folder_Name' => 'Payslips', 'Folder_Type' => 'uncategorized', 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('child_file_management')->insertGetId(['resort_id' => $this->resortId, 'Parent_File_ID' => $folder,
            'File_Name' => 'secret.pdf', 'NewFileName' => 'secret.pdf', 'is_secure' => 0, 'File_Type' => 'pdf', 'File_Size' => 1,
            'File_Path' => "{$this->resortId}/x/secret.pdf", 'File_Extension' => 'pdf', 'File_Upload_By' => $hr->resortAdmin->id,
            'unique_id' => 'cr5' . uniqid(), 'created_at' => now(), 'updated_at' => now()]);
        $this->as('employee')->get(route('resort.acknowledgements.file', $id))->assertNotFound();
    }
}
