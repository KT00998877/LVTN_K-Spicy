<?php

namespace Tests\Feature;

use App\Events\CustomerPromoNotificationCreated;
use App\Models\{Order, Role, User, Voucher};
use App\Services\VoucherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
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

    public function test_used_voucher_is_hidden_from_the_customers_wallet_and_checkout_list_until_refunded(): void
    {
        $customer = $this->userWithRole('CUSTOMER');
        $other = $this->userWithRole('CUSTOMER');
        $used = Voucher::create([
            'code' => 'USED10', 'name' => 'Giảm 10%', 'type' => 'PERCENT', 'value' => 10,
            'is_active' => true, 'is_public' => true, 'usage_limit_per_user' => 3,
        ]);
        $unused = Voucher::create([
            'code' => 'UNUSED10', 'name' => 'Mã chưa dùng', 'type' => 'PERCENT', 'value' => 10,
            'is_active' => true, 'is_public' => true,
        ]);
        $service = app(VoucherService::class);
        $service->saveFor($customer, $used);
        $service->saveFor($customer, $unused);
        $service->saveFor($other, $used);
        $order = Order::create([
            'code' => 'ORD-USED-VOUCHER', 'customer_id' => $customer->id, 'order_type' => 'ONLINE',
            'status' => 'PENDING', 'subtotal' => 100000, 'discount_amount' => 10000, 'total_amount' => 90000,
        ]);
        DB::transaction(fn () => $service->apply($customer, $order, $used->code));

        $this->getJson('/api/vouchers/checkout')->assertUnauthorized();
        Sanctum::actingAs($customer);
        $this->getJson('/api/vouchers/me')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.voucher_code', 'UNUSED10');
        $this->getJson('/api/vouchers/checkout')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'UNUSED10');
        $this->getJson('/api/vouchers?active=1')->assertOk()->assertJsonFragment(['code' => 'USED10']);

        Sanctum::actingAs($other);
        $this->getJson('/api/vouchers/me')->assertOk()->assertJsonFragment(['voucher_code' => 'USED10']);
        $this->getJson('/api/vouchers/checkout')->assertOk()->assertJsonFragment(['code' => 'USED10']);

        DB::transaction(function () use ($order, $service) {
            $order->update(['status' => 'CANCELLED']);
            $service->refund($order);
        });
        Sanctum::actingAs($customer);
        $this->getJson('/api/vouchers/me')->assertOk()->assertJsonFragment(['voucher_code' => 'USED10']);
        $this->getJson('/api/vouchers/checkout')->assertOk()->assertJsonFragment(['code' => 'USED10']);
    }

    public function test_only_manager_can_upload_a_valid_campaign_image(): void
    {
        Storage::fake('public');
        $endpoint = '/api/staff/manager/campaigns/upload-image';
        $this->postJson($endpoint)->assertUnauthorized();
        Sanctum::actingAs($this->userWithRole('CUSTOMER'));
        $this->postJson($endpoint)->assertForbidden();
        $manager = $this->userWithRole('MANAGER');
        Sanctum::actingAs($manager);
        $url = $this->post($endpoint, ['file' => UploadedFile::fake()->image('campaign.png', 400, 240)], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.url');
        $this->assertStringStartsWith('/storage/campaigns/', $url);
        Storage::disk('public')->assertExists(substr($url, strlen('/storage/')));
        $voucherId = $this->createVoucher($manager);
        $slug = $this->postJson('/api/staff/manager/campaigns', [
            'name' => 'Ưu đãi có ảnh', 'voucher_id' => $voucherId, 'cover_image_url' => $url, 'is_active' => true,
        ])->assertCreated()->assertJsonPath('data.cover_image_url', $url)->json('data.slug');
        $this->getJson('/api/campaigns/'.$slug)->assertOk()->assertJsonPath('data.cover_image_url', $url);
        $this->postJson($endpoint, ['file' => UploadedFile::fake()->create('file.svg', 10, 'image/svg+xml')])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson($endpoint, ['file' => UploadedFile::fake()->image('large.png')->size(2049)])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_manager_sends_to_one_or_all_active_customers_without_duplicate_notifications(): void
    {
        Event::fake([CustomerPromoNotificationCreated::class]);
        $manager = $this->userWithRole('MANAGER');
        $first = $this->userWithRole('CUSTOMER');
        $other = $this->userWithRole('CUSTOMER');
        $inactive = $this->userWithRole('CUSTOMER', false);
        $id = $this->createVoucher($manager);
        $description = 'Giảm 10% cho đơn hàng đủ điều kiện.';
        Voucher::findOrFail($id)->update(['description' => $description]);
        $note = 'Nhà hàng xin lỗi vì trải nghiệm chưa tốt của bạn.';
        $endpoint = "/api/staff/manager/vouchers/{$id}/send";

        $this->getJson('/api/vouchers?active=1')->assertOk()->assertJsonMissing(['code' => 'DISTRIBUTION10']);
        $this->postJson($endpoint, ['audience' => 'customer', 'customer_id' => $inactive->id])->assertUnprocessable();
        $this->postJson($endpoint, ['audience' => 'customer', 'customer_id' => $manager->id])->assertUnprocessable();
        $this->postJson($endpoint, ['audience' => 'customer', 'customer_id' => $first->id, 'note' => str_repeat('a', 501)])
            ->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson($endpoint, ['audience' => 'customer', 'customer_id' => $first->id, 'note' => "  $note  "])
            ->assertOk()->assertJsonPath('data.sent_count', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseMissing('saved_vouchers', ['user_id' => $other->id, 'voucher_id' => $id]);

        Sanctum::actingAs($other);
        $this->postJson($endpoint, ['audience' => 'all'])->assertForbidden();
        $this->getJson('/api/vouchers/me')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/vouchers/preview', ['code' => 'DISTRIBUTION10', 'subtotal' => 100000])->assertUnprocessable();

        Sanctum::actingAs($first);
        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('data.data.0.data.message', $note."\n\n".$description)
            ->assertJsonPath('data.data.0.data.voucher_code', 'DISTRIBUTION10');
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
        Sanctum::actingAs($other);
        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('data.data.0.data.message', $description);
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
        $this->getJson('/api/campaigns/vouchers')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.campaign_slug', $program['slug'])
            ->assertJsonPath('data.0.campaign_name', 'Voucher cuối tuần')
            ->assertJsonPath('data.0.cover_image_url', null)
            ->assertJsonPath('data.0.code', 'DISTRIBUTION10')
            ->assertJsonMissing(['code' => 'UNRELATED']);
        $this->getJson('/api/campaigns?without_voucher=1')->assertOk()->assertJsonCount(0, 'data');
        $detail = '/api/campaigns/'.$program['slug'];
        $this->getJson($detail)->assertOk()->assertJsonCount(1, 'data.vouchers')->assertJsonPath('data.vouchers.0.id', $voucher);
        $startsAt = now()->subDay()->startOfMinute();
        $endsAt = now()->addDays(7)->startOfMinute();
        Voucher::findOrFail($voucher)->update(['starts_at' => $startsAt, 'ends_at' => $endsAt]);
        $this->getJson('/api/campaigns')->assertOk()
            ->assertJsonPath('data.0.starts_at', $startsAt->toIso8601String())
            ->assertJsonPath('data.0.ends_at', $endsAt->toIso8601String());
        $this->getJson($detail)->assertOk()->assertJsonPath('data.starts_at', $startsAt->toIso8601String());
        $this->getJson('/api/campaigns/vouchers')->assertOk()
            ->assertJsonPath('data.0.starts_at', $startsAt->toIso8601String())
            ->assertJsonPath('data.0.ends_at', $endsAt->toIso8601String());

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
        $this->getJson('/api/campaigns/vouchers')->assertOk()->assertJsonCount(0, 'data');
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
