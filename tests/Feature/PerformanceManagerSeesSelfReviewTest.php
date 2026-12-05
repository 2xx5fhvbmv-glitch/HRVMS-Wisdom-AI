<?php

namespace Tests\Feature;

use App\Models\ResortAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** 9.3 (5 Dec): the manager reviewing someone sees their self-review answers (comments included) with the form to label them. */
class PerformanceManagerSeesSelfReviewTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private function api(string $login): void
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();   // controllers read the user in __construct; don't reuse the previous user's instance
        }
        Passport::actingAs(ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail(), [], 'api');
    }

    public function test_manager_gets_the_self_review_answers_and_the_self_form()
    {
        $this->buildDemoOrganisation();
        $employee = $this->emp('employee');
        $manager = $this->emp('hod.kitchen');
        $selfForm = [['type' => 'textarea', 'name' => 'self_comment', 'label' => 'Your comments', 'required' => false]];
        $mgrForm = [['type' => 'textarea', 'name' => 'mgr_comment', 'label' => 'Manager comments', 'required' => false]];
        $selfId = DB::table('performance_template_forms')->insertGetId(['resort_id' => $this->resortId, 'FormName' => 'Self R', 'form_structure' => json_encode($selfForm), 'created_at' => now(), 'updated_at' => now()]);
        $mgrId = DB::table('performance_template_forms')->insertGetId(['resort_id' => $this->resortId, 'FormName' => 'Mgr R', 'form_structure' => json_encode($mgrForm), 'created_at' => now(), 'updated_at' => now()]);
        $cycle = DB::table('performance_cycles')->insertGetId(['resort_id' => $this->resortId, 'Cycle_Name' => 'Dec5 cycle',
            'Self_Review_Templete' => $selfId, 'Manager_Review_Templete' => $mgrId, 'created_at' => now(), 'updated_at' => now()]);
        $child = DB::table('performa_child_cycles')->insertGetId(['Parent_cycle_id' => $cycle, 'Emp_main_id' => $employee->id, 'Manager_id' => $manager->id,
            'self_review_data' => json_encode(['self_comment' => 'I led the kitchen audit.']), 'self_review_status' => 'completed',
            'manager_review_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

        $this->api('hod.kitchen');
        $data = $this->getJson("api/performance/review/{$child}")->assertOk()->json('data');
        $this->assertSame('manager', $data['role']);
        $this->assertSame('I led the kitchen audit.', $data['self_review_data']['self_comment']);
        $this->assertSame('self_comment', $data['self_template']['structure'][0]['name']);
        $this->assertSame('mgr_comment', $data['template']['structure'][0]['name']);

        $this->api('employee');
        $this->assertNull($this->getJson("api/performance/review/{$child}")->assertOk()->json('data.self_template'));
    }
}
