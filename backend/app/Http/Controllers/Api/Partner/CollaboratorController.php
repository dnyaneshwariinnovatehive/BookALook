<?php

namespace App\Http\Controllers\Api\Partner;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\PlatformPolicySetting;
use App\Models\Salon;
use App\Models\SalonEnquiry;
use App\Models\SalonSubscription;
use App\Models\ServiceCategory;
use App\Services\SalonAccessService;
use App\Services\SalonOnboardingService;
use App\Support\Notifications\NotificationType;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * What a collaborator does in the partner app.
 *
 * A collaborator has no salon of their own, so none of this sits behind the
 * salon.active gate. They work one assignment at a time: SuperAdmin hands them
 * an enquiry, they go and build the salon's profile on site, and they submit it
 * for approval. They cannot invent a salon that nobody enquired about — the
 * assignment is the only way in.
 */
class CollaboratorController extends Controller
{
    public function __construct(
        private SalonOnboardingService $onboarding,
        private SalonAccessService $access,
    ) {
    }

    /**
     * Enquiries assigned to the authenticated collaborator and still waiting to
     * be onboarded.
     */
    public function getAssignedEnquiries(Request $request)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $enquiries = SalonEnquiry::with(['cityRecord:id,name', 'subArea:id,name', 'salon:id,name,status,rejection_reason,correction_notes,enquiry_id,latitude,longitude'])
            ->where('assigned_collaborator_id', $user->id)
            ->where('status', 'assigned')
            ->where(function ($q) {
                // Only enquiries whose onboarding has NOT been completed.
                // If a salon is active or pending approval, onboarding has already been submitted/completed.
                $q->whereDoesntHave('salon')
                  ->orWhereHas('salon', function ($sq) {
                      $sq->whereIn('status', ['rejected', 'needs_correction']);
                  });
            })
            ->orderBy('assigned_at', 'desc')
            ->get()
            ->map(function (SalonEnquiry $enquiry) {
                // A rejected or correction-requested salon puts its enquiry back on this list.
                // The app needs to tell that apart from a fresh assignment.
                $needsCorrection = $enquiry->salon && in_array($enquiry->salon->status, ['rejected', 'needs_correction'], true);
                $reason = $needsCorrection ? ($enquiry->salon->correction_notes ?: $enquiry->salon->rejection_reason) : null;

                return [
                    'id' => $enquiry->id,
                    'salon_name' => $enquiry->salon_name,
                    'owner_name' => $enquiry->owner_name,
                    'phone' => $enquiry->phone,
                    'city' => $enquiry->cityRecord?->name ?? ($enquiry->getAttribute('city') ?: ''),
                    // Where to go: the address from the website form, and the
                    // salon's pin once one exists. Feeds the Directions button.
                    'address' => collect([$enquiry->street_address, $enquiry->subArea?->name, $enquiry->pincode])
                        ->filter(fn ($part) => filled($part))->implode(', ') ?: null,
                    'latitude' => $enquiry->salon?->latitude === null ? null : (float) $enquiry->salon->latitude,
                    'longitude' => $enquiry->salon?->longitude === null ? null : (float) $enquiry->salon->longitude,
                    'message' => $enquiry->message,
                    // What the owner gave on the website, masked, so the
                    // collaborator knows not to ask again.
                    'bank_details' => app(\App\Services\BankDetailsService::class)->present($enquiry),
                    'assigned_at' => $enquiry->assigned_at,
                    'needs_correction' => $needsCorrection,
                    'rejection_reason' => $reason,
                    'salon_id' => $enquiry->salon?->id,
                    'salon_status' => $enquiry->salon?->status,
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $enquiries,
        ]);
    }

    /**
     * Salons SuperAdmin handed this collaborator straight from the directory.
     *
     * A salon that registered itself from the partner app never produced an
     * enquiry, so it cannot arrive as an onboarding task — it already exists and
     * has an owner. SuperAdmin assigns one anyway to give it a human: somebody
     * to chase a lapsed plan, finish a half-built menu, or answer the owner's
     * questions. Without this endpoint that assignment was invisible to the very
     * person it named.
     *
     * Deliberately separate from the enquiry list, because the two need
     * different things doing: one is "go build this", the other is "look after
     * this".
     */
    public function assignedSalons(Request $request)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $this->access->expireStale();

        $salons = Salon::with(['city:id,name', 'admin:id,name,phone', 'currentSubscription.plan:id,name'])
            ->withCount(['services' => fn ($q) => $q->where('is_active', true)])
            ->where('assigned_collaborator_id', $user->id)
            // Salons this collaborator onboarded themselves live under My
            // Salons; this list is only the ones handed over ready-made.
            ->where(function ($q) use ($user) {
                $q->whereNull('submitted_by')
                  ->orWhere('submitted_by', '!=', $user->id);
            })
            ->whereIn('status', ['active', 'approved', 'pending_approval', 'pending', 'suspended'])
            ->orderByDesc('updated_at')
            ->get()
            ->map(function (Salon $salon) {
                $subscription = $salon->currentSubscription;
                $daysLeft = $subscription
                    ? (int) Carbon::today()->diffInDays(Carbon::parse($subscription->end_date), false)
                    : null;
                $isApproved = in_array($salon->status, ['active', 'approved'], true) || $salon->approved_at !== null;

                return [
                    'id' => $salon->id,
                    'name' => $salon->name,
                    'status' => $salon->status,
                    'is_approved' => $isApproved,
                    'approved_at' => $salon->approved_at,
                    'cover_photo_url' => $salon->cover_photo_url,
                    'address' => $salon->address,
                    // For the Directions button next to Call.
                    'latitude' => $salon->latitude === null ? null : (float) $salon->latitude,
                    'longitude' => $salon->longitude === null ? null : (float) $salon->longitude,
                    'city' => $salon->city?->name,
                    'owner_name' => $salon->admin?->name,
                    'owner_phone' => $salon->admin?->phone,
                    'services_count' => $salon->services_count,
                    'plan_name' => $subscription?->plan?->name,
                    'days_left' => $daysLeft,
                    // No plan at all means the owner has never chosen one, which
                    // is the single most useful thing a collaborator can help
                    // with on a self-registered salon.
                    'needs_plan' => $subscription === null,
                    'registered_at' => $salon->created_at,
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $salons,
        ]);
    }

    /**
     * Everything this collaborator has submitted, with where it got to.
     *
     * A rejected salon is not a dead end — it comes back here with SuperAdmin's
     * reason and can be corrected and sent again, so the enquiry travels with
     * it.
     */
    public function onboardedSalons(Request $request)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $query = Salon::with([
            'city:id,name,state',
            'admin:id,name,phone',
            'enquiry',
            'currentSubscription.plan:id,name',
            // Left unconstrained: [Salon::latestSubscription] resolves through a
            // window function that orders by start_date, and a trimmed column
            // list would have to include it to stay valid.
            'latestSubscription.plan:id,name',
        ])
            ->withCount('services')
            ->where(function ($q) use ($user) {
                $q->where('submitted_by', $user->id)
                  ->orWhere('assigned_collaborator_id', $user->id)
                  ->orWhereHas('enquiry', function ($eq) use ($user) {
                      $eq->where('assigned_collaborator_id', $user->id);
                  });
            });

        if ($request->filled('status')) {
            $status = strtolower(trim($request->query('status')));
            if ($status === 'approved' || $status === 'active') {
                $query->where(function ($q) {
                    $q->whereIn('status', ['active', 'approved'])
                      ->orWhereNotNull('approved_at');
                })->whereNotIn('status', ['pending_approval', 'pending', 'rejected', 'needs_correction']);
            } elseif ($status === 'pending' || $status === 'pending_approval') {
                $query->whereIn('status', ['pending_approval', 'pending']);
            } elseif ($status === 'rejected' || $status === 'needs_correction') {
                $query->whereIn('status', ['rejected', 'needs_correction']);
            } else {
                $query->where('status', $status);
            }
        }

        $salons = $query->orderByDesc('created_at')
            ->get()
            ->map(function (Salon $salon) {
                $subscription = $salon->currentSubscription;
                $daysLeft = $subscription
                    ? (int) Carbon::today()->diffInDays(Carbon::parse($subscription->end_date), false)
                    : null;

                // A salon whose plan has run out still shows its last plan rather
                // than nothing at all. Reading an empty capsule as "never paid"
                // would send the collaborator after the wrong problem.
                $lapsed = $subscription === null && $salon->latestSubscription !== null;
                $isApproved = (in_array($salon->status, ['active', 'approved'], true) || $salon->approved_at !== null)
                    && ! in_array($salon->status, ['pending_approval', 'pending', 'rejected', 'needs_correction'], true);

                return [
                    'id' => $salon->id,
                    'name' => $salon->name,
                    'status' => $salon->status,
                    'is_approved' => $isApproved,
                    'approved_at' => $salon->approved_at,
                    'rejection_reason' => $salon->correction_notes ?: $salon->rejection_reason,
                    'correction_notes' => $salon->correction_notes,
                    'cover_photo_url' => $salon->cover_photo_url,
                    'address' => $salon->address,
                    // For the Directions button next to Call.
                    'latitude' => $salon->latitude === null ? null : (float) $salon->latitude,
                    'longitude' => $salon->longitude === null ? null : (float) $salon->longitude,
                    'city' => $salon->city?->name,
                    'services_count' => $salon->services_count,
                    'owner_name' => $salon->admin?->name,
                    'owner_phone' => $salon->admin?->phone,
                    'submitted_at' => $salon->created_at,
                    'enquiry_id' => $salon->enquiry_id,
                    'services_priced' => $salon->services_count > 0,
                    'plan_name' => $subscription?->plan?->name
                        ?? $salon->latestSubscription?->plan?->name,
                    'days_left' => $daysLeft,
                    // The date itself as well as the countdown, so a collaborator
                    // reading a card in week two can say when it ends without
                    // having to do the arithmetic.
                    'renews_on' => $subscription?->end_date,
                    'lapsed' => $lapsed,
                    // Waiting on its owner to pick a first plan is onboarding,
                    // not a lapse, and the welcome screen already handles it.
                    'needs_plan' => $subscription === null && ! $lapsed,
                    // Editable right up to approval, and never again after it. Once
                    // a salon is live it belongs to its owner.
                    'can_edit' => in_array($salon->status, ['pending_approval', 'pending', 'rejected', 'needs_correction'], true),
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $salons,
        ]);
    }

    /**
     * Salons associated with this collaborator that have been explicitly approved by SuperAdmin.
     */
    public function approvedSalons(Request $request)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $salons = Salon::with([
            'city:id,name,state',
            'admin:id,name,phone',
            'enquiry',
            'currentSubscription.plan:id,name',
            'latestSubscription.plan:id,name',
        ])
            ->withCount('services')
            ->where(function ($q) use ($user) {
                $q->where('submitted_by', $user->id)
                  ->orWhere('assigned_collaborator_id', $user->id)
                  ->orWhereHas('enquiry', function ($eq) use ($user) {
                      $eq->where('assigned_collaborator_id', $user->id);
                  });
            })
            ->where(function ($q) {
                $q->whereIn('status', ['active', 'approved'])
                  ->orWhereNotNull('approved_at');
            })
            ->whereNotIn('status', ['pending_approval', 'pending', 'rejected', 'needs_correction'])
            ->orderByDesc('approved_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(function (Salon $salon) {
                $subscription = $salon->currentSubscription;
                $daysLeft = $subscription
                    ? (int) Carbon::today()->diffInDays(Carbon::parse($subscription->end_date), false)
                    : null;
                $lapsed = $subscription === null && $salon->latestSubscription !== null;

                return [
                    'id' => $salon->id,
                    'name' => $salon->name,
                    'status' => $salon->status,
                    'is_approved' => true,
                    'approved_at' => $salon->approved_at,
                    'cover_photo_url' => $salon->cover_photo_url,
                    'address' => $salon->address,
                    // For the Directions button next to Call.
                    'latitude' => $salon->latitude === null ? null : (float) $salon->latitude,
                    'longitude' => $salon->longitude === null ? null : (float) $salon->longitude,
                    'city' => $salon->city?->name,
                    'services_count' => $salon->services_count,
                    'owner_name' => $salon->admin?->name,
                    'owner_phone' => $salon->admin?->phone,
                    'submitted_at' => $salon->created_at,
                    'enquiry_id' => $salon->enquiry_id,
                    'services_priced' => $salon->services_count > 0,
                    'plan_name' => $subscription?->plan?->name
                        ?? $salon->latestSubscription?->plan?->name,
                    'days_left' => $daysLeft,
                    'renews_on' => $subscription?->end_date,
                    'lapsed' => $lapsed,
                    'needs_plan' => $subscription === null && ! $lapsed,
                    'can_edit' => false,
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $salons,
        ]);
    }

    /**
     * The collaborator's own record, plus the tally of what they have done.
     *
     * The numbers belong here rather than on a separate stats call because the
     * profile screen is the one place a collaborator sees their whole
     * contribution at once, and it should not need three round trips to draw.
     */
    public function profile(Request $request)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $byStatus = Salon::where(function ($q) use ($user) {
            $q->where('submitted_by', $user->id)
              ->orWhere('assigned_collaborator_id', $user->id)
              ->orWhereHas('enquiry', function ($eq) use ($user) {
                  $eq->where('assigned_collaborator_id', $user->id);
              });
        })
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $approvedCount = (int) (($byStatus['active'] ?? 0) + ($byStatus['approved'] ?? 0));
        $pendingCount = (int) (($byStatus['pending_approval'] ?? 0) + ($byStatus['pending'] ?? 0));
        $rejectedCount = (int) (($byStatus['rejected'] ?? 0) + ($byStatus['needs_correction'] ?? 0));

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                // The login identity. Shown, never editable from here — changing
                // it would lock them out of their own OTP.
                'phone' => $user->phone,
                'email' => $user->email,
                'gender' => $user->gender,
                'date_of_birth' => $user->date_of_birth?->toDateString(),
                'address' => $user->address,
                'pincode' => $user->pincode,
                'joined_at' => $user->created_at,
                'stats' => [
                    'assigned' => SalonEnquiry::where('assigned_collaborator_id', $user->id)
                        ->where('status', 'assigned')->count(),
                    'submitted' => (int) $byStatus->sum(),
                    'approved' => $approvedCount,
                    'pending' => $pendingCount,
                    'rejected' => $rejectedCount,
                ],
            ],
        ]);
    }

    /**
     * Update the collaborator's own contact details.
     *
     * Phone is deliberately absent: it is how they sign in, so changing it here
     * would be a way to lock yourself out of the app from inside the app.
     */
    public function updateProfile(Request $request)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $data = $request->validate([
            'name' => 'required|string|max:150',
            'email' => ['nullable', 'email', 'max:150', \App\Models\User::uniqueOn(\App\Models\User::ACCOUNT_PARTNER, 'email', $user->id)],
            'gender' => 'nullable|in:male,female,other,unspecified',
            'date_of_birth' => 'nullable|date|before:today',
            'address' => 'nullable|string|max:500',
            'pincode' => 'nullable|string|max:10',
        ]);

        $user->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Profile updated.',
        ]);
    }

    /**
     * Salons this collaborator onboarded whose plan is running out.
     *
     * A collaborator cannot renew anything — they are not the customer. What
     * they can do is ring the owner they already met, which is exactly the sort
     * of save that keeps a salon they set up from quietly going dark. So the
     * alert carries the owner's number and nothing resembling a pay button.
     *
     * Computed on read rather than trusted from the reminder job, so it is
     * never a day stale and never depends on the cron having run.
     */
    public function alerts(Request $request)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $warningDays = (int) PlatformPolicySetting::value('subscription_expiry_warning_days');
        $this->access->expireStale();

        // Every salon in this collaborator's care, however it got there — one
        // they onboarded, or one SuperAdmin handed them from the directory.
        $salons = Salon::with(['admin:id,name,phone', 'city:id,name'])
            ->where(function ($q) use ($user) {
                $q->where('submitted_by', $user->id)
                  ->orWhere('assigned_collaborator_id', $user->id);
            })
            ->where('status', 'active')
            ->get();

        $alerts = [];

        foreach ($salons as $salon) {
            $subscription = SalonSubscription::where('salon_id', $salon->id)
                ->where('status', 'active')
                ->latest('start_date')
                ->first();

            // Never subscribed at all is onboarding, not a lapse — that salon
            // is waiting on its owner to choose a first plan, which the welcome
            // screen already handles.
            $everSubscribed = $subscription
                || SalonSubscription::where('salon_id', $salon->id)->exists();

            if (! $everSubscribed) {
                continue;
            }

            if (! $subscription) {
                $alerts[] = $this->alert($salon, 'lapsed', null);
                continue;
            }

            $daysLeft = (int) Carbon::today()->diffInDays(Carbon::parse($subscription->end_date), false);

            if ($daysLeft <= $warningDays) {
                $alerts[] = $this->alert($salon, 'expiring', $daysLeft);
            }
        }

        // Worst first: a salon already offline needs the call before one that
        // has three days left.
        usort($alerts, fn ($a, $b) => ($a['days_left'] ?? -999) <=> ($b['days_left'] ?? -999));

        return response()->json([
            'success' => true,
            'warning_days' => $warningDays,
            'data' => $alerts,
        ]);
    }

    /** @return array<string, mixed> */
    private function alert(Salon $salon, string $severity, ?int $daysLeft): array
    {
        return [
            'salon_id' => $salon->id,
            'salon_name' => $salon->name,
            'city' => $salon->city?->name,
            'owner_name' => $salon->admin?->name,
            'owner_phone' => $salon->admin?->phone,
            'severity' => $severity,
            'days_left' => $daysLeft,
            'message' => match (true) {
                $severity === 'lapsed' => "{$salon->name} is offline — its plan has run out and customers cannot find it.",
                $daysLeft <= 0 => "{$salon->name}'s plan ends today.",
                $daysLeft === 1 => "{$salon->name}'s plan ends tomorrow.",
                default => "{$salon->name}'s plan ends in {$daysLeft} days.",
            },
        ];
    }

    /**
     * A salon SuperAdmin sent back, in the shape the onboarding form fills
     * itself from.
     *
     * Without this a rejection would mean retyping the entire visit to change
     * one line, which is the sort of thing that makes a collaborator stop
     * bothering. Photos are returned as URLs rather than files — the device
     * cannot edit what it no longer holds, so re-uploading is how they change.
     */
    public function submittedSalon(Request $request, string $salonId)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $salon = Salon::with(['admin:id,name,phone,email', 'workingHours', 'media', 'services.template.category'])
            ->where(function ($q) use ($user) {
                $q->where('submitted_by', $user->id)
                  ->orWhere('assigned_collaborator_id', $user->id);
            })
            ->find($salonId);

        if (! $salon) {
            return response()->json([
                'success' => false,
                'message' => 'You did not onboard this salon.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'salon_name' => $salon->name,
                'description' => $salon->description,
                'address' => $salon->address,
                'city_id' => $salon->city_id,
                'sub_area_id' => $salon->sub_area_id,
                'pincode' => $salon->pincode,
                'salon_phone' => $salon->phone_num,
                'gender_focus' => $salon->gender_focus,
                'latitude' => $salon->latitude === null ? null : (float) $salon->latitude,
                'longitude' => $salon->longitude === null ? null : (float) $salon->longitude,
                'owner_name' => $salon->admin?->name,
                'owner_phone' => $salon->admin?->phone,
                'owner_email' => $salon->admin?->email,
                'preferred_plan_id' => $salon->preferred_plan_id,
                'preferred_commercial_model' => $salon->preferred_commercial_model ?? 'subscription',
                'requested_commission_percentage' => $salon->requested_commission_percentage === null ? null : (float) $salon->requested_commission_percentage,
                'cover_photo_url' => $salon->cover_photo_url,
                // Masked: the account number is never sent back in full.
                'bank_details' => app(\App\Services\BankDetailsService::class)->present($salon),
                'status' => $salon->status,
                'rejection_reason' => $salon->rejection_reason,
                'correction_notes' => $salon->correction_notes,
                'working_hours' => $salon->workingHours->map(fn ($hour) => [
                    'day_of_week' => (int) $hour->day_of_week,
                    'is_closed' => (bool) $hour->is_closed,
                    'open_time' => $hour->open_time ? substr($hour->open_time, 0, 5) : null,
                    'close_time' => $hour->close_time ? substr($hour->close_time, 0, 5) : null,
                ])->values(),
                'services' => $salon->services->map(fn ($service) => [
                    'template_id' => $service->template_id,
                    'name' => $service->template->name ?? 'Service',
                    'category_name' => $service->template->category->name ?? '',
                    'duration_minutes' => (int) ($service->template->estimated_duration_minutes ?? 30),
                    'price' => (float) $service->price,
                    'description' => $service->description,
                ])->values(),
                'photo_urls' => $salon->media->pluck('file_url')->values(),
            ],
        ]);
    }

    /*
    |---------------------------------------------------------------------------
    | Notifications
    |---------------------------------------------------------------------------
    */

    /**
     * The types that count towards the bell's badge, and therefore the ones a
     * collaborator is expected to act on: a salon that needs a phone call, and a
     * call that landed. Everything else they are told can wait for the screen to
     * be opened deliberately.
     */
    private const IMPORTANT_NOTIFICATION_TYPES = [
        NotificationType::ASSIGNED_SALON_EXPIRING,
        NotificationType::ASSIGNED_SALON_RENEWED,
    ];

    /**
     * The collaborator's own notification inbox.
     *
     * Deliberately a different endpoint from the one that answers for a salon
     * owner. The owner has one salon and every notice they get is about it. A
     * collaborator's reach is deliberately wider — they can carry dozens of
     * salons — so an inbox that showed them everything addressed to their
     * account would be a different screen wearing the same name. A salon
     * reassigned away from them drops out of this list, which is the honest
     * answer: it is no longer theirs to act on.
     */
    public function notifications(Request $request)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $salonIds = Salon::where(function ($q) use ($user) {
            $q->where('submitted_by', $user->id)
              ->orWhere('assigned_collaborator_id', $user->id);
        })->pluck('id');

        $query = \App\Support\NotificationInbox::visible(
            Notification::with('salon:id,name')->where('user_id', $user->id)->where(fn ($q) => $q->whereIn('related_salon_id', $salonIds)->orWhere('type', 'partner_campaign'))
        );
        \App\Support\NotificationInbox::inPeriod($query, \App\Support\NotificationInbox::period($request));

        $notifications = $query
            ->orderByDesc('created_at')
            ->limit((int) $request->get('limit', 50))
            ->get();

        $scoped = \App\Support\NotificationInbox::visible(
            Notification::where('user_id', $user->id)->where(fn ($q) => $q->whereIn('related_salon_id', $salonIds)->orWhere('type', 'partner_campaign'))
        );

        return response()->json([
            'success' => true,
            'notifications' => $notifications->map(fn (Notification $n) => $this->notificationPayload($n))->values(),
            'unread_count' => (clone $scoped)->where('is_read', false)->count(),
            'important_count' => (clone $scoped)
                ->where('is_read', false)
                ->whereIn('type', self::IMPORTANT_NOTIFICATION_TYPES)
                ->count(),
        ]);
    }

    /**
     * Mark one read. Scoped by the same assigned-salon list as the list itself,
     * so a collaborator cannot read somebody else's notice by guessing its id.
     */
    public function markNotificationRead(Request $request, $id)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $salonIds = Salon::where(function ($q) use ($user) {
            $q->where('submitted_by', $user->id)
              ->orWhere('assigned_collaborator_id', $user->id);
        })->pluck('id');

        Notification::where('user_id', $user->id)
            ->where(fn ($q) => $q->whereIn('related_salon_id', $salonIds)->orWhere('type', 'partner_campaign'))
            ->whereKey($id)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json(['success' => true]);
    }

    /**
     * Delete one notice from this collaborator's inbox — scoped like the list,
     * so a guessed id from someone else's inbox deletes nothing.
     */
    public function deleteNotification(Request $request, $id)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $deleted = \App\Support\NotificationInbox::dismissOne($this->collaboratorInbox($user), (string) $id);

        return $deleted
            ? response()->json(['success' => true])
            : response()->json(['success' => false, 'message' => 'Notification not found.'], 404);
    }

    /** Delete several: given ids, everything in a period, or everything (`all`). */
    public function deleteNotifications(Request $request)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $deleted = \App\Support\NotificationInbox::dismiss($this->collaboratorInbox($user), $request);

        return response()->json(['success' => true, 'deleted' => $deleted]);
    }

    /** This collaborator's notifications about the salons that are theirs. */
    private function collaboratorInbox(\App\Models\User $user): \Illuminate\Database\Eloquent\Builder
    {
        $salonIds = Salon::where(function ($q) use ($user) {
            $q->where('submitted_by', $user->id)
              ->orWhere('assigned_collaborator_id', $user->id);
        })->pluck('id');

        return Notification::where('user_id', $user->id)->where(fn ($q) => $q->whereIn('related_salon_id', $salonIds)->orWhere('type', 'partner_campaign'));
    }

    /** Mark everything in this collaborator's inbox read, and nothing else. */
    public function markAllNotificationsRead(Request $request)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $salonIds = Salon::where(function ($q) use ($user) {
            $q->where('submitted_by', $user->id)
              ->orWhere('assigned_collaborator_id', $user->id);
        })->pluck('id');

        $updated = Notification::where('user_id', $user->id)
            ->where(fn ($q) => $q->whereIn('related_salon_id', $salonIds)->orWhere('type', 'partner_campaign'))
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json(['success' => true, 'updated' => $updated]);
    }

    /**
     * Flatten one row for the app.
     *
     * The interesting fields are lifted out of the JSON payload onto the top
     * level. The app needs them to draw the card and to decide whether to offer
     * the dialer, and making it reach into a `data` object whose shape depends
     * on the notification type is how a card ends up half-drawn.
     *
     * `days_left` is passed through as null rather than negative. A lapsed salon
     * has no days left to count down from, and the app shows a lapsed notice as
     * a different thing rather than as a very large negative number.
     *
     * @return array<string, mixed>
     */
    private function notificationPayload(Notification $notification): array
    {
        $data = is_array($notification->data) ? $notification->data : [];
        $daysLeft = isset($data['days_left']) ? (int) $data['days_left'] : null;

        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'title' => $notification->title,
            'message' => $notification->message,
            'action' => $data['action'] ?? NotificationType::defaultActionFor($notification->type),
            'salon_id' => $notification->related_salon_id,
            'salon_name' => $notification->salon?->name ?? ($data['salon_name'] ?? null),
            'owner_phone' => $data['owner_phone'] ?? null,
            'days_left' => $daysLeft !== null && $daysLeft >= 0 ? $daysLeft : null,
            'lapsed' => ($data['lapsed'] ?? false) === true,
            'is_read' => (bool) $notification->is_read,
            'important' => in_array($notification->type, self::IMPORTANT_NOTIFICATION_TYPES, true),
            'created_at' => optional($notification->created_at)->toIso8601String(),
        ];
    }

    /**
     * The service catalog, so a collaborator can price a salon's menu on site.
     *
     * The admin app reaches this through a salon it belongs to. A collaborator
     * has no salon until the one they are building exists, so they get the
     * standard catalog only — custom templates belong to a salon and there is
     * not one yet.
     */
    public function masterCatalog(Request $request)
    {
        if (! $this->collaborator($request)) {
            return $this->notACollaborator();
        }

        $categories = ServiceCategory::with(['templates' => function ($query) {
            $query->where('is_active', true)->where('is_custom', false);
        }])
            ->where('is_active', true)
            ->where('is_custom', false)
            ->orderBy('display_order')
            ->get();

        return response()->json([
            'success' => true,
            'categories' => $categories,
        ]);
    }

    /**
     * Submit a built salon for SuperAdmin approval.
     *
     * Arrives as one multipart request because the collaborator may have been
     * offline when they filled it in: the device holds the whole draft and
     * replays it in a single shot when signal returns. Replaying a submission
     * that already landed is therefore normal, and answers with the salon that
     * exists rather than building a second one.
     */
    public function onboard(Request $request, string $enquiryId)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $enquiry = SalonEnquiry::find($enquiryId);

        if (! $enquiry || $enquiry->assigned_collaborator_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'This enquiry is not assigned to you.',
            ], 403);
        }

        $data = $this->validateSubmission($request, $enquiry);
        $data['bank_details'] = app(\App\Services\BankDetailsService::class)->validate(
            $request->only(\App\Services\BankDetailsService::FIELDS),
            $enquiry->salon()->first() ?? $enquiry,
        );

        try {
            $result = $this->onboarding->onboard(
                $enquiry,
                $user,
                $data,
                $request->file('photos') ?? []
            );
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => match (true) {
                $result['created'] => 'Salon submitted for SuperAdmin approval.',
                $result['resubmitted'] => 'Changes saved. The salon is with SuperAdmin for approval.',
                default => 'This salon is already approved and can no longer be edited.',
            },
            'already_submitted' => ! $result['created'] && ! $result['resubmitted'],
            'data' => $result['salon'],
        ], $result['created'] ? 201 : 200);
    }

    /**
     * Submit a directly onboarded salon for SuperAdmin approval.
     */
    public function onboardDirect(Request $request)
    {
        $user = $this->collaborator($request);

        if (! $user) {
            return $this->notACollaborator();
        }

        $existingSalon = null;
        if ($request->filled('salon_id')) {
            $existingSalon = Salon::where(function ($q) use ($user) {
                $q->where('submitted_by', $user->id)
                  ->orWhere('assigned_collaborator_id', $user->id);
            })->find($request->input('salon_id'));

            if (! $existingSalon) {
                return response()->json([
                    'success' => false,
                    'message' => 'You did not onboard this salon.',
                ], 403);
            }

            if (! in_array($existingSalon->status, ['pending_approval', 'rejected', 'needs_correction'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This salon is already approved and can no longer be edited.',
                ], 403);
            }
        }

        $data = $this->validateSubmission($request, null, $existingSalon);
        $data['bank_details'] = app(\App\Services\BankDetailsService::class)->validate(
            $request->only(\App\Services\BankDetailsService::FIELDS),
            $existingSalon,
        );

        try {
            $result = $this->onboarding->onboardDirect(
                $user,
                $data,
                $request->file('photos') ?? [],
                $existingSalon
            );
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        if (! $result['created'] && ! $result['resubmitted']) {
            return response()->json([
                'success' => false,
                'message' => 'This salon is already approved and can no longer be edited.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'message' => $result['created']
                ? 'Salon submitted for SuperAdmin approval.'
                : 'Changes saved. The salon is with SuperAdmin for approval.',
            'already_submitted' => false,
            'data' => $result['salon'],
        ], $result['created'] ? 201 : 200);
    }

    /**
     * The profile is compulsory; the menu is not. Hours and services arrive as
     * JSON strings because the request is multipart — it is carrying photos.
     *
     * @return array<string, mixed>
     */
    private function validateSubmission(Request $request, ?SalonEnquiry $enquiry = null, ?Salon $existingSalon = null): array
    {
        $toMerge = [];
        if ($request->has('working_hours')) {
            $toMerge['working_hours'] = $this->decodeList($request->input('working_hours'));
        }
        if ($request->has('services')) {
            $toMerge['services'] = $this->decodeList($request->input('services'));
        }
        if (! empty($toMerge)) {
            $request->merge($toMerge);
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            // Owner. Prefilled from the enquiry, but a collaborator standing in
            // front of them can correct it — and has to confirm it either way.
            'owner_name' => 'required|string|max:150',
            'owner_phone' => 'required|string|min:10|max:15',
            // The one owner field that stays optional: plenty of salon owners
            // have no email, and nothing in the platform needs one.
            'owner_email' => 'nullable|email|max:150',

            'salon_name' => 'required|string|max:150',
            'description' => 'nullable|string',
            'address' => 'required|string',
            'city_id' => 'required|exists:cities,id',
            'sub_area_id' => [
                'required', 'uuid',
                \Illuminate\Validation\Rule::exists('sub_areas', 'id')->where(
                    fn ($q) => $q->where('city_id', $request->city_id)
                ),
            ],
            'pincode' => 'required|string|max:10',
            'salon_phone' => 'nullable|string|max:20',
            'gender_focus' => 'required|in:Unisex,Men Only,Women Only',
            // Optional: GPS can simply fail indoors, and a missing pin falls
            // back to the city centre rather than blocking the visit.
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',

            'working_hours' => 'required|array|min:1',
            'working_hours.*.day_of_week' => 'required|integer|between:0,6',
            'working_hours.*.is_closed' => 'boolean',
            'working_hours.*.open_time' => 'nullable|date_format:H:i',
            'working_hours.*.close_time' => 'nullable|date_format:H:i',

            // Optional by design — an owner can price their own menu later.
            'services' => 'array',
            'services.*.template_id' => 'nullable|uuid|exists:service_templates,id',
            'services.*.price' => 'required|numeric|min:0',
            'services.*.description' => 'nullable|string',
            'services.*.advance_percentage' => 'nullable|numeric|min:0|max:100',
            'services.*.gender_focus' => 'nullable|in:Unisex,Men Only,Women Only',
            'services.*.category_id' => 'nullable|string',
            'services.*.custom_category_name' => 'nullable|string|max:80',
            'services.*.custom_template_name' => 'required_without:services.*.template_id|nullable|string|max:150',
            'services.*.estimated_duration_minutes' => 'required_without:services.*.template_id|nullable|integer|min:15',

            // Commercial Model & Plan Preferences
            'preferred_plan_id' => 'nullable|uuid|exists:subscription_plans,id',
            'preferred_commercial_model' => 'nullable|in:subscription,commission',
            'requested_commission_percentage' => 'nullable|required_if:preferred_commercial_model,commission|numeric|min:0|max:100',

            'photos' => 'array|max:10',
            'photos.*' => 'image|mimes:jpeg,png,jpg,webp|max:5120',
            'cover_index' => 'nullable|integer|min:0',
        ]);

        $validator->after(function ($validator) use ($request, $enquiry, $existingSalon) {
            $existing = $existingSalon ?? $enquiry?->salon;
            $uploadedPhotos = $request->file('photos', []);
            if (empty($uploadedPhotos)) {
                if (! $existing || empty($existing->cover_photo_url)) {
                    $validator->errors()->add('cover_photo', 'A main cover photo is mandatory for salon onboarding.');
                }
            }

            $services = $request->input('services');
            if (is_array($services)) {
                $seenStandardTemplateIds = [];
                $seenCustomIdentities = [];

                // Fetch templates for standard services to verify ownership and category matching
                $templateIds = array_filter(array_column($services, 'template_id'));
                $templates = ! empty($templateIds)
                    ? \App\Models\ServiceTemplate::with('category')->whereIn('id', $templateIds)->get()->keyBy('id')
                    : collect();

                foreach ($services as $index => $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $templateId = $item['template_id'] ?? null;
                    if (! empty($templateId)) {
                        // Standard template duplicate rejection
                        if (isset($seenStandardTemplateIds[$templateId])) {
                            $validator->errors()->add("services.{$index}.template_id", 'The service template has already been selected.');
                        } else {
                            $seenStandardTemplateIds[$templateId] = $index;
                        }

                        // Verify custom template authorization: collaborators cannot pick a custom template belonging to another salon
                        $template = $templates->get($templateId);
                        if ($template && $template->is_custom) {
                            if (! $existing || $template->created_by_salon_id !== $existing->id) {
                                $validator->errors()->add("services.{$index}.template_id", 'Unauthorized service template selection.');
                            }
                        }
                    } else {
                        // Custom service entry
                        $name = trim($item['custom_template_name'] ?? '');
                        if ($name !== '') {
                            $normalizedName = mb_strtolower($name);
                            $categoryId = $item['category_id'] ?? null;
                            $customCategoryName = trim($item['custom_category_name'] ?? '');
                            $normalizedCategoryName = mb_strtolower($customCategoryName !== '' ? $customCategoryName : 'other');

                            // Determine canonical category key for identity check
                            $categoryKey = ($categoryId && $categoryId !== 'new_custom')
                                ? $categoryId
                                : $normalizedCategoryName;

                            $customIdentity = $categoryKey . '::' . $normalizedName;

                            if (isset($seenCustomIdentities[$customIdentity])) {
                                $validator->errors()->add("services.{$index}.custom_template_name", 'Duplicate custom service entry in the same category.');
                            } else {
                                $seenCustomIdentities[$customIdentity] = $index;
                            }

                            // Check if this custom service duplicates a selected standard template in the same payload
                            foreach ($templates as $st) {
                                if (mb_strtolower(trim($st->name)) === $normalizedName) {
                                    $stCatId = $st->category_id;
                                    $stCatName = mb_strtolower(trim($st->category?->name ?? ''));
                                    if ($categoryId === $stCatId || $normalizedCategoryName === $stCatName) {
                                        $validator->errors()->add("services.{$index}.custom_template_name", 'This custom service duplicates an existing standard service in the same category.');
                                        break;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            $workingHours = $request->input('working_hours', []);
            if (is_array($workingHours) && ! empty($workingHours)) {
                $open = collect($workingHours)->reject(
                    fn ($day) => filter_var($day['is_closed'] ?? false, FILTER_VALIDATE_BOOLEAN)
                );

                if ($open->isEmpty()) {
                    $validator->errors()->add('working_hours', 'The salon has to be open at least one day a week.');
                }

                foreach ($workingHours as $index => $day) {
                    if (filter_var($day['is_closed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                        continue;
                    }

                    $openTime = $day['open_time'] ?? null;
                    $closeTime = $day['close_time'] ?? null;

                    if (! $openTime || ! $closeTime) {
                        $validator->errors()->add("working_hours.{$index}", 'An open day needs both an opening and a closing time.');
                    } elseif ($closeTime <= $openTime) {
                        $validator->errors()->add("working_hours.{$index}", 'Closing time must be after opening time.');
                    }
                }
            }
        });

        return $validator->validate();
    }



    /** @return array<int, mixed> */
    private function decodeList(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function collaborator(Request $request): ?\App\Models\User
    {
        $user = $request->user();

        return $user && $user->role === 'collaborator' ? $user : null;
    }

    private function notACollaborator()
    {
        return response()->json([
            'success' => false,
            'message' => 'Unauthorized access. Only collaborators can view this data.',
        ], 403);
    }
}
