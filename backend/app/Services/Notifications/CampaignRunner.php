<?php

namespace App\Services\Notifications;

use App\Models\FirstTimeOffer;
use App\Models\NoticeCampaign;
use App\Models\NoticeSend;
use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CampaignRunner
{
    public function __construct(private NoticeAudience $audience, private NotificationService $sender) {}

    public static function quiet(): bool
    {
        $hour = now('Asia/Kolkata')->hour;

        return $hour >= 22 || $hour < 9;
    }

    public static function canPush($n, $device = null): bool
    {
        if (! in_array($n->type, ['customer_campaign', 'partner_campaign'])) {
            return true;
        }
        $app = $n->type === 'customer_campaign' ? 'customer_app' : 'partner_app';
        if ($device && ($device->app_type !== $app || $device->user_id !== $n->user_id)) {
            return false;
        }
        if ($n->expires_at && now()->gte($n->expires_at)) {
            return false;
        }
        if (! User::whereKey($n->user_id)->where('role', $n->data['campaign_role'])->where('is_active', true)->exists()) {
            return false;
        }
        if (! empty($n->data['offer_id']) && ! FirstTimeOffer::find($n->data['offer_id'])?->isCurrentlyValid()) {
            return false;
        }

        return ! self::quiet() && NotificationPreference::forUser($n->user_id, $app)->allows($n->type);
    }

    public function run(): void
    {
        NoticeCampaign::whereIn('status', ['scheduled', 'active'])->where('expires_at', '<=', now())->update(['status' => 'expired']);
        if (self::quiet()) {
            return;
        }
        foreach (NoticeCampaign::whereIn('status', ['scheduled', 'active'])->where('due_at', '<=', now())->orderBy('due_at')->cursor() as $job) {
            try {
                $c = $job->config;
                $offer = empty($c['offer']) ? null : FirstTimeOffer::find($c['offer']);
                if (! empty($c['offer']) && ! $offer?->isCurrentlyValid()) {
                    $job->update(['status' => 'expired']);

                    continue;
                }
                $users = $this->audience->query($c)->when($job->cursor, fn ($q, $id) => $q->where('id', '>', $id))->orderBy('id')->limit(200)->get();
                foreach ($this->audience->batch($users, $c) as $row) {
                    if (self::quiet()) {
                        return;
                    }
                    if ($row['eligible']) {
                        $this->deliver($job, $row, $offer);
                    }
                }
                $changes = ['cursor' => $users->last()?->id, 'due_at' => now()];
                if ($users->count() < 200) {
                    $changes = ['cursor' => null, 'last_run' => now(), 'status' => $job->kind === 'automation' ? 'active' : 'completed', 'due_at' => now()->addMinutes(30)];
                }
                NoticeCampaign::whereKey($job->id)->where('status', $job->status)->update($changes);
            } catch (\Throwable $e) {
                report($e);
                NoticeCampaign::whereKey($job->id)->where('status', $job->status)->update(['status' => 'failed']);
            }
        }
    }

    private function deliver($job, $row, $offer)
    {
        $c = $job->config;
        $user = $row['user'];
        $salon = $row['salon'];
        $cycle = $job->kind === 'automation' ? $c['repeat'] : 'once';
        $event = $row['events'][$cycle] ?? null;
        if ($event === null) {
            return;
        }
        $key = hash('sha256', implode('|', [$job->id, $user->id, in_array($cycle, ['tier', 'achieved', 'plan']) ? $salon?->id : '', $cycle, $event]));
        $vars = $row['vars'] + ['offer_name' => $offer?->name, 'discount_percentage' => $offer?->discount_type === 'percentage' ? $offer->discount_value : null];
        $map = [];
        foreach ($vars as $name => $value) {
            if ($value !== null) {
                $map['{{'.$name.'}}'] = (string) $value;
            }
        }
        $title = strtr($c['title'], $map);
        // Stable assignment across retries and recurring sends.
        $variant = ! empty($c['alternative']) && hexdec(substr(hash('sha256', $job->id.$user->id), 0, 2)) < 128 ? 'B' : 'A';
        $body = strtr($variant === 'B' ? $c['alternative'] : $c['body'], $map);
        if (str_contains($title.$body, '{{')) {
            return;
        }
        DB::transaction(function () use ($key, $job, $c, $user, $salon, $title, $body, $offer, $variant) {
            $current = NoticeCampaign::lockForUpdate()->find($job->id);
            if (! $current || ! in_array($current->status, ['scheduled', 'active']) || $current->expires_at?->isPast()) {
                return;
            }
            if (! User::whereKey($user->id)->where('role', $c['role'])->where('is_active', true)->lockForUpdate()->first()) {
                return;
            }
            if (NoticeSend::where('event_key', $key)->exists() || NoticeSend::where('user_id', $user->id)->where('created_at', '>=', today())->count() >= config('notifications.daily_campaign_limit', 2)) {
                return;
            }
            $pref = NotificationPreference::forUser($user->id, NoticeAudience::app($c['role']));
            if (! $pref->promotional_notifications) {
                return;
            }
            $expires = $current->expires_at;
            if ($offer?->ends_at && (! $expires || $offer->ends_at < $expires)) {
                $expires = $offer->ends_at;
            }
            if ($expires?->isPast()) {
                return;
            }
            $data = ['campaign_id' => $job->id, 'campaign_role' => $c['role'], 'destination' => $c['destination'], 'salon_id' => $salon?->id ?? ($c['target'] ?? null), 'offer_id' => $offer?->id, 'button' => $c['button'] ?? 'View', 'expires' => $expires?->toIso8601String()];
            $n = $this->sender->send($user, $c['role'] === 'customer' ? 'customer_campaign' : 'partner_campaign', mb_substr($title, 0, 150), mb_substr($body, 0, 500), $data, salon: $salon, dedupeKey: $key, pushImageUrl: $c['image'] ?? null, templateChannels: $pref->push_enabled && $c['push'] ? ['in_app', 'push'] : ['in_app']);
            if (! $n) {
                return;
            }
            if ($expires) {
                $n->update(['expires_at' => $expires]);
            }
            NoticeSend::create(['campaign_id' => $job->id, 'notification_id' => $n->id, 'user_id' => $user->id, 'created_at' => now(), 'event_key' => $key, 'variant' => $variant]);
        });
    }
}
