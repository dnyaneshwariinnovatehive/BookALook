<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Salon;
use App\Models\SalonEnquiry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class SuperAdminCollaboratorController extends Controller
{
    public function destroy(string $id)
    {
        DB::transaction(function () use ($id) {
            $collaborator = User::where('role', 'collaborator')->lockForUpdate()->findOrFail($id);
            SalonEnquiry::where('assigned_collaborator_id', $id)->where('status', 'assigned')->update([
                'assigned_collaborator_id' => null,
                'assigned_at' => null,
                'status' => 'new',
            ]);
            $collaborator->tokens()->delete();
            $collaborator->delete();
            AuditLogger::record(
                action: AuditLog::COLLABORATOR_DELETED,
                entity: $collaborator,
                label: $collaborator->name,
            );
        });

        return response()->json(['success' => true, 'message' => 'Collaborator deleted.']);
    }

    /**
     * Fetch all collaborators along with basic stats.
     */
    public function index()
    {
        $collaborators = User::where('role', 'collaborator')->get();

        $stats = $collaborators->map(function ($collaborator) {
            // Count salons where this collaborator is assigned
            $onboardedSalonsCount = Salon::where('assigned_collaborator_id', $collaborator->id)->count();

            return [
                'id' => $collaborator->id,
                'name' => $collaborator->name,
                'email' => $collaborator->email,
                'phone' => $collaborator->phone,
                'created_at' => $collaborator->created_at,
                'onboarded_salons_count' => $onboardedSalonsCount,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $stats
        ]);
    }

    /**
     * Create a new collaborator.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => ['nullable', 'email', 'max:255', User::uniqueOn(User::ACCOUNT_PARTNER, 'email')],
            'phone' => ['required', 'string', 'max:20', User::uniqueOn(User::ACCOUNT_PARTNER, 'phone')],
            // Where this collaborator works. Without it they can never be
            // matched to an enquiry, which is the whole point of assigning one.
            'city_id' => 'required|uuid|exists:cities,id',
            'sub_area_id' => [
                'required', 'uuid',
                \Illuminate\Validation\Rule::exists('sub_areas', 'id')->where(
                    fn ($q) => $q->where('city_id', $request->city_id)
                ),
            ],
        ]);

        $validator->setCustomMessages([
            'phone.unique' => User::PARTNER_PHONE_TAKEN,
            'email.unique' => 'This email already has a partner account.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'phone' => $request->phone,
            'city_id' => $request->city_id,
            'sub_area_id' => $request->sub_area_id,
            'password_hash' => Hash::make(\Illuminate\Support\Str::random(12)),
            'role' => 'collaborator',
        ]);

        AuditLogger::record(
            action: AuditLog::COLLABORATOR_CREATED,
            entity: $user,
            label: $user->name,
            after: ['phone' => $user->phone, 'email' => $user->email],
        );

        return response()->json([
            'success' => true,
            'message' => 'Collaborator created successfully.',
            'data' => $user
        ], 201);
    }
}
