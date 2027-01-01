<?php

namespace App\Console\Commands;

use App\Models\Payment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Shop N3: a consent request nobody answered for 7 days expires; the shopkeeper is told and may send it again once. */
class ExpireShopConsents extends Command
{
    protected $signature = 'shop:expire-consents';

    protected $description = 'Expire staff shop consent requests older than 7 days';

    public function handle(): int
    {
        $expired = 0;
        $old = DB::table('payments as p')->join('shopkeepers as s', 's.id', '=', 'p.shopkeeper_id')
            ->where('p.status', 'Pending Consent')->where('p.created_at', '<', now()->subDays(Payment::CONSENT_DAYS))
            ->get(['p.id', 'p.order_id', 'p.shopkeeper_id', 'p.resent_from', 's.resort_id']);
        foreach ($old as $p) {
            // Only if still waiting: the employee may have answered since the list was read.
            if (!DB::table('payments')->where('id', $p->id)->where('status', 'Pending Consent')->update(['status' => 'Expired', 'updated_at' => now()])) {
                continue;
            }
            $expired++;
            Payment::tellShopkeeper($p->resort_id, $p->shopkeeper_id, 'Consent Expired',
                "The consent request for order {$p->order_id} expired: no answer in " . Payment::CONSENT_DAYS . ' days.'
                . ($p->resent_from ? '' : ' You can send it again once.'), $p->id);
        }
        $this->info("Expired {$expired} consent request(s).");

        return self::SUCCESS;
    }
}
