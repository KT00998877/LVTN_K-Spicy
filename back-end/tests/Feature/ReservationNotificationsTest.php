<?php

namespace Tests\Feature;

use App\Events\StaffNotificationCreated;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReservationNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_mobile_booking_notifies_cashiers_and_managers_once_then_customer_sees_decisions(): void
    {
        $this->seed(DatabaseSeeder::class);
        Event::fake([StaffNotificationCreated::class]);
        $customer = User::where('email', 'customer@micay.local')->firstOrFail();
        $cashier = User::where('email', 'cashier@micay.local')->firstOrFail();
        $manager = User::where('email', 'manager@micay.local')->firstOrFail();
        $roles = Role::whereIn('code', ['CASHIER', 'MANAGER'])->pluck('id');
        $dualRole = User::factory()->create(['is_active' => true]);
        $dualRole->roles()->attach($roles);
        $inactive = User::factory()->create(['is_active' => false]);
        $inactive->roles()->attach($roles);
        $key = (string) Str::uuid();
        $date = now(config('reservations.timezone'))->addDays(2)->toDateString();

        $payload = [
            'customer_name' => 'Khách Thanh', 'customer_phone' => '0901234567',
            'guest_count' => 2, 'reserved_date' => $date, 'reserved_time' => '12:00',
            'request_key' => $key,
        ];
        $headers = ['Authorization' => 'Bearer '.$customer->createToken('mobile-test')->plainTextToken];
        $this->postJson('/api/reservations', $payload, $headers)->assertCreated();
        $this->postJson('/api/reservations', $payload, $headers)->assertOk();

        $reservationId = DB::table('reservations')->where('request_key', $key)->value('id');
        $this->assertNotNull($reservationId);
        $recipients = DB::table('notifications')->where('type', 'staff.reservation')
            ->where('data->reservation_id', $reservationId)->pluck('notifiable_id')->all();
        $this->assertEqualsCanonicalizing([$cashier->id, $manager->id, $dualRole->id], $recipients);
        Event::assertDispatchedTimes(StaffNotificationCreated::class, 3);
        $this->getJson('/api/reservations/status?request_key='.$key)->assertOk()
            ->assertJsonPath('data.status', 'PENDING');

        foreach ([[$cashier, 'cashier'], [$manager, 'manager'], [$dualRole, 'manager']] as [$recipient, $section]) {
            auth()->forgetGuards();
            $notification = $this->actingAs($recipient, 'sanctum')->getJson('/api/staff/notifications')
                ->assertOk()
                ->assertJsonPath('unread_count', 1)
                ->assertJsonPath('data.data.0.data.reservation_id', $reservationId)
                ->assertJsonPath('data.data.0.data.url', "/staff/{$section}/reservations?reservation_id={$reservationId}")
                ->json('data.data.0');
            $this->assertMatchesRegularExpression('/T\d{2}:\d{2}:\d{2}\+00:00$/', $notification['created_at']);
            $this->assertNull($notification['read_at']);
            Event::assertDispatched(StaffNotificationCreated::class, fn ($event) =>
                $event->recipientId === $recipient->id
                && $event->broadcastOn()[0]->name === 'private-staff.'.$recipient->id
                && $event->notification['id'] === $notification['id']);
        }

        auth()->forgetGuards();
        $this->actingAs($cashier, 'sanctum');
        $this->patchJson("/api/staff/reservations/{$reservationId}/status", ['status' => 'CONFIRMED'])->assertOk();

        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $customer->id,
            'deduplication_key' => "RESERVATION_CONFIRMED:{$reservationId}:{$customer->id}",
        ]);
        $this->getJson('/api/reservations/status?request_key='.$key)->assertOk()
            ->assertJsonPath('data.status', 'CONFIRMED');

        $this->patchJson("/api/staff/reservations/{$reservationId}/status", ['status' => 'CANCELLED'])->assertOk();
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $customer->id,
            'deduplication_key' => "RESERVATION_CANCELLED:{$reservationId}:{$customer->id}",
        ]);
    }

    public function test_cashier_rejection_notifies_customer(): void
    {
        $this->seed(DatabaseSeeder::class);
        $customer = User::where('email', 'customer@micay.local')->firstOrFail();
        $cashier = User::where('email', 'cashier@micay.local')->firstOrFail();
        $key = (string) Str::uuid();
        $this->actingAs($customer)->postJson('/api/reservations', [
            'customer_name' => 'Khách Thanh', 'customer_phone' => '0901234567',
            'guest_count' => 2,
            'reserved_date' => now(config('reservations.timezone'))->addDays(2)->toDateString(),
            'reserved_time' => '12:00', 'request_key' => $key,
        ])->assertCreated();
        $reservationId = DB::table('reservations')->where('request_key', $key)->value('id');

        auth()->forgetGuards();
        $this->actingAs($cashier, 'sanctum')
            ->patchJson("/api/staff/reservations/{$reservationId}/status", ['status' => 'CANCELLED'])
            ->assertOk();

        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $customer->id,
            'deduplication_key' => "RESERVATION_REJECTED:{$reservationId}:{$customer->id}",
        ]);
        $this->getJson('/api/reservations/status?request_key='.$key)->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');
    }

    public function test_customer_and_cashier_can_authorize_only_their_own_notification_channels(): void
    {
        config(['broadcasting.default' => 'reverb']);
        $this->seed(DatabaseSeeder::class);
        require base_path('routes/channels.php');
        $customer = User::where('email', 'customer@micay.local')->firstOrFail();
        $cashier = User::where('email', 'cashier@micay.local')->firstOrFail();
        $socketId = '123.456';

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/broadcasting/auth', ['socket_id' => $socketId, 'channel_name' => 'private-customer.'.$customer->id])
            ->assertJsonStructure(['auth']);
        $this->postJson('/api/broadcasting/auth', ['socket_id' => $socketId, 'channel_name' => 'private-staff.'.$cashier->id])
            ->assertForbidden();

        auth()->forgetGuards();
        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/broadcasting/auth', ['socket_id' => $socketId, 'channel_name' => 'private-staff.'.$cashier->id])
            ->assertJsonStructure(['auth']);
        $this->postJson('/api/broadcasting/auth', ['socket_id' => $socketId, 'channel_name' => 'private-customer.'.$customer->id])
            ->assertForbidden();
    }
}
