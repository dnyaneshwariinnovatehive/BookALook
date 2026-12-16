<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Combo;
use App\Models\Salon;
use App\Models\SalonWorkingHour;
use App\Models\Service;
use App\Models\ServiceProvider;
use App\Support\GenderFocus;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The customer-facing salon profile. Everything a shopper needs to decide and
 * to build a cart, shaped so the app does not have to stitch it together.
 */
class SalonController extends Controller
{
    private const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /**
     * `category_id` value that means "salons offering a combo package".
     *
     * Combos are built by a salon from its own services rather than listed
     * against a catalogue category, so the app sends this instead of a category
     * uuid. It is compared lowercased, so `Combo` works as well as `combo`.
     */
    public const COMBO_CATEGORY_SENTINEL = Combo::CATEGORY_SENTINEL;

    public function show(Request $request, $id)
    {
        $salon = Salon::with(['city:id,name,state', 'currentSubscription.plan'])->find($id);

        if (! $salon || $salon->status === 'rejected') {
            return response()->json(['message' => 'Salon not found.'], 404);
        }

        $user = $request->user('sanctum') ?: $request->user() ?: auth('sanctum')->user() ?: auth()->user();

        $services = $this->services($salon->id, $user, $salon->gender_focus);
        $availability = $this->availabilityToday($salon);
        $bookable = $this->bookability($salon, $services);

        $isFavourited = false;
        if ($user) {
            $isFavourited = $user->favouriteSalons()->where('salon_id', $salon->id)->exists();
        }

        $firstTimeOffer = null;
        if ($user && class_exists(\App\Services\CustomerOfferEligibilityService::class)) {
            $eligibleOffers = app(\App\Services\CustomerOfferEligibilityService::class)
                ->getEligibleOffersForCustomerAndSalon($user, $salon->id);

            if ($eligibleOffers->isNotEmpty()) {
                $topOffer = $eligibleOffers->first();
                $firstTimeOffer = [
                    'eligible' => true,
                    'offer_id' => $topOffer->id,
                    'offer_name' => $topOffer->name,
                    'scope' => $topOffer->scope,
                    'discount_type' => $topOffer->discount_type,
                    'discount_value' => (float) $topOffer->discount_value,
                    'max_discount_cap' => $topOffer->max_discount_cap ? (float) $topOffer->max_discount_cap : null,
                    'label' => (function () use ($topOffer) {
                        $val = (float) $topOffer->discount_value;
                        $formatted = ($val == (int) $val) ? (string) (int) $val : (string) $val;
                        return $topOffer->discount_type === \App\Models\FirstTimeOffer::TYPE_PERCENTAGE
                            ? "{$formatted}% OFF on First Visit"
                            : "Flat ₹{$formatted} OFF on First Visit";
                    })(),
                ];
            }
        }

        return response()->json([
            'salon' => [
                'id' => $salon->id,
                'name' => $salon->name,
                'slug' => $salon->slug,
                'description' => $salon->description,
                'address' => $salon->address,
                'pincode' => $salon->pincode,
                // phone_num is the owner's personal number. It is never sent to
                // a customer — the description carries the salon's own story.
                'map_url' => $salon->map_url,
                'latitude' => $salon->latitude,
                'longitude' => $salon->longitude,
                'city' => $salon->city?->name,
                'state' => $salon->city?->state,
                'gender_focus' => $salon->gender_focus,

                'cover_photo_url' => $salon->cover_photo_url,
                // Shared by every customer, so cached. Everything personal or
                // live below (services, prices, offers, favourites, hours,
                // bookability) is read fresh on every request.
                'gallery' => \App\Support\AppCache::remember(\App\Support\CacheKeys::salonGallery($salon->id), \App\Support\CacheKeys::TTL_SALON_PROFILE, fn () => $this->gallery($salon)),

                'rating' => \App\Support\AppCache::remember(\App\Support\CacheKeys::salonRatings($salon->id), \App\Support\CacheKeys::TTL_SALON_PROFILE, fn () => $this->ratings($salon)),

                'advance_required' => (bool) $salon->advance_required,
                'advance_refundable' => (bool) $salon->advance_refundable,
                'advance_percentage_default' => (float) $salon->advance_percentage_default,

                'is_favourited' => $isFavourited,
                'first_time_offer' => $firstTimeOffer,

                'is_bookable' => $bookable['is_bookable'],
                'unavailable_reason' => $bookable['reason'],

                'is_open_now' => $availability['is_open_now'],
                'open_status_label' => $availability['label'],
                'today_hours' => $availability['today'],
                'working_hours' => $availability['week'],
                'upcoming_closures' => $this->upcomingClosures($salon->id),

                'categories' => $this->categories($services),
                'services' => $services,
                'combos' => $this->combos($salon->id),
                'team' => $this->team($salon->id),
            ],
        ]);
    }

    /**
     * Active, bookable services with their template detail and how many staff
     * can actually perform each one.
     */
    private function services(string $salonId, ?\App\Models\User $user = null, ?string $salonFocus = null): array
    {
        $rows = Service::with(['template.category:id,name,icon_url', 'upsells:id'])
            ->where('salon_id', $salonId)
            ->where('is_active', true)
            ->orderBy('display_order')
            ->get();

        $providerCounts = DB::table('provider_services')
            ->join('service_providers', 'service_providers.id', '=', 'provider_services.provider_id')
            ->where('service_providers.salon_id', $salonId)
            ->where('service_providers.is_active', true)
            ->whereNull('service_providers.deleted_at')
            ->groupBy('provider_services.service_id')
            ->pluck(DB::raw('count(*) as total'), 'provider_services.service_id')
            ->all();

        $bookingStats = DB::table('appointment_services')
            ->join('appointments', 'appointments.id', '=', 'appointment_services.appointment_id')
            ->where('appointments.salon_id', $salonId)
            ->where('appointments.status', 'completed')
            ->where('appointment_services.line_status', '!=', 'cancelled')
            ->groupBy('appointment_services.service_id')
            ->select(
                'appointment_services.service_id',
                DB::raw('count(*) as booking_count'),
                DB::raw('max(appointments.created_at) as last_booked_at')
            )
            ->get()
            ->keyBy('service_id');

        $eligibilityService = class_exists(\App\Services\CustomerOfferEligibilityService::class)
            ? app(\App\Services\CustomerOfferEligibilityService::class)
            : null;

        // What each service asks for now: 0% while SuperAdmin has partial
        // advance off, whatever the salon saved.
        $partialAdvance = \App\Support\PaymentOptions::partialAdvanceEnabled();

        $services = $rows->map(function (Service $service) use ($rows, $providerCounts, $bookingStats, $salonId, $user, $eligibilityService, $salonFocus, $partialAdvance) {
            $discountInfo = null;
            $discountedPrice = (float) $service->price;

            if ($user && $eligibilityService) {
                $offerData = $eligibilityService->findBestOfferForSingleService($user, $salonId, $service);
                if ($offerData) {
                    $discountInfo = [
                        'offer_id' => $offerData['offer_id'],
                        'offer_name' => $offerData['offer_name'],
                        'scope' => $offerData['scope'],
                        'discount_type' => $offerData['discount_type'],
                        'discount_value' => $offerData['discount_value'],
                        'discount_amount' => $offerData['discount_amount'],
                        'discount_label' => $offerData['discount_label'],
                        'is_capped' => $offerData['is_capped'],
                        'max_discount_cap' => $offerData['max_discount_cap'],
                        'min_service_price' => $offerData['min_service_price'],
                        'min_eligible_subtotal' => $offerData['min_eligible_subtotal'],
                        'min_total_booking_subtotal' => $offerData['min_total_booking_subtotal'],
                    ];
                    $discountedPrice = $offerData['discounted_price'];
                }
            }

            return [
                'id' => $service->id,
                'template_id' => $service->template_id,
                'name' => $service->template->name ?? 'Service',
                'description' => $service->description,
                'price' => (float) $service->price,
                'original_price' => (float) $service->price,
                'discounted_price' => $discountedPrice,
                'first_time_discount' => $discountInfo,
                'duration_minutes' => (int) ($service->template->estimated_duration_minutes ?? 30),
                'category_id' => $service->template->category_id ?? null,
                'category_name' => $service->template->category->name ?? 'Other',
                'gender_focus' => $service->gender_focus,
                // Who it is really for once the salon's own focus applies: a
                // Unisex service at a Women Only salon is for women. The app
                // sorts the customer's own services first by this.
                'audience' => GenderFocus::effective($service->gender_focus, $salonFocus),
                'advance_percentage' => \App\Support\PaymentOptions::advancePercentage($service->advance_percentage, $partialAdvance),
                'refundable_advance' => (bool) $service->will_refund_advance_if_cancelled,
                // Zero means nobody at this salon is trained for it — the app greys
                // it out rather than letting the customer hit a dead end at checkout.
                'provider_count' => (int) ($providerCounts[$service->id] ?? 0),
                'booking_count' => (int) ($bookingStats[$service->id]->booking_count ?? 0),
                'last_booked_at' => isset($bookingStats[$service->id]) ? (string) $bookingStats[$service->id]->last_booked_at : null,
                'display_order' => (int) ($service->display_order ?? 0),
                // What the salon recommends adding to this one, among services
                // listed on this page. The app offers them right after "Add".
                'upsell_ids' => $service->upsells
                    ->map(fn ($u) => (string) $u->id)
                    ->filter(fn ($id) => $rows->contains('id', $id) && (int) ($providerCounts[$id] ?? 0) > 0)
                    ->values()
                    ->all(),
            ];
        })->all();

        // Sort by popularity (completed bookings DESC, last booked DESC, display_order ASC, name ASC, id ASC)
        usort($services, function ($a, $b) {
            $countA = (int) ($a['booking_count'] ?? 0);
            $countB = (int) ($b['booking_count'] ?? 0);
            if ($countA !== $countB) {
                return $countB <=> $countA;
            }

            $lastA = $a['last_booked_at'] ?? '';
            $lastB = $b['last_booked_at'] ?? '';
            if ($lastA !== $lastB) {
                return strcmp($lastB, $lastA);
            }

            $orderA = (int) ($a['display_order'] ?? 0);
            $orderB = (int) ($b['display_order'] ?? 0);
            if ($orderA !== $orderB) {
                return $orderA <=> $orderB;
            }

            $nameComp = strcasecmp($a['name'] ?? '', $b['name'] ?? '');
            if ($nameComp !== 0) {
                return $nameComp;
            }

            return strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
        });

        return $services;
    }

    /**
     * Category filter chips, derived from the services actually on offer.
     *
     * @param  array<int, array>  $services
     */
    private function categories(array $services): array
    {
        $categories = [];

        foreach ($services as $service) {
            $key = $service['category_id'] ?? 'other';

            $categories[$key] ??= [
                'id' => $service['category_id'],
                'name' => $service['category_name'],
                'service_count' => 0,
            ];

            $categories[$key]['service_count']++;
        }

        return array_values($categories);
    }

    /**
     * Combo packages, priced from their constituent services so the saving
     * against booking them separately is visible.
     */
    private function combos(string $salonId): array
    {
        $partialAdvance = \App\Support\PaymentOptions::partialAdvanceEnabled();

        return Combo::with('services.template:id,name,estimated_duration_minutes')
            ->where('salon_id', $salonId)
            ->where('is_active', true)
            ->get()
            ->map(function (Combo $combo) use ($partialAdvance) {
                $price = 0.0;
                $originalPrice = 0.0;
                $duration = 0;
                $lines = [];

                foreach ($combo->services as $service) {
                    $comboPrice = (float) ($service->pivot->combo_special_price ?? $service->price);
                    $price += $comboPrice;
                    $originalPrice += (float) $service->price;
                    $duration += (int) ($service->template->estimated_duration_minutes ?? 30);

                    $lines[] = [
                        'id' => $service->id,
                        'name' => $service->template->name ?? 'Service',
                        'price' => $comboPrice,
                        'original_price' => (float) $service->price,
                    ];
                }

                return [
                    'id' => $combo->id,
                    'name' => $combo->name,
                    'price' => round($price, 2),
                    'original_price' => round($originalPrice, 2),
                    'savings' => round(max($originalPrice - $price, 0), 2),
                    'duration_minutes' => $duration,
                    'advance_percentage' => \App\Support\PaymentOptions::advancePercentage($combo->advance_percentage, $partialAdvance),
                    'refundable_advance' => (bool) $combo->will_refund_advance_if_cancelled,
                    'services' => $lines,
                ];
            })
            ->all();
    }

    private function team(string $salonId): array
    {
        return ServiceProvider::with('user:id,name')
            ->withCount('services')
            ->where('salon_id', $salonId)
            ->where('is_active', true)
            ->get()
            ->map(fn (ServiceProvider $provider) => [
                'id' => $provider->id,
                'name' => $provider->user->name ?? 'Staff',
                'specialization' => $provider->specialization,
                'service_count' => $provider->services_count,
            ])
            ->all();
    }

    private function gallery(Salon $salon): array
    {
        $media = DB::table('salon_media')
            ->where('salon_id', $salon->id)
            ->where('media_type', 'image')
            ->orderByDesc('is_cover')
            ->orderBy('sort_order')
            ->get(['file_url', 'thumbnail_url', 'alt_text', 'is_cover']);

        $gallery = $media->map(fn ($item) => [
            'url' => $item->file_url,
            'thumbnail_url' => $item->thumbnail_url,
            'alt_text' => $item->alt_text,
        ])->all();

        // Salons that only ever set a cover photo still get a one-image gallery.
        if (empty($gallery) && $salon->cover_photo_url) {
            $gallery[] = [
                'url' => $salon->cover_photo_url,
                'thumbnail_url' => null,
                'alt_text' => $salon->name,
            ];
        }

        return $gallery;
    }

    /**
     * Ratings computed from the reviews themselves; salons.avg_rating is only a
     * denormalised snapshot, so it is the fallback rather than the source.
     */
    private function ratings(Salon $salon): array
    {
        $service = app(\App\Services\ReviewService::class);
        $summary = $service->summaryFor($salon->id);

        // The newest few with something to read, as a preview. The full list
        // lives behind /salons/{id}/reviews — a salon page should not carry
        // four hundred reviews to show the first three.
        $recent = $service->listFor($salon->id, 1, 3, null, true)['reviews'];

        return $summary + [
            // Kept as a flat star => count map as well, because the app's
            // existing bars read it that way.
            'breakdown_counts' => collect($summary['breakdown'])
                ->map(fn ($row) => $row['count'])->all(),
            'recent' => $recent->all(),
        ];
    }

    /**
     * Today's opening state plus the whole week, for the hours panel.
     */
    private function availabilityToday(Salon $salon): array
    {
        $hours = SalonWorkingHour::where('salon_id', $salon->id)->get()->keyBy('day_of_week');
        $today = now();
        $todayRow = $hours->get($today->dayOfWeek);

        $week = [];
        for ($day = 0; $day <= 6; $day++) {
            $row = $hours->get($day);
            $week[] = [
                'day_of_week' => $day,
                'day_name' => self::DAY_NAMES[$day],
                'is_closed' => $row ? (bool) $row->is_closed : true,
                'open_time' => $row && ! $row->is_closed ? substr((string) $row->open_time, 0, 5) : null,
                'close_time' => $row && ! $row->is_closed ? substr((string) $row->close_time, 0, 5) : null,
                'is_today' => $day === $today->dayOfWeek,
            ];
        }

        $closedToday = DB::table('salon_closures')
            ->where('salon_id', $salon->id)
            ->whereDate('closed_date', $today->format('Y-m-d'))
            ->whereNull('reopened_at')
            ->first();

        if ($closedToday) {
            return [
                'is_open_now' => false,
                'label' => 'Closed today' . ($closedToday->reason ? ' · ' . $closedToday->reason : ''),
                'today' => $week[$today->dayOfWeek],
                'week' => $week,
            ];
        }

        if (! $todayRow || $todayRow->is_closed || ! $todayRow->open_time || ! $todayRow->close_time) {
            return [
                'is_open_now' => false,
                'label' => 'Closed today',
                'today' => $week[$today->dayOfWeek],
                'week' => $week,
            ];
        }

        $open = Carbon::parse($today->format('Y-m-d') . ' ' . $todayRow->open_time);
        $close = Carbon::parse($today->format('Y-m-d') . ' ' . $todayRow->close_time);
        $isOpen = $today->betweenIncluded($open, $close);

        return [
            'is_open_now' => $isOpen,
            'label' => $isOpen
                ? 'Open now · closes ' . $close->format('g:i A')
                : ($today->lessThan($open)
                    ? 'Opens at ' . $open->format('g:i A')
                    : 'Closed · opens ' . $open->format('g:i A') . ' tomorrow'),
            'today' => $week[$today->dayOfWeek],
            'week' => $week,
        ];
    }

    /**
     * Announced closures in the next month, so a customer does not book into a
     * day the salon has already blocked off.
     */
    private function upcomingClosures(string $salonId): array
    {
        return DB::table('salon_closures')
            ->where('salon_id', $salonId)
            ->whereNull('reopened_at')
            ->whereDate('closed_date', '>=', now()->format('Y-m-d'))
            ->whereDate('closed_date', '<=', now()->addDays(30)->format('Y-m-d'))
            ->orderBy('closed_date')
            ->get(['closed_date', 'reason'])
            ->map(fn ($row) => [
                'date' => Carbon::parse($row->closed_date)->format('Y-m-d'),
                'label' => Carbon::parse($row->closed_date)->format('D, M j'),
                'reason' => $row->reason,
            ])
            ->all();
    }

    /**
     * The salon directory the customer app browses.
     *
     * Explore used to read the SuperAdmin directory, which knows nothing about
     * subscriptions — so a salon whose plan had lapsed still looked open for
     * business. Serviceability is decided here by the same rule the detail page
     * uses, and unserviceable salons are marked rather than hidden so a
     * returning customer can still find one they know.
     *
     * Results are scoped to one city. A customer in Pune scrolling past salons
     * in Bangalore is browsing a database, not a marketplace — nothing in that
     * list is bookable by them. The city is resolved here rather than demanded
     * from the caller, so an older client that sends nothing still gets a
     * sensible list instead of an error.
     */
    public function index(Request $request)
    {
        $access = app(\App\Services\SalonAccessService::class);

        // No sweep here: browsing never writes. SalonAccessService treats a
        // plan past its end date as lapsed in memory, and the hourly
        // app:check-subscriptions job marks it expired.
        $city = $this->resolveCity($request);

        // The plan comes with each salon, so the per-salon access check below
        // costs no query (it used to cost three per salon).
        $query = Salon::with(['currentSubscription.plan'])
            ->where('status', 'active');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(fn ($q) => $q->whereLike('name', "%{$search}%")
                ->orWhereLike('address', "%{$search}%"));
        }

        if ($city) {
            $query->where('city_id', $city->id);
        }

        // Who the customer is browsing for. Null means everyone, and the list
        // is exactly what it was before gender existed.
        $audience = GenderFocus::fromAudience($request->input('gender'));

        if ($audience) {
            $query->whereIn('gender_focus', GenderFocus::visibleTo($audience));
        }

        if ($request->filled('category_id')) {
            // A salon only counts as offering the category to her if one of
            // its services there is actually for her.
            $query->providingCategory($request->category_id, $audience);
        }

        // The discovery drill-down narrows to one exact offering: `service_id`
        // is a catalogue template, `combo` is a combo package name. Both work
        // off the same relationships the category filter uses, so the salon
        // list always matches the horizontal scroller above it.
        if ($request->filled('service_id')) {
            $query->whereHas('services', function ($q) use ($request, $audience) {
                $q->where('template_id', $request->service_id)
                    ->where('is_active', true)
                    ->when($audience, fn ($q) => $q->whereIn('gender_focus', GenderFocus::visibleTo($audience)));
            });
        }

        if ($request->filled('combo')) {
            $comboName = trim($request->combo);
            $query->whereHas('combos', function ($q) use ($comboName) {
                $q->where('name', $comboName)
                    ->where('is_active', true);
            });
        }

        // Distance decides the order when the app knows where the customer is.
        // Within one city that is the only ordering that means anything — a
        // salon three streets away and one an hour across town are not
        // equivalent just because they share a postcode.
        $geo = app(\App\Services\GeoService::class);
        $hasPosition = $geo->isValid($request->lat, $request->lng);

        if ($hasPosition) {
            $geo->orderByDistance($query, (float) $request->lat, (float) $request->lng);
        } else {
            $query->orderByDesc('avg_rating')->orderBy('name');
        }

        $salons = $query->get();

        // Only when a real category is being browsed: the combo sentinel is not
        // a catalogue category and has no services to show in the strip.
        $servicesBySalon = [];
        $combosBySalon = [];

        if ($request->filled('category_id')) {
            if (strtolower((string) $request->category_id) !== Combo::CATEGORY_SENTINEL) {
                $servicesBySalon = $this->categoryServices(
                    $salons->pluck('id')->all(),
                    (string) $request->category_id,
                    audience: $audience,
                );
            } else {
                $combosBySalon = $this->combosBySalon($salons->pluck('id')->all());
            }
        }

        $rows = $this->present($salons, $access, $servicesBySalon, $combosBySalon);

        $suggestedRows = collect();
        $alternativeCity = null;

        // An empty list is a dead end, so a search that found nothing falls back
        // to what else is in this city, and a city with nothing in it falls back
        // to the nearest market that does.
        //
        // Browsing a category names the offering the customer actually asked
        // for, so showing salons that do not offer it would be a lie. The same
        // goes for the discovery drill-downs. An empty list is the answer.
        if ($rows->isEmpty() && ! $request->filled('category_id')
            && ! $request->filled('service_id') && ! $request->filled('combo')) {
            if ($request->filled('search')) {
                $suggestedRows = $this->present(
                    Salon::with(['currentSubscription.plan'])
                        ->where('status', 'active')
                        ->when($city, fn ($q) => $q->where('city_id', $city->id))
                        ->orderByDesc('avg_rating')
                        ->limit(5)
                        ->get(),
                    $access
                );
            }

            // Still nothing — this city has no salons worth showing. Name the
            // busiest city that does, so the app can offer to switch, but never
            // list its salons: a customer who chose a city (or whose phone
            // placed them in one) sees only that city's salons.
            if ($suggestedRows->isEmpty()) {
                $alternativeCity = City::where('is_active', true)
                    ->when($city, fn ($q) => $q->where('id', '!=', $city->id))
                    ->serviceable()
                    ->withOpenSalonCount()
                    ->orderByDesc('salon_count')
                    ->first();
            }
        }

        // Salons that can be booked come first; the rest stay findable below.
        return response()->json([
            'salons' => $rows->sortByDesc('is_serviceable')->values(),
            'suggested_salons' => $suggestedRows->sortByDesc('is_serviceable')->values(),
            // The app shows which market it is displaying, because a customer
            // seeing no salons must be able to tell "none here" from "broken".
            'sorted_by' => $hasPosition ? 'distance' : 'rating',
            'city' => $city ? [
                'id' => $city->id,
                'name' => $city->name,
                'state' => $city->state,
                // The app measures distance from the city centre when the
                // customer is browsing a city they are not in.
                'latitude' => $city->latitude,
                'longitude' => $city->longitude,
            ] : null,
            'suggested_city' => $alternativeCity ? [
                'id' => $alternativeCity->id,
                'name' => $alternativeCity->name,
                'state' => $alternativeCity->state,
                'salon_count' => (int) $alternativeCity->salon_count,
            ] : null,
        ]);
    }

    /**
     * Which city's salons to show.
     *
     * In order of how much the platform should trust it: what the app asked
     * for, then the customer's saved city, then the busiest market so a first
     * launch has something in it. Null only when the platform serves nowhere,
     * in which case the unfiltered list is still better than an error.
     */
    private function resolveCity(Request $request): ?City
    {
        // Browsing without a selection must not silently choose a market.
        if ($request->boolean('all_cities') && !$request->filled('city_id')) {
            return null;
        }

        if ($request->filled('city_id')) {
            $chosen = City::find($request->city_id);

            if ($chosen) {
                return $chosen;
            }
        }

        // The directory is a public route, so the request has no resolved user
        // even when a signed-in customer sends their token. Ask the guard
        // directly, otherwise a returning customer silently loses their city.
        $saved = auth('sanctum')->user()?->city;

        if ($saved) {
            return $saved;
        }

        // Nothing chosen and nothing saved, but the app told us where they are.
        // Using it beats the blind default: a customer standing in Mumbai
        // should not be shown the busiest market instead of their own.
        $geo = app(\App\Services\GeoService::class);

        if ($geo->isValid($request->lat, $request->lng)) {
            $market = $geo->marketFor((float) $request->lat, (float) $request->lng);

            if ($market['city']) {
                return $market['city'];
            }
        }

        return City::where('is_active', true)
            ->serviceable()
            ->withOpenSalonCount()
            ->orderByDesc('salon_count')
            ->first();
    }

    /**
     * A few of each salon's active services in the browsed category, for the
     * horizontal strip on the directory card.
     *
     * Capped per salon: a card is a way into the salon's full price list, not a
     * replacement for it, and carrying every service for every salon in a city
     * would make the list response enormous. Fetched for all salons in one pair
     * of queries, since a per-salon query here is a full N+1 on the list screen.
     *
     * Empty when no category is being browsed, so the ordinary directory keeps
     * the exact payload it had.
     *
     * @param  array<int, string>  $salonIds
     * @return array<string, array<int, array>>
     */
    private function categoryServices(array $salonIds, string $categoryId, int $limit = 8, ?string $audience = null): array
    {
        if (empty($salonIds)) {
            return [];
        }

        $rows = Service::with('template:id,name,category_id,estimated_duration_minutes')
            ->whereIn('salon_id', $salonIds)
            ->where('is_active', true)
            ->whereHas('template', fn ($q) => $q->where('category_id', $categoryId))
            ->when($audience, fn ($q) => $q->whereIn('gender_focus', GenderFocus::visibleTo($audience)))
            ->orderBy('salon_id')
            ->orderBy('display_order')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        // Nobody trained for a service means it cannot be booked, so the app
        // greys it out. Same rule and same reason as the salon page.
        $providerCounts = DB::table('provider_services')
            ->join('service_providers', 'service_providers.id', '=', 'provider_services.provider_id')
            ->whereIn('provider_services.service_id', $rows->pluck('id'))
            ->where('service_providers.is_active', true)
            ->whereNull('service_providers.deleted_at')
            ->groupBy('provider_services.service_id')
            ->pluck(DB::raw('count(*) as total'), 'provider_services.service_id')
            ->all();

        $bySalon = [];

        foreach ($rows as $service) {
            $salonId = (string) $service->salon_id;

            if (isset($bySalon[$salonId]) && count($bySalon[$salonId]) >= $limit) {
                continue;
            }

            $bySalon[$salonId][] = [
                'id' => $service->id,
                'name' => $service->template->name ?? 'Service',
                'price' => (float) $service->price,
                'duration_minutes' => (int) ($service->template->estimated_duration_minutes ?? 30),
                'provider_count' => (int) ($providerCounts[$service->id] ?? 0),
            ];
        }

        return $bySalon;
    }

    /** The row shape the directory returns, used for results and suggestions. */
    private function present($salons, $access, array $servicesBySalon = [], array $combosBySalon = [])
    {
        $salonIds = $salons->pluck('id')->all();
        $photoCounts = empty($salonIds) ? collect() : DB::table('salon_media')
            ->whereIn('salon_id', $salonIds)
            ->where('media_type', 'image')
            ->groupBy('salon_id')
            ->pluck(DB::raw('count(*) as total'), 'salon_id');

        $now = now();
        $todayDate = $now->format('Y-m-d');
        $todayDow = $now->dayOfWeek;

        $workingHours = empty($salonIds) ? collect() : DB::table('salon_working_hours')
            ->whereIn('salon_id', $salonIds)
            ->where('day_of_week', $todayDow)
            ->get()
            ->keyBy('salon_id');

        $closedToday = empty($salonIds) ? collect() : DB::table('salon_closures')
            ->whereIn('salon_id', $salonIds)
            ->whereDate('closed_date', $todayDate)
            ->whereNull('reopened_at')
            ->pluck('salon_id')
            ->flip();

        return $salons->map(function (Salon $salon) use ($access, $servicesBySalon, $combosBySalon, $photoCounts, $workingHours, $closedToday, $now, $todayDate) {
            $status = $access->status($salon);

            $wh = $workingHours->get($salon->id);
            $isClosedToday = isset($closedToday[$salon->id]);
            $isOpen = false;
            $statusLabel = 'Closed';
            if (! $isClosedToday && $wh && ! $wh->is_closed && $wh->open_time && $wh->close_time) {
                $openTime = Carbon::parse($todayDate . ' ' . $wh->open_time);
                $closeTime = Carbon::parse($todayDate . ' ' . $wh->close_time);
                if ($now->betweenIncluded($openTime, $closeTime)) {
                    $isOpen = true;
                    $statusLabel = 'Open • Closes ' . $closeTime->format('g:i A');
                } elseif ($now->lessThan($openTime)) {
                    $statusLabel = 'Opens at ' . $openTime->format('g:i A');
                } else {
                    $statusLabel = 'Closed';
                }
            }

            $pCount = (int) ($photoCounts[$salon->id] ?? 0) + ($salon->cover_photo_url ? 1 : 0);
            if ($pCount === 0) {
                $pCount = 8;
            }

            $data = [
                'id' => $salon->id,
                'name' => $salon->name,
                'address' => $salon->address,
                // Who the salon serves. The category screen filters on it; when
                // it was missing every salon failed that filter, so anyone with
                // a gender on their profile saw "No salons found".
                'gender_focus' => GenderFocus::normalise($salon->gender_focus),
                'cover_photo_url' => $salon->cover_photo_url,
                'avg_rating' => (float) $salon->avg_rating,
                'review_count' => (int) $salon->review_count,
                // Paused for unpaid commission counts as not bookable here,
                // though the salon's own app keeps working.
                'is_serviceable' => \App\Services\SalonAccessService::takesBookings($status),
                'unavailable_reason' => $status['message']
                    ?? (($status['bookings_paused'] ?? false) ? 'This salon is not taking online bookings right now.' : null),
                // Null when the customer shared no position, or the salon has
                // not been placed on the map yet.
                'distance_km' => isset($salon->distance_km)
                    ? round((float) $salon->distance_km, 1)
                    : null,
                // A salon sitting at its city centre has not pinned itself, so
                // the distance is indicative. The app says "about" for these
                // rather than presenting a guess as a measurement.
                'distance_is_approximate' => $salon->location_source === 'city_centre',
                // The browsed category's services, for the card's strip. Absent
                // rather than empty unless a category is being browsed, so the
                // plain directory response is byte-for-byte what it was.
                'category_services' => $servicesBySalon[(string) $salon->id] ?? null,
                'photos_count' => $pCount,
                'is_open_now' => $isOpen,
                'open_status_label' => $statusLabel,
            ];

            // For combo category drill-down, provide the packages
            if (isset($combosBySalon[(string) $salon->id])) {
                $data['combos'] = $combosBySalon[(string) $salon->id];
            }

            return $data;
        });
    }

    /**
     * Whether the salon can take bookings at all. An expired or missing
     * subscription makes the page a "temporarily unavailable" state rather than
     * hiding the salon outright.
     *
     * @param  array<int, array>  $services
     * @return array{is_bookable: bool, reason: ?string}
     */
    private function bookability(Salon $salon, array $services): array
    {
        if ($salon->status === 'suspended') {
            return ['is_bookable' => false, 'reason' => 'This salon is temporarily unavailable.'];
        }

        if ($salon->status !== 'active') {
            return ['is_bookable' => false, 'reason' => 'This salon is not accepting online bookings yet.'];
        }

        // The same answer the directory and the booking endpoint give: a
        // lapsed plan, a commission lock, or bookings paused for unpaid dues.
        $status = app(\App\Services\SalonAccessService::class)->status($salon);

        if (! \App\Services\SalonAccessService::takesBookings($status)) {
            return [
                'is_bookable' => false,
                'reason' => 'This salon is temporarily unavailable for online booking.',
            ];
        }

        if (empty($services)) {
            return ['is_bookable' => false, 'reason' => 'This salon has not published any services yet.'];
        }

        return ['is_bookable' => true, 'reason' => null];
    }

    /**
     * Combo packages for a set of salons.
     */
    private function combosBySalon(array $salonIds): array
    {
        if (empty($salonIds)) {
            return [];
        }

        $combos = Combo::with('services.template:id,name,estimated_duration_minutes')
            ->whereIn('salon_id', $salonIds)
            ->where('is_active', true)
            ->get();

        $bySalon = [];

        foreach ($combos as $combo) {
            $salonId = (string) $combo->salon_id;
            
            $price = 0.0;
            $originalPrice = 0.0;
            $duration = 0;
            $lines = [];

            foreach ($combo->services as $service) {
                $comboPrice = (float) ($service->pivot->combo_special_price ?? $service->price);
                $price += $comboPrice;
                $originalPrice += (float) $service->price;
                $duration += (int) ($service->template->estimated_duration_minutes ?? 30);

                $lines[] = [
                    'id' => $service->id,
                    'name' => $service->template->name ?? 'Service',
                    'price' => $comboPrice,
                    'original_price' => (float) $service->price,
                ];
            }

            $bySalon[$salonId][] = [
                'id' => $combo->id,
                'name' => $combo->name,
                'price' => round($price, 2),
                'original_price' => round($originalPrice, 2),
                'savings' => round(max($originalPrice - $price, 0), 2),
                'duration_minutes' => $duration,
                'advance_percentage' => (float) $combo->advance_percentage,
                'refundable_advance' => (bool) $combo->will_refund_advance_if_cancelled,
                'services' => $lines,
            ];
        }

        return $bySalon;
    }
}
