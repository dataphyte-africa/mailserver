<?php

namespace App\Jobs\Tor;

use App\Mail\TorInvitationMail;
use App\Models\TorFlow;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class QueueTorInvitationReminders implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;

    public function __construct(public int $flowId, public int $maxId, public ?array $invitationIds = null, public int $afterId = 0, public ?string $requestedAt = null)
    {
        $this->requestedAt ??= now()->toIso8601String();
    }

    public function handle(): void
    {
        $flow = TorFlow::find($this->flowId);
        if (! $flow || ! $flow->canInviteSigners()) return;
        $query = $flow->invitations()->where('id', '>', $this->afterId)->where('id', '<=', $this->maxId);
        if ($this->invitationIds !== null) $query->whereKey($this->invitationIds);
        $ids = $query->orderBy('id')->limit(50)->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($flow, $id): void {
                $invitation = $flow->invitations()->whereKey($id)->lockForUpdate()->first();
                if (! $invitation || in_array($invitation->status, ['signed', 'revoked', 'queued'], true) || $invitation->signed_at !== null || $invitation->reminder_claim !== null) return;
                // A retry must not resend messages accepted since this bulk request began.
                if ($invitation->sent_at?->greaterThanOrEqualTo(\Illuminate\Support\Carbon::parse($this->requestedAt))) return;
                $claim = (string) Str::uuid();
                $invitation->forceFill(['status' => 'queued', 'reminder_claim' => $claim, 'reminder_claimed_at' => now()])->save();
                $mail = (new TorInvitationMail($invitation->load('flow.organisation'), $claim))->onQueue('emails');
                DB::afterCommit(function () use ($mail, $invitation) {
                    try {
                        Mail::to($invitation->email)->queue($mail);
                    } catch (\Throwable $exception) {
                        $mail->failed($exception);
                        throw $exception;
                    }
                });
            });
        }
        if ($ids->count() === 50) self::dispatch($this->flowId, $this->maxId, $this->invitationIds, (int) $ids->last(), $this->requestedAt);
    }
}
