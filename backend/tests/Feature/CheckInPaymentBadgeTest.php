<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\City;
use App\Models\Salon;
use App\Models\SalonSubscription;
use App\Models\ServiceProvider;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CheckInPaymentBadgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_qr_check_in_reports_only_successful_online_payment_to_the_salon_and_provider(): void
    {
        $owner = $this->user('admin', '9000000020');
        $staff = $this->user('service_provider', '9000000021');
        $customer = $this->user('customer', '9000000022');
        $city = City::create(['name' => 'Pune', 'state' => 'Maharashtra', 'is_active' => true]);
        $salon = Salon::create([
            'admin_id' => $owner->id, 'submitted_by' => $owner->id, 'city_id' => $city->id,
            'name' => 'Test salon', 'slug' => 'qr-payments-test', 'address' => 'Pune',
            'pincode' => '411001', 'gender_focus' => 'Unisex', 'status' => 'active',
        ]);
        $plan = SubscriptionPlan::create(['name' => 'Check-in test plan']);
        SalonSubscription::create([
            'salon_id' => $salon->id, 'plan_id' => $plan->id,
            'billing_type' => 'subscription', 'start_date' => today(), 'end_date' => today()->addDays(30),
            'status' => 'active',
        ]);
        $provider = ServiceProvider::create(['salon_id' => $salon->id, 'user_id' => $staff->id, 'is_active' => true]);
        $token = 'test-appointment-payment-qr';
        $booking = Appointment::create([
            'salon_id' => $salon->id, 'customer_id' => $customer->id, 'appointed_provider_id' => $provider->id,
            'appointment_date' => today()->toDateString(), 'start_time' => '10:00:00', 'end_time' => '23:30:00',
            'status' => 'scheduled', 'qr_token_hash' => hash('sha256', $token),
            'qr_generated_at' => now(), 'qr_expires_at' => now()->addHour(),
        ]);
        $path = "/api/partner/salons/{$salon->id}/check-in/resolve";
        $this->actingAs($owner, 'sanctum')->postJson($path, ['qr_token' => $token])
            ->assertOk()->assertJsonPath('bill.online_paid', 0);

        foreach ([['success', 'online', 300], ['failed', 'online', 700], ['success', 'cash', 100]] as [$status, $mode, $amount]) {
            DB::table('payments')->insert([
                'id' => (string) Str::uuid(), 'appointment_id' => $booking->id,
                'payment_type' => 'advance', 'amount' => $amount, 'payment_mode' => $mode, 'status' => $status,
            ]);
        }
        foreach ([$owner, $staff] as $user) {
            $this->actingAs($user, 'sanctum')->postJson($path, ['qr_token' => $token])
                ->assertOk()->assertJsonPath('bill.online_paid', 300);
        }
    }

    private function user(string $role, string $phone): User
    {
        return User::create([
            'name' => $role, 'phone' => $phone, 'role' => $role,
            'password_hash' => bcrypt('test-password'),
        ]);
    }
}
