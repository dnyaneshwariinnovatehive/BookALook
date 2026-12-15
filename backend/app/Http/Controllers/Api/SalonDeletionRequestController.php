<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Salon;
use App\Models\SalonEnquiry;
use App\Support\CacheKeys;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SalonDeletionRequestController extends Controller
{
    public function show(Request $request, string $id)
    {
        abort_unless($request->user()->role === 'collaborator', 403);

        $record = DB::table('salon_deletion_requests')->where('requested_by', $request->user()->id)->find($id);
        abort_if(!$record, 404);

        return response()->json(['data' => $record]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === 'collaborator', 403);
        $data = $request->validate([
            'salon_id' => 'nullable|required_without_all:enquiry_id,local_draft_id|uuid',
            'enquiry_id' => 'nullable|required_without_all:salon_id,local_draft_id|uuid',
            'local_draft_id' => 'nullable|prohibits:salon_id,enquiry_id|regex:/^direct_[0-9]+$/D|max:64',
            'draft_name' => 'nullable|string|max:150',
            'reason' => 'required|string|max:1000',
        ]);

        return DB::transaction(function () use ($data, $user) {
            $salonId = $data['salon_id'] ?? null;
            $localId = $data['local_draft_id'] ?? null;
            $linkedEnquiry = $salonId ? Salon::whereKey($salonId)->value('enquiry_id') : null;
            $enquiryId = $linkedEnquiry ?? $data['enquiry_id'] ?? null;
            $enquiry = $enquiryId ? SalonEnquiry::lockForUpdate()->findOrFail($enquiryId) : null;
            $salon = $salonId
                ? Salon::lockForUpdate()->findOrFail($salonId)
                : $enquiry?->salon()->lockForUpdate()->first();

            abort_if($enquiry && $salon && $salon->enquiry_id !== $enquiry->id, 409, 'The salon’s assignment changed. Reopen the draft and retry.');
            abort_unless($enquiry
                ? $enquiry->assigned_collaborator_id === $user->id
                : ($localId || in_array($user->id, [$salon?->submitted_by, $salon?->assigned_collaborator_id], true)),
                404);
            $this->ensureUnpublished($salon);

            $pendingKey = match (true) {
                $enquiry !== null => "enquiry:{$enquiry->id}",
                $salon !== null => "salon:{$salon->id}",
                default => "local:{$user->id}:{$localId}",
            };
            $existing = DB::table('salon_deletion_requests')->where('pending_key', $pendingKey)->first();
            abort_if($existing && $existing->requested_by !== $user->id, 409, 'Super Admin is already reviewing a request for this salon.');
            if ($existing) return response()->json(['data' => $existing]);

            $id = Str::uuid()->toString();
            DB::table('salon_deletion_requests')->insert([
                'id' => $id, 'salon_id' => $salon?->id, 'enquiry_id' => $enquiry?->id,
                'local_draft_id' => $localId,
                'pending_key' => $pendingKey, 'requested_by' => $user->id,
                'salon_name' => $salon?->name ?? $enquiry?->salon_name ?? $data['draft_name'] ?? 'Unnamed salon draft',
                'reason' => $data['reason'],
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return response()->json(['data' => DB::table('salon_deletion_requests')->find($id)], 201);
        });
    }

    public function index(Request $request)
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])]]);
        return response()->json(DB::table('salon_deletion_requests as requests')
            ->join('users', 'users.id', '=', 'requests.requested_by')
            ->select('requests.*', 'users.name as collaborator_name')
            ->where('requests.status', $data['status'] ?? 'pending')
            ->latest('requests.created_at')->paginate(25));
    }

    public function review(Request $request, string $id)
    {
        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'note' => 'nullable|required_if:decision,rejected|string|max:1000',
        ]);
        try {
            return DB::transaction(function () use ($request, $id, $data) {
                $review = DB::table('salon_deletion_requests')->lockForUpdate()->find($id);
                abort_if(!$review, 404);
                abort_if($review->status !== 'pending', 409, 'This request has already been reviewed.');
                if ($data['decision'] === 'approved') {
                    $enquiry = $review->enquiry_id ? SalonEnquiry::lockForUpdate()->find($review->enquiry_id) : null;
                    $salon = $enquiry
                        ? $enquiry->salon()->lockForUpdate()->first()
                        : ($review->salon_id ? Salon::lockForUpdate()->find($review->salon_id) : null);
                    abort_if($enquiry && $enquiry->assigned_collaborator_id !== $review->requested_by,
                        409, 'The enquiry has been reassigned. Reject this request and ask the current collaborator to submit a new one.');
                    abort_if(!$enquiry && $salon
                        && !in_array($review->requested_by, [$salon->submitted_by, $salon->assigned_collaborator_id], true),
                        409, 'The salon has been reassigned. Reject this request and ask the current collaborator to submit a new one.');
                    $this->ensureUnpublished($salon);
                    $files = collect([$enquiry?->photo_url]);
                    if ($salon) {
                        $files = $files->concat($salon->media()->pluck('file_url'))->push($salon->cover_photo_url);
                        DB::table('notifications')->where('related_salon_id', $salon->id)->update(['related_salon_id' => null]);
                        $salon->delete();
                    }
                    $enquiry?->delete();
                    DB::afterCommit(function () use ($files, $salon) {
                        try {
                            if ($salon) CacheKeys::forgetSalonProfile($salon->id);
                            foreach ($files->filter()->unique() as $url) {
                                $path = parse_url($url, PHP_URL_PATH);
                                if (preg_match('~^/storage/((?:salon_media|enquiries)/[a-zA-Z0-9_.-]+\.[a-zA-Z0-9]+)$~D', $path ?? '', $match)) {
                                    Storage::disk('public')->delete($match[1]);
                                }
                            }
                        } catch (\Throwable $error) {
                            report($error);
                        }
                    });
                }

                DB::table('salon_deletion_requests')->where('id', $id)->update([
                    'status' => $data['decision'], 'review_note' => $data['note'] ?? null,
                    'pending_key' => null, 'reviewed_by' => $request->user()->id,
                    'reviewed_at' => now(), 'updated_at' => now(),
                ]);
                return response()->json(['data' => DB::table('salon_deletion_requests')->find($id)]);
            });
        } catch (QueryException $error) {
            // Linked records may be governed by their own retention rules.
            if (in_array((string) $error->getCode(), ['23000', '23503'], true)) {
                abort(409, 'This salon still has linked records that prevent deletion.');
            }
            throw $error;
        }
    }

    private function ensureUnpublished(?Salon $salon): void
    {
        if (!$salon) return;
        abort_if($salon->approved_at
            || !in_array($salon->status, ['pending', 'pending_approval', 'rejected', 'needs_correction'], true)
            || DB::table('appointments')->where('salon_id', $salon->id)->exists()
            || DB::table('salon_payouts')->where('salon_id', $salon->id)->exists()
            || DB::table('subscription_payment_requests')->where('salon_id', $salon->id)->exists(),
            409, 'Only unpublished salon drafts without booking or payment history can be deleted here.');
    }
}
