<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\ResortAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** API speed work: the slow-request log, and visaNextDueMany() matching visaNextDue() row for row. */
class ApiPerformanceTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private function api(string $login): void
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Passport::actingAs(ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail(), [], 'api');
    }

    public function test_slow_api_requests_are_logged_with_route_and_query_count()
    {
        $this->buildDemoOrganisation();
        $log = storage_path('logs/slow-api-' . now()->format('Y-m-d') . '.log');
        $before = File::exists($log) ? strlen(File::get($log)) : 0;

        config(['logging.slow_api_ms' => 100000]); // nothing is that slow: not logged
        $this->api('hr');
        $this->getJson('/api/resort/divisions')->assertOk();
        $this->assertSame($before, File::exists($log) ? strlen(File::get($log)) : 0);

        config(['logging.slow_api_ms' => 0]);      // everything counts as slow
        $this->api('hr');
        $this->getJson('/api/resort/divisions')->assertOk();
        $added = substr(File::get($log), $before);
        $this->assertStringContainsString('"route":"api/resort/divisions"', $added);
        $this->assertMatchesRegularExpression('/"queries":[1-9]\d*/', $added);
    }

    public function test_visa_next_due_many_matches_the_single_employee_version()
    {
        $this->buildDemoOrganisation();
        $ids = DB::table('employees')->where('resort_id', $this->resortId)->pluck('id')->all();
        [$a, $b] = [$ids[0], $ids[1]];
        $row = fn ($emp, $due, $status) => ['resort_id' => $this->resortId, 'employee_id' => $emp, 'Month' => '01', 'Currency' => 'MVR', 'Amt' => '350',
            'Due_Date' => $due, 'Status' => $status, 'created_at' => now()];
        DB::table('work_permits')->insert([
            $row($a, '2027-03-01', 'Unpaid'), $row($a, '2027-01-01', 'Unpaid'), $row($a, '2026-12-01', 'Paid'), // earliest unpaid wins
            $row($b, '2026-10-01', 'Paid'), $row($b, '2026-11-01', 'Paid'),                                   // all paid: latest date
        ]);

        $many = Common::visaNextDueMany(\App\Models\WorkPermit::class, $this->resortId, $ids, 'Due_Date', 'asc');
        foreach ($ids as $id) {
            $this->assertSame((string) Common::visaNextDue(\App\Models\WorkPermit::class, $this->resortId, $id, 'Due_Date', 'asc'), (string) ($many[$id] ?? ''));
        }
        $this->assertSame('2027-01-01', substr((string) $many[$a], 0, 10));
        $this->assertSame('2026-11-01', substr((string) $many[$b], 0, 10));
    }
}
