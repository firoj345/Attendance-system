<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use App\Models\Broadcast;
use App\Models\User;
use App\Models\Role;
use App\Mail\BroadcastMail;
use App\Notifications\SlackNotification;
use App\Notifications\Notifications as InAppNotification;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Notification;
use Throwable;
use Carbon\Carbon;


class BroadcastSendJob implements ShouldQueue
{

    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $broadcast;
    protected $initiatorUserId;
    public function __construct(Broadcast $broadcast, $initiatorUserId = null)
    {
        $this->broadcast = $broadcast;
        $this->initiatorUserId = $initiatorUserId; // optional: user who created broadcast

    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $broadcast = Broadcast::find($this->broadcast->id);
        if (!$broadcast) {
            Log::warning("BroadcastSendJob: broadcast not found id={$this->broadcast->id}");
            return;
        }

        // don't re-send if already sent
        if ($broadcast->status === Broadcast::STATUS_SENT) {
            return;
        }

        try {
            // Resolve target users
            if ($broadcast->audience === 'all') {
                $users = User::where('tenant_id', $broadcast->tenant_id)->get();
            } else {
                $rawRoles = $broadcast->roles ?? [];
                $resolvedRoleIds = Role::where('tenant_id', $broadcast->tenant_id)
                    ->where(function ($q) use ($rawRoles) {
                        $q->whereIn('role_id', (array)$rawRoles)
                            ->orWhereIn('name', (array)$rawRoles);
                    })
                    ->pluck('role_id')
                    ->toArray();

                $users = User::where('tenant_id', $broadcast->tenant_id)
                    ->whereIn('role_id', $resolvedRoleIds)
                    ->get();
            }

            $notify_type = "Broadcast";
            $notify_type_details_id = $broadcast->id;
            $initiator = $broadcast->user()->first();

            $info = [
                "first_name" => $initiator->first_name ?? '',
                "last_name"  => $initiator->last_name ?? '',
                "photo"      => $initiator->profile->photo ?? '',
                "info"       => $broadcast->title,
                "notify_type" => $notify_type,
                "notify_type_details_id" => $notify_type_details_id
            ];

            $channels = (array) $broadcast->channels;

            // In-App
            if (in_array('in_app', $channels)) {
                Notification::send($users, new InAppNotification($info));
                // Optionally: broadcast realtime events
            }

            // Email
            if (in_array('email', $channels)) {
                foreach ($users as $u) {
                    if (!empty($u->email)) {
                        Mail::to($u->email)->queue(new BroadcastMail($broadcast->title, $broadcast->body, $initiator));
                    }
                }
            }

            // Slack
            if (in_array('slack', $channels)) {
                Notification::send($users, new SlackNotification(
                    label: "Broadcast",
                    attendance: null,
                    user: $initiator,
                    message: $broadcast->title,
                    notificationType: 'broadcast'
                ));
            }

            // mark as sent
            $broadcast->status = Broadcast::STATUS_SENT;
            $broadcast->sent_at = Carbon::now();
            $broadcast->save();
        } catch (Throwable $e) {
            Log::error("BroadcastSendJob failed for id={$broadcast->id}: " . $e->getMessage());
            // mark as failed
            $broadcast->status = Broadcast::STATUS_FAILED;
            $broadcast->save();
            // optionally rethrow if you want queue retry behavior
            // throw $e;
        }
    }
}
