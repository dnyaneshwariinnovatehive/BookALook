<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\City;
use App\Models\NoticeCampaign;
use App\Models\NoticeSend;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\Salon;
use App\Models\SalonWallet;
use App\Models\ServiceProvider;
use App\Models\User;
use App\Models\WalletScheme;
use App\Services\Notifications\CampaignRunner;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class NoticeCenterTest extends TestCase
{
    use DatabaseTransactions;

    const URL = '/api/superadmin/notice-center';

    private function user($role)
    {
        return User::create(['role' => $role, 'name' => 'Test User', 'phone' => (string) random_int(6000000000, 9999999999), 'password_hash' => bcrypt('secret'), 'is_active' => true]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(today()->setTime(12, 30));
        $this->actingAs($this->user('superadmin'), 'sanctum');
    }

    private function payload($u)
    {
        return ['role' => $u->role, 'name' => 'Example', 'key' => (string) Str::uuid(), 'action' => 'schedule', 'match' => 'all', 'rules' => [], 'users' => [$u->id], 'push' => true, 'title' => 'Hello {{first_name}}', 'body' => 'Check this out', 'destination' => 'inbox', 'repeat' => 'once'];
    }

    public function test_preview_delivery_and_engagement()
    {
        $u = $this->user('customer');
        $p = $this->payload($u);
        $this->postJson(self::URL, ['action' => 'preview'] + $p)->assertOk()->assertJsonPath('eligible', 1);
        $this->postJson(self::URL, $p)->assertOk();
        $this->postJson(self::URL, $p)->assertOk();
        app(CampaignRunner::class)->run();
        $this->assertDatabaseHas('notice_campaigns', ['id' => $p['key'], 'status' => 'completed']);
        $n = Notification::where('user_id', $u->id)->sole();
        $this->assertSame('Hello Test', $n->title);
        $this->getJson(self::URL)->assertOk();
        $this->getJson(self::URL.'?report='.$p['key'])->assertOk();
        $url = '/api/customer/notifications/'.$n->id.'/engage';
        $this->actingAs($this->user('customer'), 'sanctum')->postJson($url, ['event' => 'click'])->assertNotFound();
        $this->actingAs($u, 'sanctum')->postJson($url, ['event' => 'click'])->assertOk();
        $this->assertNotNull(NoticeSend::where('user_id', $u->id)->sole()->clicked_at);
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_reward_thresholds_use_wallet_and_repeat_only_for_a_new_tier()
    {
        $owner = $this->user('admin');
        $s = Salon::create(['admin_id' => $owner->id, 'name' => 'Studio', 'slug' => Str::uuid(), 'address' => 'Street', 'submitted_by' => $owner->id, 'status' => 'active']);
        WalletScheme::query()->update(['is_active' => false]);
        $scheme = WalletScheme::create(['name' => 'Rewards', 'created_by' => $owner->id, 'is_active' => true, 'award_mode' => 'per_appointment']);
        foreach ([1, 100, 200] as $i => $from) {
            $scheme->tiers()->create(['tier_order' => $i + 1, 'appointments_required' => 100, 'appointments_from' => $from, 'appointments_to' => [99, 199, null][$i], 'coins_awarded' => 10]);
        }
        $wallet = SalonWallet::create(['salon_id' => $s->id, 'completed_online_appointments_count' => 95]);
        $p = ['action' => 'automation', 'repeat' => 'tier', 'destination' => 'wallet', 'body' => '{{remaining_bookings}} more at {{salon_name}}', 'rules' => [['field' => 'remaining', 'op' => 'lte', 'value' => '5']]] + $this->payload($owner);
        $this->postJson(self::URL, $p)->assertOk();
        app(CampaignRunner::class)->run();
        $this->assertDatabaseHas('notifications', ['user_id' => $owner->id, 'message' => '5 more at Studio', 'type' => 'partner_campaign']);
        foreach ([96, 195] as $n) {
            $wallet->update(['completed_online_appointments_count' => $n]);
            $this->travel(31)->minutes();
            app(CampaignRunner::class)->run();
        }
        $this->assertSame(2, NoticeSend::where('user_id', $owner->id)->count());
    }

    public function test_cancel_expiry_and_limits()
    {
        $u = $this->user('customer');
        $p = $this->payload($u);
        $this->postJson(self::URL, $p)->assertOk();
        $this->postJson(self::URL, ['action' => 'cancel', 'id' => $p['key']])->assertOk();
        for ($i = 0; $i < 3; $i++) {
            $this->postJson(self::URL, ['end' => now()->addHour()->toIso8601String()] + $this->payload($u))->assertOk();
        }
        app(CampaignRunner::class)->run();
        $this->assertSame(2, NoticeSend::where('user_id', $u->id)->count());
        $this->assertDatabaseMissing('notice_sends', ['campaign_id' => $p['key']]);
        $this->travel(2)->hours();
        $this->actingAs($u, 'sanctum')->getJson('/api/customer/notifications')->assertOk()->assertJsonPath('unread_count', 0);
    }

    public function test_scheduled_split_campaign_rechecks_city_and_reports_last_click()
    {
        $customer = $this->user('customer');
        $city = City::firstOrCreate(['name' => 'Pune']);
        $customer->update(['city_id' => $city->id]);
        $p = ['start' => now()->addHour()->toIso8601String(), 'alternative' => 'Alternative', 'rules' => [['field' => 'city', 'op' => 'eq', 'value' => 'pune']]] + $this->payload($customer);
        $this->postJson(self::URL, $p)->assertOk();
        app(CampaignRunner::class)->run();
        $this->assertDatabaseMissing('notice_sends', ['campaign_id' => $p['key']]);
        $this->travel(61)->minutes();
        app(CampaignRunner::class)->run();
        $send = NoticeSend::where('campaign_id', $p['key'])->sole();
        $this->assertSame($send->variant === 'A' ? $p['body'] : 'Alternative', $send->notification->message);
        $send->update(['clicked_at' => now()]);
        $owner = $this->user('admin');
        $s = Salon::create(['admin_id' => $owner->id, 'name' => 'Studio', 'slug' => Str::uuid(), 'address' => 'Street', 'submitted_by' => $owner->id, 'status' => 'active']);
        $provider = ServiceProvider::create(['user_id' => $this->user('service_provider')->id, 'salon_id' => $s->id]);
        foreach ([1, 8] as $days) {
            $this->travel($days)->days();
            Appointment::create(['salon_id' => $s->id, 'customer_id' => $customer->id, 'appointed_provider_id' => $provider->id, 'appointment_date' => today()->toDateString(), 'start_time' => '10:00:00', 'end_time' => '11:00:00', 'status' => 'completed', 'total_amount' => 500]);
        }
        $this->getJson(self::URL.'?report='.$p['key'])->assertOk()->assertJsonPath('count', 1)->assertJsonPath('revenue', 500);
    }

    public function test_preferences_and_quiet_hours()
    {
        $u = $this->user('customer');
        $p = $this->payload($u);
        $this->postJson(self::URL, $p)->assertOk();
        $this->travelTo(today()->setTime(23, 30));
        app(CampaignRunner::class)->run();
        $this->assertSame('scheduled', NoticeCampaign::find($p['key'])->status);
        NotificationPreference::create(['user_id' => $u->id, 'app_type' => 'customer_app', 'promotional_notifications' => false]);
        $this->travelTo(today()->addDay()->setTime(10, 30));
        app(CampaignRunner::class)->run();
        $this->assertDatabaseMissing('notice_sends', ['user_id' => $u->id]);
    }

    public function test_owner_staff_and_customer_rules()
    {
        $owner = $this->user('admin');
        $staff = $this->user('service_provider');
        $u = $this->user('customer');
        $s = Salon::create(['admin_id' => $owner->id, 'name' => 'Studio', 'slug' => Str::uuid(), 'address' => 'Street', 'submitted_by' => $owner->id, 'status' => 'active']);
        $sp = ServiceProvider::create(['user_id' => $staff->id, 'salon_id' => $s->id]);
        Appointment::create(['salon_id' => $s->id, 'customer_id' => $u->id, 'appointed_provider_id' => $sp->id, 'appointment_date' => today()->subDays(8)->toDateString(), 'start_time' => '10:00:00', 'end_time' => '11:00:00', 'status' => 'completed', 'total_amount' => 1200]);
        foreach ([$owner, $staff, $u] as $person) {
            $p = $this->payload($person);
            $p['rules'] = [['field' => 'last_visit_days', 'op' => 'gte', 'value' => '7'], ['field' => 'visits', 'op' => 'eq', 'value' => '1']];
            if ($person !== $staff) {
                $p['rules'][] = ['field' => 'spend', 'op' => 'gte', 'value' => '1000'];
            }
            $this->postJson(self::URL, ['action' => 'preview'] + $p)->assertOk()->assertJsonPath('matched', 1);
            $this->postJson(self::URL, ['action' => 'automation', 'repeat' => 'visit'] + $p)->assertOk();
        }
        app(CampaignRunner::class)->run();
        $this->travel(31)->minutes();
        app(CampaignRunner::class)->run();
        foreach ([$owner, $staff, $u] as $person) {
            $this->assertSame(1, NoticeSend::where('user_id', $person->id)->count());
        }
    }
}
