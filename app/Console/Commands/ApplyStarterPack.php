<?php

namespace App\Console\Commands;

use App\Services\Policy\StarterPacks;
use Illuminate\Console\Command;

class ApplyStarterPack extends Command
{
    protected $signature = 'policy:starter-pack {resort : resorts.id} {pack : resort|construction|retail_fnb|banking|government}
                            {--dry-run : Only show what would change} {--force : Also overwrite what the resort already customised}';

    protected $description = 'Apply an industry starter pack (policies, approval chains, leave categories, modules) to a resort.';

    public function handle(): int
    {
        $resortId = (int) $this->argument('resort');
        if (!\App\Models\Resort::whereKey($resortId)->exists()) {
            $this->error('No such resort.');
            return 1;
        }
        $pack = (string) $this->argument('pack');
        if (!isset(StarterPacks::PACKS[$pack])) {
            $this->error('Unknown pack. Choose: ' . implode(', ', array_keys(StarterPacks::PACKS)));
            return 1;
        }
        $plan = $this->option('dry-run')
            ? StarterPacks::plan($resortId, $pack, (bool) $this->option('force'))
            : StarterPacks::apply($resortId, $pack, (bool) $this->option('force'));
        $this->table(['Area', 'Item', 'Action', 'Detail'], array_map(fn ($c) => [$c['area'], $c['item'], $c['action'], json_encode($c['detail'])], $plan));
        $this->info(($this->option('dry-run') ? 'Dry run — nothing saved. ' : 'Applied. ')
            . count(array_filter($plan, fn ($c) => in_array($c['action'], ['add', 'overwrite', 'remove'], true))) . ' change(s).');
        return 0;
    }
}
