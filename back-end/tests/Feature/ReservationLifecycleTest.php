<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Role;
use App\Models\Table;
use App\Models\User;
use App\Services\StaffTableService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReservationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_no_show_requires_the_thirty_minute_hold_to_end(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-20 18:15', config('reservations.timezone')));
        $reservation = $this->reservation('2026-11-20', '18:00');
        $service = app(StaffTableService::class);
        try {
            $service->updateReservationStatus($reservation->id, 'NO_SHOW');
            $this->fail('Early no-show should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-20 18:30', config('reservations.timezone')));
        $this->assertSame('NO_SHOW', $service->updateReservationStatus($reservation->id, 'NO_SHOW')['status']);
        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'NO_SHOW']);
    }

    public function test_reminder_is_sent_once_for_confirmed_reservation(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-20 17:00', config('reservations.timezone')));
        $reservation = $this->reservation('2026-11-20', '18:05');
        $this->artisan('reservations:remind')->assertExitCode(0);
        $this->artisan('reservations:remind')->assertExitCode(0);
        $this->assertSame(['RESERVATION_REMINDER:'.$reservation->id.':20261120:18:05'],
            DB::table('notifications')->where('notifiable_id', $reservation->customer_id)->pluck('deduplication_key')->all());
    }

    public function test_staff_can_create_a_phone_booking_and_move_it_without_double_booking(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-20 12:00', config('reservations.timezone')));
        $manager = User::factory()->create(['is_active' => true]);
        $manager->roles()->attach(Role::create(['code' => 'MANAGER', 'name' => 'Manager'])->id, ['assigned_at' => now()]);
        $this->actingAs($manager);
        $existing = $this->reservation('2026-11-20', '18:00');
        $first = Table::create(['code' => 'PHONE-01', 'capacity' => 4, 'status' => 'AVAILABLE', 'is_active' => true]);
        $second = Table::create(['code' => 'PHONE-02', 'capacity' => 6, 'status' => 'AVAILABLE', 'is_active' => true]);
        $small = Table::create(['code' => 'PHONE-S', 'capacity' => 1, 'status' => 'AVAILABLE', 'is_active' => true]);
        $schedule = ['reserved_date' => '2026-11-20', 'reserved_time' => '18:00', 'guest_count' => 2];
        $url = '/api/staff/reservations';
        $payload = $schedule + [
            'customer_name' => 'Phone Customer', 'customer_phone' => '0901234567',
            'request_key' => (string) Str::uuid(), 'table_id' => $first->id,
        ];

        $id = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('data.status', 'CONFIRMED')
            ->assertJsonPath('data.customer_id', null)
            ->assertJsonPath('data.handled_by', $manager->id)
            ->json('data.id');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($url, array_replace($payload, ['request_key' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('table_id');

        $response = $this->getJson($url.'/available-tables?'.http_build_query($schedule + ['reservation_id' => $id]));
        $this->assertSame([$first->id, $second->id], array_column($response->assertOk()->json('data'), 'id'));
        $this->patchJson($url.'/'.$id, $schedule + ['table_id' => $existing->table_id])
            ->assertUnprocessable()->assertJsonValidationErrors('table_id');
        $this->patchJson($url.'/'.$id, array_replace($schedule, ['table_id' => $existing->table_id, 'reserved_time' => '18:30']))
            ->assertUnprocessable()->assertJsonValidationErrors('table_id');
        $this->patchJson($url.'/'.$id, $schedule + ['table_id' => $small->id])
            ->assertUnprocessable()->assertJsonValidationErrors('table_id');
        $this->patchJson($url.'/'.$id, $schedule + ['table_id' => $second->id, 'note' => 'Near the window'])
            ->assertOk()->assertJsonPath('data.table_id', $second->id)->assertJsonPath('data.status', 'CONFIRMED');
        $this->assertDatabaseHas('reservations', ['id' => $id, 'table_id' => $second->id, 'note' => 'Near the window']);

        $timesUrl = $url.'/available-times?'.http_build_query(['reserved_date' => $schedule['reserved_date'], 'guest_count' => 6]);
        $times = $this->getJson($timesUrl)->assertOk()->json('data');
        $this->assertNotContains('18:00', $times);
        $this->assertNotContains('17:30', $times);
        $this->assertNotContains('18:30', $times);
        $this->assertContains('19:00', $times);
        foreach (['17:30', '18:30'] as $time) {
            $this->postJson($url, array_replace($payload, [
                'request_key' => (string) Str::uuid(), 'reserved_time' => $time, 'table_id' => $second->id,
            ]))->assertUnprocessable()->assertJsonValidationErrors('table_id');
        }
        $editingTimes = $this->getJson($timesUrl.'&reservation_id='.$id)->assertOk()->json('data');
        $this->assertContains('18:00', $editingTimes);
        $this->assertSame([], preg_grep('/:(00|30)$/', $editingTimes, PREG_GREP_INVERT));

        $this->patchJson($url.'/'.$id.'/status', ['status' => 'CANCELLED'])->assertOk();
        $this->patchJson($url.'/'.$id, $schedule + ['table_id' => $first->id])
            ->assertUnprocessable()->assertJsonValidationErrors('reservation');
    }

    private function reservation(string $date, string $time): Reservation
    {
        $customer = User::factory()->create(['is_active' => true]);
        $table = Table::create(['code' => 'LIFE-01', 'capacity' => 4, 'status' => 'AVAILABLE', 'is_active' => true]);
        return Reservation::create([
            'customer_name' => $customer->name, 'customer_phone' => '0901234567',
            'customer_id' => $customer->id, 'table_id' => $table->id, 'guest_count' => 2,
            'reserved_date' => $date, 'reserved_time' => $time, 'status' => 'CONFIRMED',
        ]);
    }
}
