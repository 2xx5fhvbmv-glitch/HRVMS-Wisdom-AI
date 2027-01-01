<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Http\Middleware\AdminSecurity;
use App\Models\Admin;
use App\Models\LetterheadSetting;
use App\Models\ResortAdmin;
use App\Models\Shopkeeper;
use App\Models\Support;
use App\Services\Wisdom\WisdomTools;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Security audit run-5: super-admin console, Wisdom AI, shared helpers, infrastructure. No demo org needed. */
class SecurityRound5AdminTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function admin(array $extra = []): Admin
    {
        $id = DB::table('admins')->insertGetId($extra + ['first_name' => 'R5', 'last_name' => 'T', 'email' => uniqid('r5') . '@wisdom.test', 'password' => Hash::make('Secret#123'),
            'status' => 'active', 'type' => 'super', 'allow_login' => 1, 'two_factor_confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        return Admin::find($id);
    }

    private function mfaSession(Admin $admin, array $extra = []): array
    {
        return $extra + ['admin_last_activity' => time(), 'admin_reauth_at' => time(), 'admin_mfa_stamp' => AdminSecurity::mfaStamp($admin)];
    }

    // N13: an admin notice's title is escaped and its body purified in the resort bell.
    public function test_resort_bell_escapes_admin_notice()
    {
        $emp = DB::table('employees as e')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')->select('e.id', 'e.resort_id')->first();
        $this->assertNotNull($emp);
        DB::table('resort_notifications')->where('user_id', $emp->id)->update(['status' => 'read']);
        DB::table('resort_notifications')->insert(['resort_id' => $emp->resort_id, 'user_id' => $emp->id, 'module' => 'Admin Notice', 'status' => 'unread',
            'type' => '<img src=x onerror=alert(1)>Title', 'message' => '<b>ok</b><script>alert(2)</script>', 'created_at' => now(), 'updated_at' => now()]);

        $html = Common::ResortNotification($emp->id, $emp->resort_id);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('<b>ok</b>', $html);
    }

    // N15: Resort Data Setup actions are super-admin only, whatever Resorts permission a sub admin holds.
    public function test_resort_data_setup_is_super_only()
    {
        $roleId = DB::table('roles')->insertGetId(['name' => 'r5-edit', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['view', 'edit'] as $perm) {
            \App\Models\AdminRoleModulePermission::create(['role_id' => $roleId, 'module_permission_id' => \App\Models\AdminModulePermission::where('module_id', config('settings.admin_modules.resorts'))
                ->where('permission_id', config('settings.permissions.' . $perm))->value('id')]);
        }
        $sub = $this->admin(['type' => 'sub', 'role_id' => $roleId]);
        $resortId = DB::table('resorts')->value('id');
        $this->actingAs($sub, 'admin')->withSession($this->mfaSession($sub))
            ->post(route('admin.resort_data_setup.import', $resortId))->assertForbidden();
    }

    // N17: settings save needs step-up and accepts only images.
    public function test_settings_save_rejects_non_images()
    {
        $this->assertContains('admin.reauth', Route::getRoutes()->getByName('settings.save')->gatherMiddleware());
        $admin = $this->admin();
        $before = DB::table('settings')->value('site_logo');
        $this->actingAs($admin, 'admin')->withSession($this->mfaSession($admin))
            ->post(route('settings.save'), ['site_title' => 'T', 'site_logo' => UploadedFile::fake()->createWithContent('x.png', '<?php echo 1;')])
            ->assertJson(['success' => false]);
        $this->assertSame($before, DB::table('settings')->value('site_logo'));
    }

    // P14: enrolling an authenticator needs the current password.
    public function test_2fa_enrolment_needs_current_password()
    {
        $admin = $this->admin(['two_factor_confirmed_at' => null]);
        $secret = \App\Helpers\Totp::generateSecret();
        $this->actingAs($admin, 'admin')->withSession(['admin_last_activity' => time(), 'admin_2fa_setup_secret' => $secret])
            ->post(route('admin.2fa.confirm'), ['code' => '000000'])->assertStatus(422);
        $this->assertNull($admin->fresh()->two_factor_confirmed_at);
    }

    // P14: an MFA reset ends a live impersonated resort session.
    public function test_mfa_change_ends_impersonation()
    {
        $admin = $this->admin();
        $ra = ResortAdmin::where('status', 'Active')->whereHas('resort', fn ($q) => $q->where('status', 'Active'))->first();
        $this->assertNotNull($ra);
        $this->actingAs($admin, 'admin')->actingAs($ra, 'resort-admin')
            ->withSession(['impersonated_by' => $admin->id, 'impersonation_last_activity' => time(), 'impersonation_started_at' => time(), 'admin_mfa_stamp' => 'stale'])
            ->get(route('support.index'))->assertRedirect(route('admin.loginindex'));
        $this->assertGuest('resort-admin');
    }

    // P16: every impersonated request is audit-logged, reads included.
    public function test_impersonated_get_is_audited()
    {
        $admin = $this->admin();
        $ra = ResortAdmin::where('status', 'Active')->whereHas('resort', fn ($q) => $q->where('status', 'Active'))->first();
        $this->actingAs($admin, 'admin')->actingAs($ra, 'resort-admin')
            ->withSession(['impersonated_by' => $admin->id, 'impersonation_last_activity' => time(), 'impersonation_started_at' => time(), 'admin_mfa_stamp' => AdminSecurity::mfaStamp($admin)])
            ->get(route('support.index'));
        $this->assertTrue(DB::table('admin_audit_logs')->where('admin_id', $admin->id)->where('method', 'GET')->where('route_name', 'like', 'impersonating:%')->exists());
    }

    // P16: "log in as resort" lands on that resort's active master admin.
    public function test_impersonation_targets_master_admin()
    {
        $ra = ResortAdmin::where('is_master_admin', 1)->whereIn('status', ['active', 'Active'])->whereHas('resort', fn ($q) => $q->where('status', 'Active'))->first();
        if (!$ra) {
            $this->markTestSkipped('no active master admin');
        }
        $admin = $this->admin();
        $this->actingAs($admin, 'admin')->withSession($this->mfaSession($admin))
            ->postJson(route('AdminToResort'), ['resort_id' => $ra->resort_id])->assertJson(['success' => true]);
        $this->assertSame(1, (int) auth('resort-admin')->user()->is_master_admin);
    }

    // P15: logout / end-impersonation GETs are same-origin only.
    public function test_named_state_gets_are_same_origin_only()
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'admin')->withSession($this->mfaSession($admin))
            ->get(route('admin.logout'), ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden();
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->actingAs($admin, 'admin')->withSession($this->mfaSession($admin))
            ->get(route('endImpersonation'), ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden();

        // Block / activate actions are POST (CSRF-protected), never GET.
        $statusRoutes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => preg_match('#/(inactive|active|block)/\{id\}$#', $r->uri()) && str_starts_with($r->getName() ?? '', 'admin.'));
        $this->assertGreaterThanOrEqual(20, $statusRoutes->count());
        foreach ($statusRoutes as $r) {
            $this->assertSame(['POST'], $r->methods(), $r->uri());
        }
        $status = $this->actingAs($admin, 'admin')->withSession($this->mfaSession($admin))
            ->get('/' . trim(config('settings.route_prefix.admin'), '/') . '/divisions/inactive/1')->status();
        $this->assertContains($status, [302, 405]);   // method not allowed (the handler redirects it) — the action never runs
    }

    // P10: a shopkeeper's password change needs the current password.
    public function test_shopkeeper_password_change_needs_current_password()
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $shop = Shopkeeper::first();
        if (!$shop) {
            $this->markTestSkipped('no shopkeeper row');
        }
        $before = DB::table('shopkeepers')->where('id', $shop->id)->value('password');
        $this->actingAs($shop, 'shopkeeper')->postJson(route('shopkeeper.update.profile'), ['name' => $shop->name, 'contact_no' => $shop->contact_no,
            'password' => 'NewSecret#2026xyz', 'current_password' => 'wrong'])->assertStatus(422)->assertJson(['success' => false]);
        $this->assertSame($before, DB::table('shopkeepers')->where('id', $shop->id)->value('password'));
    }

    // W1: opening the role permission page no longer rebuilds the permission tables.
    public function test_role_permission_page_does_not_rewrite_tables()
    {
        $admin = $this->admin();
        $roleId = DB::table('roles')->insertGetId(['name' => 'r5-role', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $marker = DB::table('admin_modules')->orderBy('id')->first();
        $this->assertNotNull($marker);
        $this->actingAs($admin, 'admin')->withSession($this->mfaSession($admin))->get(route('admin.role.edit_role_permissions', $roleId));
        $this->assertEquals($marker, DB::table('admin_modules')->orderBy('id')->first());
    }

    // P23: confidential / anonymous grievances use Grivance_Submission_Type and never surface in a person's history.
    public function test_confidential_grievance_hidden_from_relations_history()
    {
        $this->assertStringContainsString("Grivance_Submission_Type IN ('Yes','No')", config('wisdom_catalog.datasets.grievance_cases.fields.raised_by.expr'));
        $this->assertStringContainsString("'Anonymous' THEN NULL", config('wisdom_catalog.datasets.survey_participation.fields.department.expr'));

        $emp = DB::table('employees')->where('status', 'Active')->whereNotNull('Emp_id')->where('Emp_id', '!=', '')->first();
        foreach (['Yes', 'No', 'NotApplicable'] as $i => $type) {
            DB::table('grivance_submission_models')->insert(['resort_id' => $emp->resort_id, 'Employee_id' => $emp->id, 'Grivance_id' => 'R5-' . $i,
                'status' => 'pending', 'Priority' => 'Low', 'Grivance_Submission_Type' => $type, 'created_at' => now(), 'updated_at' => now()]);
        }
        $before = DB::table('grivance_submission_models')->where('Employee_id', $emp->id)->where('resort_id', $emp->resort_id)
            ->where(fn ($w) => $w->whereNull('Grivance_Submission_Type')->orWhereNotIn('Grivance_Submission_Type', ['Yes', 'No']))->count();
        $r = WisdomTools::execute('get_employee_relations_history', ['name' => $emp->Emp_id], ['resort_id' => $emp->resort_id, 'can_db' => true, 'can_payroll' => true, 'tier' => 'full']);
        $this->assertSame(min($before, 50), $r['grievance_count']);
    }

    // W22: only raster letterhead images become data URIs.
    public function test_letterhead_svg_is_not_embedded()
    {
        $svg = new class extends LetterheadSetting {
            public function imageBytes(string $column): ?string { return '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'; }
        };
        $this->assertNull($svg->imageDataUri('header_image'));
        $png = new class extends LetterheadSetting {
            public function imageBytes(string $column): ?string { return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='); }
        };
        $this->assertStringStartsWith('data:image/png;base64,', $png->imageDataUri('header_image'));
    }

    // W23: dead admin routes are gone; .DS_Store is ignored.
    public function test_dead_routes_removed()
    {
        foreach (['admin.resorts.store.image', 'admin.resorts.delete.image', 'admin.resorts.checkEmailExists', 'admin.resorts.login', 'admin.supports.edit'] as $name) {
            $this->assertNull(Route::getRoutes()->getByName($name), $name);
        }
        $this->assertStringContainsString('.DS_Store', file_get_contents(base_path('.gitignore')));

        // No route anywhere may point at a controller method that doesn't exist (they 500 and widen the route surface).
        $dead = [];
        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            if (!str_contains($action, '@')) {
                continue;
            }
            [$class, $method] = explode('@', $action);
            if (!class_exists($class) || !method_exists($class, $method)) {
                $dead[] = $route->uri() . ' → ' . $action;
            }
        }
        $this->assertSame([], $dead);
    }

    // W2: a wrong password for an Emp_id shared across resorts locks none of those accounts.
    public function test_shared_emp_id_wrong_password_locks_no_account()
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        // Two live people in different organizations get the same code (their own prefixes no longer clash).
        $people = DB::table('employees')->where('status', 'Active')->whereNull('deleted_at')->whereNotNull('Admin_Parent_id')->orderBy('id')->get(['id', 'resort_id', 'Admin_Parent_id'])->unique('resort_id')->take(2);
        $this->assertCount(2, $people);
        $empId = 'SHARED-1';
        DB::table('employees')->whereIn('id', $people->pluck('id'))->update(['Emp_id' => $empId]);
        $adminIds = $people->pluck('Admin_Parent_id');
        $before = DB::table('resort_admins')->whereIn('id', $adminIds)->pluck('failed_login_attempts', 'id');
        $this->postJson(route('api.resort.login'), ['emp_id' => $empId, 'password' => 'definitely-wrong'])->assertJson(['success' => false]);
        $this->assertEquals($before, DB::table('resort_admins')->whereIn('id', $adminIds)->pluck('failed_login_attempts', 'id'));
    }

    // prod-check reports the backfills and enforce_unmapped.
    public function test_prod_check_reports_backfills_and_enforce_unmapped()
    {
        $this->artisan('security:prod-check')->expectsOutputToContain('Backfill:')->expectsOutputToContain('enforce_unmapped');
    }

    // HR heads see every ticket of their resort (they're notified of them all).
    public function test_hr_sees_all_resort_tickets()
    {
        $user = new ResortAdmin(['resort_id' => 5]);
        $user->id = 77;
        $hr = new \App\Models\Employee();
        $hr->rank = 3;
        $user->setRelation('GetEmployee', $hr);
        $sql = str_replace('`', '"', Support::visibleTo($user)->toSql());
        $this->assertStringContainsString('"resort_id" = ?', $sql);
        $this->assertStringNotContainsString('created_by', $sql);
    }
}
