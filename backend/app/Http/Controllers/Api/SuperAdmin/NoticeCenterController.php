<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\FirstTimeOffer;
use App\Models\NoticeCampaign;
use App\Models\NoticeSend;
use App\Models\Salon;
use App\Models\User;
use App\Services\CustomerOfferEligibilityService;
use App\Services\Notifications\CampaignRunner;
use App\Services\Notifications\NoticeAudience;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class NoticeCenterController extends Controller
{
    public function engage(Request $request, string $id)
    {
        abort_unless(Str::isUuid($id), 404);
        $request->validate(['event' => 'required|in:open,click']);
        $q = NoticeSend::where('notification_id', $id)->where('user_id', $request->user()->id)->whereHas('notification', fn ($n) => $n->whereNull('dismissed_at')->where(fn ($b) => $b->whereNull('expires_at')->orWhere('expires_at', '>', now())));
        $notice = (clone $q)->firstOrFail()->notification;
        abort_unless($notice->data['campaign_role'] === $request->user()->role, 403);
        $offer = empty($notice->data['offer_id']) ? null : FirstTimeOffer::find($notice->data['offer_id']);
        abort_if(! empty($notice->data['offer_id']) && ! $offer?->isCurrentlyValid(), 410);
        if ($offer && $notice->type === 'customer_campaign') {
            abort_unless(app(CustomerOfferEligibilityService::class)->isCustomerEligibleForOffer($request->user(), $offer, $notice->data['salon_id']), 410);
        }
        $notice->update(['is_read' => true, 'read_at' => $notice->read_at ?? now()]);
        (clone $q)->whereNull('opened_at')->update(['opened_at' => now()]);
        if ($request->event === 'click') {
            $q->whereNull('clicked_at')->update(['clicked_at' => now()]);
        }

        return response()->json(['ok' => true, 'notice' => $notice->only(['title', 'message', 'data']), 'offer' => $offer?->only(['name', 'description', 'ends_at'])]);
    }

    public function index(Request $request)
    {
        if ($request->filled('search')) {
            $v = $request->validate(['search' => 'string|min:2|max:80', 'role' => ['required', Rule::in(array_keys(NoticeAudience::EXTRA))], 'scope' => 'required|in:users,salons']);
            $term = '%'.mb_strtolower(trim($v['search'])).'%';
            $salon = $v['scope'] === 'salons';
            $query = $salon ? Salon::whereNull('deleted_at') : User::where('role', $v['role'])->where('is_active', true);
            $results = $query->where(fn ($q) => $q->whereRaw('lower(name) like ?', [$term])->orWhere($salon ? 'phone_num' : 'phone', 'like', $term))->limit(15)->get();

            return response()->json($results->map(fn ($x) => ['id' => $x->id, 'name' => $x->name.' · '.substr($salon ? $x->phone_num : $x->phone, -4)]));
        }
        if ($request->filled('report')) {
            $id = $request->validate(['report' => 'uuid'])['report'];
            $job = NoticeCampaign::findOrFail($id);
            // Attribute a completed booking to its most recent preceding customer click within seven days.
            $bookings = Appointment::where('status', 'completed')->where('created_at', '>=', $job->created_at)
                ->whereIn('customer_id', NoticeSend::select('user_id')->where('campaign_id', $id)->whereNotNull('clicked_at'));
            $since = DB::getDriverName() === 'sqlite'
                ? "datetime(appointments.created_at, '-7 days')"
                : "appointments.created_at - interval '7 days'";
            $lastClick = NoticeSend::select('campaign_id')->whereColumn('user_id', 'appointments.customer_id')
                ->whereColumn('clicked_at', '<=', 'appointments.created_at')->whereRaw("clicked_at >= $since")
                ->latest('clicked_at')->orderByDesc('id')->limit(1);
            $summary = $bookings->where($lastClick, '=', $id)->selectRaw(
                'count(*) as bookings, sum(coalesce(final_billed_amount, total_amount, 0)) as billed, sum(case when first_time_discount_amount > 0 then 1 else 0 end) as discounted'
            )->first();
            $count = (int) $summary->bookings;
            $revenue = (float) $summary->billed;
            $redeemed = (int) $summary->discounted;

            $variants = $job->sends()->selectRaw('variant, count(*) as sent, count(opened_at) as opens, count(clicked_at) as clicks')->groupBy('variant')->get();

            return response()->json(compact('count', 'revenue', 'redeemed', 'variants'));
        }
        $fields = [];
        foreach (NoticeAudience::EXTRA as $role => $more) {
            $fields[$role] = NoticeAudience::fields($role);
        }
        $items = NoticeCampaign::latest()->withCount(['sends', 'sends as opens' => fn ($q) => $q->whereNotNull('opened_at'), 'sends as clicks' => fn ($q) => $q->whereNotNull('clicked_at'),
            'sends as reads' => fn ($q) => $q->whereHas('notification', fn ($n) => $n->where('is_read', true)),
            'sends as accepted' => fn ($q) => $q->whereHas('notification.deliveries', fn ($d) => $d->where('status', 'sent')),
            'sends as failed' => fn ($q) => $q->whereHas('notification.deliveries', fn ($d) => $d->where('status', 'failed'))])->get();

        return response()->json(['items' => $items, 'fields' => $fields, 'text' => NoticeAudience::TEXT, 'dest' => NoticeAudience::DEST, 'quiet' => CampaignRunner::quiet(), 'offers' => FirstTimeOffer::active()->get(['id', 'name', 'ends_at']), 'unique' => NoticeSend::distinct()->count('user_id'), 'optouts' => DB::table('notification_preferences')->where('promotional_notifications', false)->count()]);
    }

    public function store(Request $r, NoticeAudience $audience)
    {
        $action = $r->validate(['action' => 'required|in:preview,draft,audience,schedule,automation,test,cancel,pause,resume'])['action'];
        if (in_array($action, ['cancel', 'pause', 'resume'])) {
            $id = $r->validate(['id' => 'required|uuid'])['id'];
            [$from,$to] = match ($action) {
                'pause' => [['active'], 'paused'],'resume' => [['paused'], 'active'],default => [['draft', 'scheduled', 'paused', 'active', 'failed', 'saved'], 'cancelled']
            };
            abort_unless(NoticeCampaign::whereKey($id)->whereIn('status', $from)->update(['status' => $to]), 409);

            return response()->json(['ok' => true]);
        }
        $role = $r->validate(['role' => ['required', Rule::in(array_keys(NoticeAudience::EXTRA))]])['role'];
        $send = ! in_array($action, ['preview', 'audience', 'draft']);
        $need = $send ? 'required' : 'nullable';
        $c = $r->validate([
            'role' => 'required', 'name' => ($action === 'preview' ? 'nullable' : 'required').'|string|max:100',
            'match' => 'required|in:any,all', 'rules' => 'array|max:20', 'rules.*' => 'array:field,op,value',
            'rules.*.field' => ['required', Rule::in(NoticeAudience::fields($role))], 'rules.*.op' => 'required|in:eq,gte,lte,contains', 'rules.*.value' => 'required|string|max:80',
            'days' => 'integer|min:0|max:3650', 'users' => 'array|max:100', 'users.*' => 'uuid', 'salons' => 'array|max:100', 'salons.*' => 'uuid',
            'title' => "$need|string|max:110", 'body' => "$need|string|max:350", 'alternative' => 'nullable|string|max:350', 'image' => 'nullable|url:https|max:450', 'button' => 'nullable|string|max:32',
            'push' => 'required|boolean', 'destination' => ['required', Rule::in(NoticeAudience::DEST[$role])],
            'target' => 'nullable|uuid|exists:salons,id', 'offer' => 'nullable|uuid|exists:first_time_offers,id', 'automatic' => 'boolean', 'repeat' => 'required|in:once,day,year,visit,tier,cart,plan,achieved',
            'start' => 'nullable|date', 'end' => 'nullable|date', 'key' => 'required|uuid']);
        foreach ($c['rules'] ?? [] as $rule) {
            $text = in_array($rule['field'], NoticeAudience::TEXT);
            abort_if($text ? ! in_array($rule['op'], ['eq', 'contains']) : (! is_numeric($rule['value']) || $rule['op'] === 'contains'), 422, 'Check your filter value and operator.');
            abort_if($rule['field'] === 'declining' && empty($c['days']), 422, 'Choose a spending window.');
        }
        abort_if($role === 'collaborator' && ! empty($c['salons']), 422);
        if ($send || $action === 'preview') {
            $offer = empty($c['offer']) ? null : FirstTimeOffer::find($c['offer']);
            if (! empty($c['offer'])) {
                abort_unless($offer?->isCurrentlyValid(), 422, 'Choose an active offer.');
                if ($role === 'customer') {
                    abort_if(empty($c['target']) || ! $offer->participates($c['target']), 422, 'Choose a participating salon for the customer offer.');
                    $c['destination'] = 'salon';
                }
            }
            if ($role === 'customer' && ! empty($c['target'])) {
                abort_unless(Salon::whereKey($c['target'])->where('status', 'active')->whereNull('deleted_at')->exists(), 422, 'Select an active salon.');
            }
        }
        if ($send) {
            abort_if($c['destination'] === 'salon' && empty($c['target']), 422, 'Select a destination salon.');
            abort_if($action === 'test' && (! count($c['users'] ?? []) || count($c['users']) > 5), 422, 'Select one to five test recipients.');
            abort_if($action === 'automation' && empty($c['rules']), 422, 'Add at least one trigger condition.');
            abort_if(in_array($c['repeat'], ['tier', 'plan', 'achieved']) && $role !== 'admin' || $c['repeat'] === 'cart' && $role !== 'customer', 422);
            $msg = $c['title'].$c['body'].($c['alternative'] ?? '');
            abort_if($c['repeat'] === 'visit' && $role === 'collaborator', 422);
            abort_if($action === 'automation' && $c['repeat'] === 'tier' && ! array_intersect(array_column($c['rules'], 'field'), ['remaining', 'progress']), 422, 'Add a reward progress condition.');
            $tokens = ['first_name', 'city', 'visits', 'today'];
            if ($role !== 'collaborator') {
                $tokens[] = 'salon_name';
            }
            if ($role === 'admin') {
                array_push($tokens, 'remaining_bookings', 'earned_today', 'reward_points', 'next_reward', 'subscription_expiry');
            }
            if (! empty($c['offer'])) {
                array_push($tokens, 'offer_name', 'discount_percentage');
            }
            abort_if(str_contains(preg_replace('/\{\{('.implode('|', $tokens).')\}\}/', '', $msg), '{'), 422, 'Check personalisation fields and linked offer.');
        }
        if ($action === 'preview') {
            $matched = $eligible = $push = 0;
            $audience->query($c)->chunkById(150, function ($users) use (&$matched, &$eligible, &$push, $audience, $c) {
                foreach ($audience->batch($users, $c) as $row) {
                    $matched++;
                    if ($row['eligible']) {
                        $eligible++;
                        if ($row['push'] && $c['push']) {
                            $push++;
                        }
                    }
                }
            });

            return response()->json(compact('matched', 'eligible', 'push') + ['excluded' => $matched - $eligible, 'inbox_only' => $eligible - $push]);
        }
        foreach (['start', 'end'] as $time) {
            if (! empty($c[$time]) && ! preg_match('/(Z|[+-]\\d\\d:\\d\\d)$/', $c[$time])) {
                $c[$time] = Carbon::parse($c[$time], 'Asia/Kolkata')->toIso8601String();
            }
        }
        $due = empty($c['start']) || $action === 'test' ? now() : Carbon::parse($c['start'])->timezone(config('app.timezone'));
        $end = empty($c['end']) ? null : Carbon::parse($c['end'])->timezone(config('app.timezone'));
        if ($send) {
            abort_if($end && ($end <= $due || $end <= now()), 422, 'Expiry must be after delivery.');
        }
        $status = match ($action) {
            'draft' => 'draft','audience' => 'saved','automation' => 'active',default => 'scheduled'
        };
        $job = NoticeCampaign::firstOrCreate(['id' => $c['key']], ['kind' => $action, 'status' => $status, 'name' => $c['name'], 'author_id' => $r->user()->id, 'config' => $c, 'due_at' => $due, 'expires_at' => $end]);

        return response()->json(['id' => $job->id, 'status' => $job->status]);
    }
}
