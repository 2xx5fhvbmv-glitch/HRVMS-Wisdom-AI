<?php

namespace App\Console\Commands;

use App\Services\Wisdom\PolicyLibrary;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Hourly backstop for Wisdom AI's company policy index: catches what file and folder events miss (e.g. a folder
 * removed with a raw query). Also the way to index a folder by hand.
 */
class SyncCompanyPoliciesCommand extends Command
{
    protected $signature = 'wisdom:sync-policies {resort? : Only this resort id}';
    protected $description = "Index each resort's File Management \"Company Policies\" folder for Wisdom AI";

    public function handle(): int
    {
        // Every resort with File Management folders, not only those that still have a policy folder: sync() then
        // withdraws the indexed text of a policy folder that was renamed or deleted (W2-7).
        $resorts = $this->argument('resort') ? [(int) $this->argument('resort')]
            : DB::table('filemangement_systems')->distinct()->pluck('resort_id')->all();
        foreach ($resorts as $resortId) {
            try {
                $r = PolicyLibrary::sync((int) $resortId);
                if (!empty($r['skipped'])) {
                    continue; // no policy folder and nothing indexed
                }
                $this->info("Resort {$resortId}: {$r['indexed']} indexed, {$r['removed']} removed" . ($r['failed'] ? ', problems: ' . implode('; ', $r['failed']) : ''));
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                // AI service unreachable (refused / timed out): every other resort would fail the same way, so stop here.
                \Illuminate\Support\Facades\Log::warning('wisdom:sync-policies stopped, AI service unreachable: ' . $e->getMessage());
                $this->error('AI service unreachable, stopping: ' . $e->getMessage());
                return self::FAILURE;
            } catch (\Illuminate\Http\Client\RequestException $e) {
                // Verify-3 L14: a 5xx (proxy up, AI service down) hits every resort the same way — stop like above.
                if ($e->response->serverError()) {
                    \Illuminate\Support\Facades\Log::warning('wisdom:sync-policies stopped, AI service error ' . $e->response->status());
                    $this->error('AI service error ' . $e->response->status() . ', stopping.');
                    return self::FAILURE;
                }
                $this->error("Resort {$resortId}: " . $e->getMessage());
            } catch (\Throwable $e) {
                $this->error("Resort {$resortId}: " . $e->getMessage());
            }
        }
        return self::SUCCESS;
    }
}
