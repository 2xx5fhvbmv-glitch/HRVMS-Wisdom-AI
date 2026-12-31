<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\ChildFileManagement;
use App\Models\FilemangementSystem;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** File Management audit (Module 10): C1, C2, H4, H5 — the decided access rules. */
class FileManagementAccessRulesTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    private function root(string $login): FilemangementSystem
    {
        $emp = $this->emp($login);
        return FilemangementSystem::firstOrCreate(
            ['resort_id' => $this->resortId, 'Folder_Name' => $emp->Emp_id, 'Folder_Type' => 'categorized', 'UnderON' => 0],
            ['Folder_unique_id' => substr(md5(uniqid($login, true)), 0, 10)]
        );
    }

    private function folder(string $name, int $parent, bool $system = false): FilemangementSystem
    {
        return FilemangementSystem::create([
            'resort_id' => $this->resortId, 'Folder_Name' => $name, 'Folder_unique_id' => substr(md5(uniqid($name, true)), 0, 10),
            'UnderON' => $parent, 'Folder_Type' => 'categorized', 'is_system_generated' => $system,
        ]);
    }

    public function test_h5_only_the_hr_head_is_privileged_not_a_rank_3_hr_officer(): void
    {
        $hr = $this->emp('hr');
        $this->assertTrue(Common::isFileManagementPrivileged($hr));
        $hr->rank = 3;
        $this->assertFalse(Common::isFileManagementPrivileged($hr));
    }

    public function test_c1_a_colleague_cannot_list_another_employees_folder_or_its_system_folders(): void
    {
        $hodRoot = $this->root('hod.kitchen');
        $this->folder('GrivanceAttachments', $hodRoot->id, true);
        $own = $this->root('employee');
        $ownSystem = $this->folder('IncidentAttatchements', $own->id, true);

        $this->as('employee')->postJson(route('FileManage.GetFolderFiles'), ['id' => $hodRoot->Folder_unique_id, 'flag' => 'categorized'])
            ->assertStatus(404);
        $mine = $this->as('employee')->postJson(route('FileManage.GetFolderFiles'), ['id' => $own->Folder_unique_id, 'flag' => 'categorized'])
            ->assertOk()->json('data');
        $this->assertStringNotContainsString('IncidentAttatchements', $mine);
        $this->as('employee')->postJson(route('FileManage.GetFolderFiles'), ['id' => $ownSystem->Folder_unique_id, 'flag' => 'categorized'])
            ->assertStatus(404);

        $all = $this->as('hr')->postJson(route('FileManage.GetFolderFiles'), ['id' => $hodRoot->Folder_unique_id, 'flag' => 'categorized'])
            ->assertOk()->json('data');
        $this->assertStringContainsString('GrivanceAttachments', $all);
    }

    public function test_c2_an_employee_cannot_rename_or_delete_a_file_hr_put_in_their_folder(): void
    {
        $own = $this->root('employee');
        $file = ChildFileManagement::create([
            'resort_id' => $this->resortId, 'unique_id' => 'c2' . uniqid(), 'Parent_File_ID' => $own->id, 'Folder_id' => $own->id,
            'File_Name' => 'Signed Contract.pdf', 'File_Type' => 'pdf', 'File_Size' => 1, 'File_Path' => 'x/contract.pdf.enc',
            'File_Extension' => 'pdf', 'is_secure' => 1,
        ]);
        $file->forceFill(['File_Upload_By' => $this->emp('hr')->resortAdmin->id])->saveQuietly();

        Passport::actingAs($this->emp('employee')->resortAdmin, [], 'api');
        $this->postJson('/api/resort/filemanagement/rename', ['type' => 'file', 'unique_id' => $file->unique_id, 'new_name' => 'lol.pdf'])
            ->assertStatus(403);
        $this->postJson('/api/resort/filemanagement/delete-file', ['unique_id' => $file->unique_id])->assertStatus(403);
        $this->assertDatabaseHas('child_file_management', ['id' => $file->id, 'File_Name' => 'Signed Contract.pdf']);

        $this->as('employee')->postJson(route('FileManage.DeleteFile'), ['file_id' => $file->unique_id])->assertStatus(403);
    }

    public function test_h4_moving_a_folder_keeps_its_sub_folders_inside_it(): void
    {
        $root = $this->root('hr');
        $a = $this->folder('ZZ A', $root->id);
        $child = $this->folder('ZZ Child', $a->id);
        $b = $this->folder('ZZ B', $root->id);

        $this->as('hr')->postJson(route('FileManage.MoveFolder'), ['FolderName' => [$b->Folder_unique_id], 'FilesName' => [$a->Folder_unique_id]])
            ->assertOk();
        $this->assertSame($b->id, (int) $a->fresh()->UnderON);
        $this->assertSame($a->id, (int) $child->fresh()->UnderON);
    }
}
