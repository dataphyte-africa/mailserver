<?php

namespace App\Services\Tor;

use App\Mail\TorCompletedMail;
use App\Models\TorInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class TorCopyDeliveryService
{
    public function record(TorInvitation $invitation): void
    {
        $recipients = ['signer' => [$invitation->email], 'organisation' => $invitation->flow->internal_recipients ?? []];
        foreach ($recipients as $type => $addresses) {
            foreach (array_unique($addresses, SORT_STRING | SORT_FLAG_CASE) as $address) {
                DB::table('tor_copy_deliveries')->insert([
                    'tor_invitation_id' => $invitation->id, 'recipient' => $address, 'copy_type' => $type,
                    'available_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function sendDue(?int $invitationId = null): void
    {
        $due = DB::table('tor_copy_deliveries')->where('status', 'pending')->where('available_at', '<=', now());
        if ($invitationId !== null) {
            $due->where('tor_invitation_id', $invitationId);
        }

        foreach ((clone $due)->orderBy('available_at')->orderBy('id')->limit(25)->get() as $copy) {
            // A concurrent request or scheduler can claim the same row only once per attempt.
            if (! (clone $due)->where('id', $copy->id)->where('attempts', $copy->attempts)->update([
                'status' => 'sending', 'attempts' => $copy->attempts + 1, 'updated_at' => now(),
            ])) {
                continue;
            }
            $attempt = $copy->attempts + 1;
            $status = 'sent';
            try {
                $invitation = TorInvitation::with('flow.organisation')->findOrFail($copy->tor_invitation_id);
                $sent = Mail::to($copy->recipient)->send(new TorCompletedMail($invitation, $copy->copy_type));
                if ($sent === null) {
                    throw new \RuntimeException('The mail transport did not accept the signed copy.');
                }
            } catch (Throwable $exception) {
                $status = $attempt >= 3 ? 'failed' : 'pending';
                Log::warning('TOR signed copy send failed.', ['delivery_id' => $copy->id, 'attempt' => $attempt, 'exception' => $exception::class]);
            }

            DB::table('tor_copy_deliveries')->where('id', $copy->id)->where('attempts', $attempt)->update([
                'status' => $status, 'available_at' => now()->addMinutes(5 * $attempt), 'updated_at' => now(),
            ]);
        }
    }
}
