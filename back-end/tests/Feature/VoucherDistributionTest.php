<?php

namespace Tests\Feature;

use App\Events\CustomerPromoNotificationCreated;
use App\Models\{Role, User, Voucher};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VoucherDistributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_customer_receives_starter_vouchers_in_wallet(): void
    {
        foreach (['FREESHIP', 'WELCOME10'] as $code) {
            Voucher::create(['code' => $code, 'name' => $code, 'type' => 'FIXED', 'value' => 15000, 'is_active' => true]);
        }
        $customer = $this->userWithRole('CUSTOMER');

        app(\App\Services\VoucherService::class)->grantStarterVouchers($customer);

        $this->assertDatabaseCount('saved_vouchers', 2);
        Sanctum::actingAs($customer);
        $this->getJson('/api/vouchers/me')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['voucher_code' => 'FREESHIP'])
            ->assertJsonFragment(['voucher_code' => 'WELCOME10']);
    }

    public function test_manager_sends_to_one_or_all_active_customers_without_duplicate_notifications(): void
    {
        Event::fake([CustomerPromoNotificationCreated::class]);
        $manager = $this->userWithRole('MANAGER');
        $first = $this->userWithRole('CUSTOMER');
        $other = $this->userWithRole('CUSTOMER');
        $inactive = $this->userWithRole('CUSTOMER', false);
        $id = $this->createVoucher($manager);
        $endpoint = "/api/staff/manager/vouchers/{$id}/send";

        $this->getJson('/api/vouchers?active=1')->assertOk()->assertJsonMissing(['code' => 'DISTRIBUTION10']);
        $this->postJson($endpoint, ['audience' => 'customer', 'customer_id' => $inactive->id])->assertUnprocessable();
        $this->postJson($endpoint, ['audience' => 'customer', 'customer_id' => $manager->id])->assertUnprocessable();
        $this->postJson($endpoint, ['audience' => 'customer', 'customer_id' => $first->id])
            ->assertOk()->assertJsonPath('data.sent_count', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseMissing('saved_vouchers', ['user_id' => $other->id, 'voucher_id' => $id]);

        Sanctum::actingAs($other);
        $this->postJson($endpoint, ['audience' => 'all'])->assertForbidden();
        $this->getJson('/api/vouchers/me')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/vouchers/preview', ['code' => 'DISTRIBUTION10', 'subtotal' => 100000])->assertUnprocessable();

        Sanctum::actingAs($first);
        $this->getJson('/api/vouchers/me')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.voucher_code', 'DISTRIBUTION10');
        $this->postJson('/api/vouchers/preview', ['code' => 'DISTRIBUTION10', 'subtotal' => 100000])->assertOk();

        Sanctum::actingAs($manager);
        $this->postJson($endpoint, ['audience' => 'all', 'customer_id' => $first->id])->assertUnprocessable();
        $this->postJson($endpoint, ['audience' => 'all'])->assertOk()->assertJsonPath('data.sent_count', 1);
        $this->postJson($endpoint, ['audience' => 'all'])->assertOk()->assertJsonPath('data.sent_count', 0);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('saved_vouchers', 2);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $other->id, 'type' => 'customer.promo']);
        $this->assertDatabaseMissing('saved_vouchers', ['user_id' => $inactive->id]);
        $this->assertDatabaseMissing('saved_vouchers', ['user_id' => $manager->id]);
    }

    public function test_published_program_only_exposes_its_own_code_and_customer_can_save_it(): void
    {
        $manager = $this->userWithRole('MANAGER');
        $customer = $this->userWithRole('CUSTOMER');
        $voucher = $this->createVoucher($manager);
        $unrelated = Voucher::create(['code' => 'UNRELATED', 'name' => 'Mã khác', 'type' => 'FIXED', 'value' => 10000]);

        $program = $this->postJson('/api/staff/manager/campaigns', [
            'name' => 'Voucher cuối tuần', 'voucher_id' => $voucher, 'is_active' => true,
        ])->assertCreated()->assertJsonPath('data.voucher_code', 'DISTRIBUTION10')->json('data');

        $this->getJson('/api/campaigns')->assertOk()->assertJsonFragment(['slug' => $program['slug']]);
        $detail = '/api/campaigns/'.$program['slug'];
        $this->getJson($detail)->assertOk()->assertJsonCount(1, 'data.vouchers')->assertJsonPath('data.vouchers.0.id', $voucher);

        Sanctum::actingAs($customer);
        $this->postJson($detail.'/save-voucher', ['voucher_id' => $unrelated->id])->assertUnprocessable();
        $this->postJson($detail.'/save-voucher', ['voucher_id' => $voucher])->assertOk();
        $this->postJson($detail.'/save-voucher', ['voucher_id' => $voucher])->assertOk();
        $this->assertDatabaseCount('saved_vouchers', 1);
        $this->assertDatabaseCount('notifications', 0);
        $this->getJson('/api/vouchers/me')->assertOk()->assertJsonPath('data.0.voucher_code', 'DISTRIBUTION10');
        $this->postJson('/api/vouchers/preview', ['code' => 'DISTRIBUTION10', 'subtotal' => 100000])->assertOk();

        Sanctum::actingAs($manager);
        $this->postJson('/api/staff/manager/campaigns/'.$program['id'].'/toggle')->assertOk();
        $this->getJson($detail)->assertNotFound();
        Sanctum::actingAs($customer);
        $this->postJson($detail.'/save-voucher', ['voucher_id' => $voucher])->assertNotFound();
        $this->getJson('/api/vouchers/me')->assertOk()->assertJsonPath('data.0.is_usable', true);
    }

    private function userWithRole(string $code, bool $active = true): User
    {
        $user = User::factory()->create(['is_active' => $active]);
        $role = Role::firstOrCreate(['code' => $code], ['name' => $code]);
        $user->roles()->attach($role->id, ['assigned_at' => now()]);

        return $user;
    }

    private function createVoucher(User $manager): int
    {
        Sanctum::actingAs($manager);

        return $this->postJson('/api/staff/manager/vouchers', [
            'code' => 'DISTRIBUTION10', 'name' => 'Giảm 10%', 'type' => 'PERCENT', 'value' => 10,
        ])->assertCreated()->json('data.id');
    }
}
