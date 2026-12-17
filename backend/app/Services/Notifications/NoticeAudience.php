<?php

namespace App\Services\Notifications;

use App\Models\Appointment;
use App\Models\Cart;
use App\Models\FirstTimeOffer;
use App\Models\NoticeSend;
use App\Models\NotificationPreference;
use App\Models\Salon;
use App\Models\ServiceProvider;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\CustomerOfferEligibilityService;
use App\Services\WalletService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NoticeAudience
{
    const COMMON = ['state', 'city', 'area', 'registered_days', 'last_login_days', 'visits', 'last_visit_days', 'upcoming', 'cancelled', 'no_shows', 'service', 'weekend', 'today', 'app_version', 'last_active_days', 'opened'];

    const EXTRA = [
        'customer' => ['spend', 'average', 'visited_city', 'salons', 'birthday_days', 'cart_hours', 'unreviewed', 'refund_open', 'used_offer', 'payment_pending', 'last_booking_days', 'declining'],
        'admin' => ['spend', 'average', 'plan_days', 'tier_unlocked', 'earned_today', 'payout_pending', 'repeat_customers', 'status', 'rating', 'model', 'staff', 'services', 'coins', 'remaining', 'online', 'progress', 'refund_open', 'new_review_days', 'profile_incomplete'],
        'service_provider' => ['specialization', 'new_review_days', 'rating'],
        'collaborator' => ['assigned', 'drafts'],
    ];

    const TEXT = ['state', 'city', 'area', 'visited_city', 'service', 'app_version', 'status', 'model', 'specialization'];

    const DEST = ['customer' => ['inbox', 'explore', 'salon', 'cart', 'bookings', 'offers', 'refunds'], 'admin' => ['inbox', 'wallet', 'subscription', 'refunds'], 'service_provider' => ['inbox'], 'collaborator' => ['inbox']];

    public static function fields($role)
    {
        return array_merge($role === 'collaborator' ? ['city', 'area', 'registered_days', 'last_login_days', 'app_version', 'last_active_days', 'opened'] : self::COMMON, self::EXTRA[$role]);
    }

    public static function app($role)
    {
        return $role === 'customer' ? 'customer_app' : 'partner_app';
    }

    public function query($c)
    {
        return User::where('is_active', true)->where('role', $c['role'])->when($c['users'] ?? [], fn ($q, $ids) => $q->whereIn('id', $ids));
    }

    public static function matches(array $facts, array $c): bool
    {
        $rules = $c['rules'] ?? [];
        if (! $rules) {
            return true;
        }
        $any = $c['match'] === 'any';
        foreach ($rules as $r) {
            $x = $facts[$r['field']] ?? null;
            $v = trim((string) $r['value']);
            $ok = collect(is_array($x) ? $x : [$x])->contains(fn ($x) => $x !== null && match ($r['op']) {
                'contains' => str_contains(mb_strtolower((string) $x), mb_strtolower($v)),
                'eq' => is_numeric($x) && is_numeric($v) ? $x == $v : mb_strtolower((string) $x) === mb_strtolower($v),
                'gte' => $x >= $v,'lte' => $x <= $v, default => false
            });
            if ($any === $ok) {
                return $ok;
            }
        }

        return ! $any;
    }

    private function days($date)
    {
        return $date === null ? null : (int) Carbon::parse($date)->startOfDay()->diffInDays(today(), false);
    }

    // Load a bounded batch. The preview and the scheduler use the same evaluation.
    public function batch($users, $c)
    {
        $role = $c['role'];
        $customer = $role === 'customer';
        $owner = $role === 'admin';
        $provider = $role === 'service_provider';
        $app = self::app($role);
        $ids = $users->modelKeys();
        $target = $customer && ! empty($c['target']) ? Salon::whereKey($c['target'])->whereNull('deleted_at')->where('status', 'active')->first() : null;
        if ($customer && ! empty($c['target']) && ! $target) {
            return;
        }
        $offer = empty($c['offer']) ? null : FirstTimeOffer::find($c['offer']);
        $users->load(['city', 'subArea']);
        $prefs = NotificationPreference::whereIn('user_id', $ids)->where('app_type', $app)->get()->keyBy('user_id');
        $devices = UserDevice::pushable()->forAppType($app)->whereIn('user_id', $ids)->latest('last_active_at')->get()->groupBy('user_id');
        $history = NoticeSend::whereIn('user_id', $ids)->selectRaw('user_id, count(opened_at) as opens')->groupBy('user_id')->pluck('opens', 'user_id');
        $providers = $provider ? ServiceProvider::whereIn('user_id', $ids)->where('is_active', true)->get() : collect();
        $salons = collect();
        if (! $customer) {
            $sq = Salon::whereNull('deleted_at')->with(['city', 'subArea']);
            if ($provider) {
                $sq->whereIn('id', $providers->pluck('salon_id'));
            } else {
                if ($owner) {
                    $sq->whereIn('admin_id', $ids);
                } else {
                    $sq->where(fn ($q) => $q->whereIn('assigned_collaborator_id', $ids)->orWhereIn('submitted_by', $ids));
                }
            }
            if ($owner) {
                $sq->with(['latestSubscription'])->withCount(['providers', 'services']);
            }
            $salons = $sq->get()->keyBy('id');
        }
        $scheme = $owner ? app(WalletService::class)->schemeInForceOn() : null;
        $wallets = $owner ? DB::table('salon_wallets')->whereIn('salon_id', $salons->keys())->get()->keyBy('salon_id') : collect();
        $earned = $owner ? DB::table('wallet_transactions')->whereIn('salon_id', $salons->keys())->where('type', 'earned')->where('created_at', '>=', today())->selectRaw('salon_id, SUM(coins) as coins')->groupBy('salon_id')->pluck('coins', 'salon_id') : collect();
        $pending = $owner ? DB::table('salon_payouts')->whereIn('salon_id', $salons->keys())->where('status', '!=', 'distributed')->pluck('salon_id') : collect();
        $carts = $customer ? Cart::whereIn('customer_id', $ids)->where('status', 'active')->whereHas('items')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->latest('updated_at')->get()->groupBy('customer_id') : collect();
        $fields = array_column($c['rules'] ?? [], 'field');
        $needsHistory = array_intersect($fields, ['visits', 'spend', 'average', 'last_visit_days', 'last_booking_days', 'today', 'upcoming', 'payment_pending', 'cancelled', 'no_shows', 'used_offer', 'weekend', 'unreviewed', 'rating', 'new_review_days', 'salons', 'declining', 'service', 'visited_city', 'refund_open', 'repeat_customers', 'tier_unlocked'])
            || ($customer && ! empty($c['salons'])) || in_array($c['repeat'] ?? 'once', ['visit', 'achieved'])
            || preg_match('/\{\{(visits|today|salon_name)\}\}/', ($c['body'] ?? '').($c['title'] ?? '').($c['alternative'] ?? ''));
        $aq = Appointment::select('id', 'salon_id', 'customer_id', 'appointed_provider_id', 'serving_provider_id', 'appointment_date', 'start_time', 'booking_source', 'completed_at', 'status', 'created_at', 'final_billed_amount', 'total_amount', 'first_time_discount_amount', 'payment_hold_expires_at');
        if ($customer) {
            $aq->whereIn('customer_id', $ids);
        } else {
            $aq->whereIn('salon_id', $salons->keys());
        }
        if (in_array('service', $fields)) {
            $aq->with('services.service.template');
        }
        if (in_array('visited_city', $fields)) {
            $aq->with('salon.city');
        } elseif ($customer) {
            $aq->with('salon:id,name');
        }
        if (array_intersect(['unreviewed', 'new_review_days', 'rating'], $fields)) {
            $aq->with('review');
        }
        $appointments = ! $needsHistory || $role === 'collaborator' ? collect() : $aq->orderByDesc('appointment_date')->orderByDesc('start_time')->get()->groupBy($customer ? 'customer_id' : 'salon_id');
        $refunds = in_array('refund_open', $fields) ? DB::table('refund_tickets')->whereIn('status', ['open', 'in_review', 'escalated'])->whereIn('appointment_id', $appointments->collapse()->pluck('id'))->pluck('appointment_id') : collect();
        foreach ($users as $u) {
            $pref = $prefs->get($u->id);
            $device = $devices->get($u->id)?->first();
            $base = ['state' => $u->city?->state, 'city' => $u->city?->name, 'area' => $u->subArea?->name, 'registered_days' => $this->days($u->created_at), 'last_login_days' => $this->days($u->last_login_at), 'app_version' => $device?->app_version, 'last_active_days' => $this->days($device?->last_active_at), 'opened' => $history[$u->id] ?? 0];
            $branches = match ($role) {
                'admin' => $salons->where('admin_id', $u->id),
                'service_provider' => $salons->only($providers->where('user_id', $u->id)->pluck('salon_id')->all()),
                default => collect([null])
            };
            if ($role === 'collaborator') {
                $assigned = $salons->filter(fn ($salon) => in_array($u->id, [$salon->assigned_collaborator_id, $salon->submitted_by], true));
                $base += ['assigned' => $assigned->count(), 'drafts' => $assigned->whereIn('status', ['pending', 'pending_approval', 'rejected', 'needs_correction'])->count()];
            }
            foreach ($branches as $s) {
                $all = $appointments->get($customer ? $u->id : $s?->id, collect());
                $salonIds = $c['salons'] ?? [];
                if ($salonIds) {
                    if ($customer) {
                        $all = $all->whereIn('salon_id', $salonIds);
                        if (! $all->where('status', 'completed')->count()) {
                            continue;
                        }
                    } elseif (! in_array($s?->id, $salonIds, true)) {
                        continue;
                    }
                }
                $f = $base;
                if ($s) {
                    $f['state'] = $s->city?->state;
                    $f['city'] = $s->city?->name;
                    $f['area'] = $s->subArea?->name;
                }
                if ($provider) {
                    $p = $providers->where('user_id', $u->id)->firstWhere('salon_id', $s->id);
                    $all = $all->filter(fn ($a) => ($a->serving_provider_id ?? $a->appointed_provider_id) === $p->id);
                    $f['specialization'] = $p->specialization;
                }
                $visits = $all->where('status', 'completed');
                $last = $visits->first();
                $f['last_visit_days'] = $this->days($last?->appointment_date);
                if (in_array('last_booking_days', $fields)) {
                    $f['last_booking_days'] = $this->days($all->sortByDesc('created_at')->first()?->created_at);
                }
                $f['upcoming'] = $all->where('status', 'scheduled')->filter(fn ($a) => Carbon::parse($a->appointment_date.' '.$a->start_time)->isFuture())->count();
                $f['today'] = $all->where('status', 'scheduled')->where('appointment_date', today()->toDateString())->filter(fn ($a) => Carbon::parse($a->appointment_date.' '.$a->start_time)->isFuture())->count();
                $f['payment_pending'] = $all->where('status', 'pending_payment')->where('payment_hold_expires_at', '>', now()->toDateTimeString())->count();
                if (in_array('refund_open', $fields)) {
                    $f['refund_open'] = $all->whereIn('id', $refunds)->count();
                }
                $window = (int) ($c['days'] ?? 0);
                $recent = $window ? $all->where('appointment_date', '>=', today()->subDays($window - 1)->toDateString()) : $all;
                $f['cancelled'] = $recent->where('status', 'cancelled')->count();
                $f['no_shows'] = $recent->where('status', 'no_show')->count();
                $done = $recent->where('status', 'completed');
                $amount = fn ($a) => (float) ($a->final_billed_amount ?? $a->total_amount);
                $f['visits'] = $done->count();
                $f['spend'] = $done->sum($amount);
                $f['average'] = $done->avg($amount);
                if ($window) {
                    $f['declining'] = (int) ($f['spend'] < $visits->whereBetween('appointment_date', [today()->subDays(2 * $window - 1)->toDateString(), today()->subDays($window)->toDateString()])->sum($amount));
                }
                $f['salons'] = $done->pluck('salon_id')->unique()->count();
                $f['used_offer'] = $done->where('first_time_discount_amount', '>', 0)->count();
                if (in_array('weekend', $fields)) {
                    $f['weekend'] = $done->filter(fn ($a) => Carbon::parse($a->appointment_date)->isWeekend())->count();
                }
                if (in_array('service', $fields)) {
                    $f['service'] = $done->flatMap(fn ($a) => $a->services->map(fn ($line) => $line->service?->template?->name))->filter()->unique()->all();
                }
                if (in_array('visited_city', $fields)) {
                    $f['visited_city'] = $done->map(fn ($a) => $a->salon?->city?->name)->filter()->unique()->all();
                }
                if (in_array('unreviewed', $fields)) {
                    $f['unreviewed'] = $done->filter(fn ($a) => ! $a->review)->count();
                }
                if (array_intersect(['rating', 'new_review_days'], $fields)) {
                    $reviews = $done->map(fn ($a) => $a->review)->filter();
                    $f['rating'] = $owner ? $s->avg_rating : $reviews->avg('rating');
                    $f['new_review_days'] = $this->days($reviews->max('created_at'));
                }
                $cart = $carts->get($u->id)?->first();
                if ($cart) {
                    $f['cart_hours'] = (int) $cart->updated_at->diffInHours(now());
                }
                if ($u->date_of_birth) {
                    $b = Carbon::parse($u->date_of_birth)->year(today()->year)->startOfDay();
                    if ($b < today()) {
                        $b->addYear();
                    }
                    $f['birthday_days'] = (int) today()->diffInDays($b);
                }
                $next = null;
                $sub = null;
                $achieved = null;
                if ($owner) {
                    $sub = $s->latestSubscription;
                    $wallet = $wallets->get($s->id);
                    $count = $wallet?->completed_online_appointments_count ?? 0;
                    $f['earned_today'] = (int) ($earned[$s->id] ?? 0);
                    $f['payout_pending'] = (int) $pending->contains($s->id);
                    if (in_array('repeat_customers', $fields)) {
                        $f['repeat_customers'] = $done->whereNotNull('customer_id')->groupBy('customer_id')->filter(fn ($visits) => $visits->count() > 1)->count();
                    }
                    $completedToday = $visits->where('booking_source', 'online')->where('completed_at', '>=', today()->toDateTimeString())->count();
                    $achieved = $scheme?->tiers->filter(fn ($tier) => $tier->appointments_from > 1 && $tier->appointments_from > $count - $completedToday && $tier->appointments_from <= $count)->last();
                    $f['tier_unlocked'] = (int) ($achieved && $s->status === 'active');
                    $next = $scheme?->tiers->firstWhere(fn ($tier) => $tier->appointments_from > max(1, $count));
                    $f += ['status' => $s->status, 'model' => $s->billingModel(), 'staff' => $s->providers_count, 'services' => $s->services_count, 'online' => $count, 'coins' => $wallet?->coin_balance ?? 0, 'profile_incomplete' => (int) (! $s->cover_photo_url || ! $s->services_count)];
                    if ($sub?->end_date) {
                        $f['plan_days'] = -$this->days($sub->end_date);
                    }
                    if ($next && $s->status === 'active') {
                        $f['remaining'] = $next->appointments_from - $count;
                        $f['progress'] = floor(100 * $count / $next->appointments_from);
                    }
                }
                if (! self::matches($f, $c)) {
                    continue;
                }
                $eligible = $pref?->promotional_notifications ?? true;
                if (! empty($c['offer'])) {
                    $eligible = $eligible && $offer?->isCurrentlyValid() && ($customer
                        ? ! empty($c['target']) && app(CustomerOfferEligibilityService::class)->isCustomerEligibleForOffer($u, $offer, $c['target'])
                        : (! $s || $offer->participates($s->id)));
                    if (! $eligible && $s) {
                        continue;
                    }
                }
                $vars = ['earned_today' => $f['earned_today'] ?? null, 'first_name' => explode(' ', trim($u->name ?? ''))[0] ?: 'there', 'city' => $f['city'], 'salon_name' => $s?->name ?? $target?->name ?? ($customer ? $last?->salon?->name : null), 'reward_points' => $f['coins'] ?? null, 'remaining_bookings' => $f['remaining'] ?? null, 'next_reward' => $next?->coins_awarded, 'subscription_expiry' => $sub?->end_date ? Carbon::parse($sub->end_date)->format('d M Y') : null, 'visits' => $f['visits'], 'today' => $f['today']];
                yield ['user' => $u, 'salon' => $s, 'vars' => $vars, 'eligible' => $eligible, 'push' => (bool) $device && ($pref?->push_enabled ?? true), 'events' => ['achieved' => $achieved?->id, 'tier' => $next ? $scheme->id.'/'.$next->id : null, 'visit' => $last?->id, 'cart' => $cart ? $cart->id.'/'.$cart->updated_at : null, 'plan' => $sub?->end_date, 'year' => today()->year, 'day' => today()->toDateString(), 'once' => 'once']];
                if (! in_array($c['repeat'] ?? 'once', ['tier', 'achieved', 'plan'])) {
                    break;
                }
            }
        }
    }
}
