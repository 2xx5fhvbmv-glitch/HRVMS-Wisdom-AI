<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Login QA rule 3: a deleted employee's login is off. Repairs staff logins whose only employee row is soft-deleted
// (from now on the Employee::deleted hook does this). Their mobile tokens are revoked by EnsureAccountActive on next use.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('resort_admins') || !Schema::hasTable('employees')) {
            return;
        }
        DB::table('resort_admins')
            ->where('type', 'sub')
            ->where('status', '!=', 'inactive')
            ->whereExists(fn ($q) => $q->from('employees')->whereColumn('employees.Admin_Parent_id', 'resort_admins.id')->whereNotNull('employees.deleted_at'))
            ->whereNotExists(fn ($q) => $q->from('employees')->whereColumn('employees.Admin_Parent_id', 'resort_admins.id')->whereNull('employees.deleted_at'))
            ->update(['status' => 'inactive']);
    }

    public function down(): void
    {
        // Not reversible: which logins were Active before is not recorded.
    }
};
