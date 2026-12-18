<?php

namespace App\Console\Commands;

use App\Helpers\Common;
use App\Http\Controllers\Resorts\People\Compliances\ComplianceController;
use App\Models\ResortAdmin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Nightly compliance run: the same rules engine as People › Compliance › "Run compliance check", for every active
 * resort, signed in as that resort's HR person (the engine reads the user like the button does). One resort failing
 * never stops the others.
 */
class RunNightlyCompliance extends Command
{
    protected $signature = 'compliance:run-nightly {--resort= : Only this resort id}';
    protected $description = 'Run every compliance rule for each active resort';

    public function handle(): int
    {
        $resortIds = DB::table('resorts')->where('status', 'active')->whereNull('deleted_at')
            ->when($this->option('resort'), fn ($q, $id) => $q->where('id', (int) $id))
            ->pluck('id');

        foreach ($resortIds as $resortId) {
            $hr = Common::FindResortHR((int) $resortId);
            $admin = $hr ? ResortAdmin::find($hr->Admin_Parent_id) : null;
            if (!$admin) {
                $this->warn("Resort {$resortId}: no HR login, skipped.");
                continue;
            }
            try {
                Auth::guard('resort-admin')->setUser($admin);
                (new ComplianceController())->runChecks();
                $this->info("Resort {$resortId}: done.");
            } catch (\Throwable $e) {
                report($e);
                $this->error("Resort {$resortId}: " . $e->getMessage());
            } finally {
                Auth::guard('resort-admin')->forgetUser();
            }
        }
        return self::SUCCESS;
    }
}
