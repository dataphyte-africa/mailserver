<?php

namespace App\Console\Commands\Tor;

use App\Models\TorInvitation;
use App\Services\Tor\TorCopyDeliveryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecoverTorDeliveries extends Command
{
    protected $signature = 'tor:recover-deliveries';
    protected $description = 'Retry due signed copies and release abandoned TOR reminder claims';

    public function handle(TorCopyDeliveryService $copies): int
    {
        // A stopped worker may already have handed its copy to the transport.
        DB::table('tor_copy_deliveries')->where('status', 'sending')->where('updated_at', '<', now()->subHour())
            ->update(['status' => 'uncertain', 'updated_at' => now()]);
        $abandoned = TorInvitation::whereNull('signed_at')->whereNotNull('reminder_claim')
            ->where('reminder_claimed_at', '<', now()->subDay());
        (clone $abandoned)->where('status', 'queued')
            ->update(['status' => 'failed', 'reminder_claim' => null, 'reminder_claimed_at' => null]);
        $abandoned->whereNotIn('status', ['signed', 'revoked'])->update(['reminder_claim' => null, 'reminder_claimed_at' => null]);
        $copies->sendDue();

        return self::SUCCESS;
    }
}
