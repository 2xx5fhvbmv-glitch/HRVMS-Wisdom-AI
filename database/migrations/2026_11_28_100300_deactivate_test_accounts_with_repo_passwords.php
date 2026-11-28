<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Audit (security:prod-check check 1): accounts created by test migrations/seeders have passwords that are in the
 * repository. Deactivate them (sign-in refused, mobile tokens revoked; their data is kept). Only these accounts:
 *  - clinic QA logins from migration 2026_08_09_233000,
 *  - ImportWisdomAiStaffSeeder logins testemp.*@wisdomai.test,
 *  - PayrollSupervisorSeeder login sarah.thompson@resort.com.
 * The ids changed are kept in deactivated_repo_password_accounts so down() reactivates exactly those, and no others.
 * To bring one back by hand: set its status to 'active' AND give it a new password.
 */
return new class extends Migration
{
    private const TABLE = 'deactivated_repo_password_accounts';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $t) {
                $t->unsignedBigInteger('resort_admin_id')->primary();
                $t->string('previous_status')->nullable();
                $t->timestamp('deactivated_at')->nullable();
            });
        }

        $ids = DB::table('resort_admins')
            ->where(fn ($q) => $q->whereIn('email', ['clinic-employee-test@example.test', 'clinic-manager-test@example.test', 'sarah.thompson@resort.com'])
                ->orWhere('email', 'like', 'testemp.%@wisdomai.test'))
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(status) = ?', ['active'])
            ->pluck('status', 'id');

        if ($ids->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($ids) {
            foreach ($ids->chunk(500, true) as $chunk) {
                DB::table(self::TABLE)->insertOrIgnore($chunk->map(fn ($status, $id) => [
                    'resort_admin_id' => $id, 'previous_status' => $status, 'deactivated_at' => now(),
                ])->values()->all());
                DB::table('resort_admins')->whereIn('id', $chunk->keys())->update(['status' => 'inactive', 'updated_at' => now()]);
                DB::table('oauth_access_tokens')->whereIn('user_id', $chunk->keys())->where('revoked', 0)->update(['revoked' => 1]);
            }
        });

        Log::info('deactivate-repo-password-accounts: ' . $ids->count() . ' accounts deactivated', ['ids' => $ids->keys()->all()]);
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }
        foreach (DB::table(self::TABLE)->get() as $row) {
            DB::table('resort_admins')->where('id', $row->resort_admin_id)->update(['status' => $row->previous_status ?: 'active', 'updated_at' => now()]);
        }
        Schema::drop(self::TABLE);
    }
};
