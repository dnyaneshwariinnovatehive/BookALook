<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\City;
use App\Models\Salon;
use App\Models\ServiceProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RefundTicketTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_participants_can_track_and_escalate_a_refund_ticket(): void
    {
        $owner = $this->user('admin', '9000000001');
        $customer = $this->user('customer', '9000000002');
        $otherOwner = $this->user('admin', '9000000003');
        $otherCustomer = $this->user('customer', '9000000004');
        $admin = $this->user('superadmin', '9000000005');
        $city = City::create(['name' => 'Pune', 'state' => 'Maharashtra', 'is_active' => true]);
        $salon = Salon::create([
            'name' => 'Refund Test Salon', 'slug' => 'refund-test-salon', 'city_id' => $city->id,
            'admin_id' => $owner->id, 'submitted_by' => $owner->id, 'address' => 'Pune',
            'pincode' => '411001', 'gender_focus' => 'Unisex', 'status' => 'approved',
        ]);
        $provider = ServiceProvider::create(['salon_id' => $salon->id, 'user_id' => $owner->id, 'is_active' => true]);
        $booking = Appointment::create([
            'salon_id' => $salon->id, 'customer_id' => $customer->id, 'appointed_provider_id' => $provider->id,
            'appointment_date' => '2026-12-16', 'start_time' => '14:00:00', 'end_time' => '14:45:00',
            'status' => 'completed',
        ]);
        $customerPath = "/api/customer/appointments/{$booking->id}/refund-ticket";
        $salonPath = "/api/partner/salons/{$salon->id}/refund-tickets";

        $this->actingAs($otherCustomer, 'sanctum')->postJson($customerPath, ['message' => 'Wrong booking'])
            ->assertNotFound();
        $id = $this->actingAs($customer, 'sanctum')->postJson($customerPath, ['message' => 'Please check my refund'])
            ->assertCreated()->assertJsonPath('ticket.status', 'open')->json('ticket.id');
        $this->postJson($customerPath, ['message' => 'Retried request'])
            ->assertOk()->assertJsonPath('ticket.id', $id)->assertJsonCount(1, 'ticket.messages');
        $this->getJson('/api/customer/refund-tickets')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->actingAs($otherCustomer, 'sanctum')->getJson('/api/customer/refund-tickets')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($otherOwner, 'sanctum')->getJson("$salonPath/$id")->assertNotFound();
        $this->actingAs($owner, 'sanctum')->postJson("$salonPath/$id/reply", [
            'message' => 'We are checking the payment.', 'status' => 'in_review',
        ])->assertOk()->assertJsonPath('ticket.status', 'in_review');
        $this->actingAs($customer, 'sanctum')->postJson("$customerPath/reply", [
            'message' => 'Please escalate.', 'status' => 'escalated',
        ])->assertOk()->assertJsonPath('ticket.status', 'escalated');
        $this->actingAs($owner, 'sanctum')->postJson("$salonPath/$id/reply", [
            'message' => 'Attempting to close without support.', 'status' => 'resolved',
        ])->assertConflict();

        $this->actingAs($admin, 'sanctum')->getJson('/api/superadmin/refund-tickets?status=escalated')
            ->assertOk()->assertJsonPath('data.0.id', $id);
        $this->postJson("/api/superadmin/refund-tickets/$id/reply", [
            'message' => 'We reviewed the booking.', 'status' => 'resolved',
        ])->assertOk()->assertJsonPath('ticket.status', 'resolved')
            ->assertJsonCount(4, 'ticket.messages')->assertJsonCount(0, 'ticket.payment_refunds');
        $this->actingAs($customer, 'sanctum')->getJson($customerPath)
            ->assertOk()->assertJsonPath('ticket.status', 'resolved');
    }

    private function user(string $role, string $phone): User
    {
        return User::create([
            'name' => $role, 'phone' => $phone, 'role' => $role, 'password_hash' => bcrypt('test-password'),
        ]);
    }
}
