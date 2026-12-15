<?php

namespace Tests\Feature;

use App\Models\SalonEnquiry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SuperAdminCollaboratorDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_removing_collaborator_revokes_access_and_releases_pending_work(): void
    {
        $superadmin = User::create([
            'role' => 'superadmin', 'name' => 'Admin', 'phone' => '9000000010',
            'password_hash' => bcrypt('test-password'),
        ]);
        $collaborator = User::create([
            'role' => 'collaborator', 'name' => 'Collaborator', 'phone' => '9000000011',
            'password_hash' => bcrypt('test-password'),
        ]);
        $token = $collaborator->createToken('partner')->accessToken;
        $enquiry = SalonEnquiry::create([
            'salon_name' => 'Test salon', 'owner_name' => 'Test owner', 'phone' => '9000000012',
            'status' => 'assigned', 'assigned_collaborator_id' => $collaborator->id,
            'assigned_at' => now(),
        ]);
        $path = '/api/superadmin/collaborators/';
        $this->actingAs($collaborator, 'sanctum')->deleteJson($path.$collaborator->id)->assertForbidden();
        $this->actingAs($superadmin, 'sanctum')->deleteJson($path.$superadmin->id)->assertNotFound();
        $this->deleteJson($path.$collaborator->id)->assertOk();
        $this->assertSoftDeleted($collaborator);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
        $this->assertDatabaseHas('salon_enquiries', [
            'id' => $enquiry->id, 'status' => 'new', 'assigned_collaborator_id' => null,
        ]);
        $this->assertDatabaseHas('audit_log', ['action' => 'collaborator.deleted']);
    }
}
