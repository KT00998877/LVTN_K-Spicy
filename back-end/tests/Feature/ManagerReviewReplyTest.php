<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ManagerReviewReplyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        Schema::create('users', function (Blueprint $table) {
            $table->id(); $table->string('name'); $table->string('email');
            $table->string('password'); $table->boolean('is_active')->default(true); $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id(); $table->string('code'); $table->string('name'); $table->timestamps();
        });
        Schema::create('user_role', function (Blueprint $table) {
            $table->foreignId('user_id'); $table->foreignId('role_id'); $table->timestamp('assigned_at')->nullable();
        });
        Schema::create('menu_items', function (Blueprint $table) {
            $table->id(); $table->string('name'); $table->string('slug'); $table->timestamps();
        });
        Schema::create('reviews', function (Blueprint $table) {
            $table->id(); $table->foreignId('user_id'); $table->foreignId('menu_item_id');
            $table->unsignedTinyInteger('rating'); $table->text('comment')->nullable();
            $table->boolean('is_approved')->default(true); $table->boolean('is_hidden')->default(false);
            $table->timestamp('approved_at')->nullable(); $table->foreignId('approved_by')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_11_27_000000_add_manager_reply_to_reviews.php'))->up();
        Schema::create('review_photos', function (Blueprint $table) {
            $table->id(); $table->foreignId('review_id'); $table->string('url'); $table->integer('sort_order')->default(0);
        });
        DB::table('menu_items')->insert(['id' => 3, 'name' => 'Mì cay', 'slug' => 'mi-cay']);
        DB::table('reviews')->insert(['id' => 8, 'user_id' => 1, 'menu_item_id' => 3, 'rating' => 4,
            'comment' => 'Ngon', 'is_approved' => true, 'is_hidden' => false]);
    }

    private function login(bool $manager): void
    {
        $user = User::create(['id' => $manager ? 2 : 1, 'name' => $manager ? 'Quản lý' : 'Khách',
            'email' => $manager ? 'manager@test.local' : 'customer@test.local', 'password' => 'secret', 'is_active' => true]);
        if ($manager) {
            DB::table('roles')->insert(['id' => 1, 'code' => 'MANAGER', 'name' => 'Manager']);
            DB::table('user_role')->insert(['user_id' => $user->id, 'role_id' => 1]);
        }
        Sanctum::actingAs($user);
        if ($manager) {
            $this->assertSame(['MANAGER'], $user->roles()->pluck('code')->all());
        }
    }

    public function test_manager_can_reply_and_hide_and_public_list_reflects_both(): void
    {
        $this->login(true);
        $this->putJson('/api/reviews/8/reply', ['reply' => 'Cảm ơn bạn đã góp ý.'])
            ->assertOk()->assertJsonPath('data.manager_reply', 'Cảm ơn bạn đã góp ý.');
        $this->getJson('/api/menu-items/3/reviews')->assertOk()
            ->assertJsonPath('data.items.0.manager_reply', 'Cảm ơn bạn đã góp ý.');
        $this->patchJson('/api/reviews/8/hide', ['is_hidden' => true])->assertOk()
            ->assertJsonPath('data.is_hidden', true);
        $this->getJson('/api/menu-items/3/reviews')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson('/api/reviews?is_hidden=1')->assertOk()->assertJsonCount(1, 'data.items');
        $this->patchJson('/api/reviews/8/hide', ['is_hidden' => false])->assertOk();
        $this->getJson('/api/menu-items/3/reviews')->assertJsonCount(1, 'data.items');
    }

    public function test_customer_cannot_reply_or_hide(): void
    {
        $this->login(false);
        $this->putJson('/api/reviews/8/reply', ['reply' => 'Không hợp lệ'])->assertForbidden();
        $this->patchJson('/api/reviews/8/hide', ['is_hidden' => true])->assertForbidden();
    }

    public function test_manager_can_search_and_filter_reviews_across_pages(): void
    {
        $this->login(true);
        DB::table('reviews')->insert([
            'id' => 9, 'user_id' => 1, 'menu_item_id' => 3, 'rating' => 2,
            'comment' => 'Quá cay', 'is_approved' => true, 'is_hidden' => false,
            'manager_reply' => 'K-SPICY cảm ơn bạn đã góp ý.',
        ]);

        $this->getJson('/api/reviews?q=Quá%20cay&rating=2&reply=replied&per_page=1')
            ->assertOk()->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.id', 9);
        $this->getJson('/api/reviews?q=Mì%20cay&rating=4&reply=unreplied&per_page=1')
            ->assertOk()->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.id', 8);
        $this->getJson('/api/reviews?rating=6')->assertUnprocessable();
    }

    public function test_manager_reply_cannot_be_empty(): void
    {
        $this->login(true);
        $this->putJson('/api/reviews/8/reply', ['reply' => ' '])->assertUnprocessable();
    }

    public function test_manager_can_request_ai_draft_without_publishing_it(): void
    {
        config()->set('ai.providers.gemini.api_key', 'test-key');
        $suggestions = [
            'K-SPICY cảm ơn bạn đã đánh giá món Mì cay. Chúng tôi rất vui khi bạn thấy món ăn ngon.',
            'Cảm ơn bạn đã dành 4 sao cho món Mì cay tại K-SPICY. Nhận xét của bạn là động lực để chúng tôi tiếp tục chăm chút món ăn.',
            'K-SPICY trân trọng lời khen của bạn về món Mì cay. Chúng tôi mong tiếp tục phục vụ bạn trong lần ghé quán tới.',
        ];
        Http::fake(['*generateContent' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['suggestions' => $suggestions], JSON_UNESCAPED_UNICODE)]]]]],
        ])]);
        $this->login(true);
        $this->postJson('/api/reviews/8/suggest-reply')->assertOk()
            ->assertJsonCount(3, 'data.suggestions')
            ->assertJsonPath('data.suggestions.0', $suggestions[0]);
        Http::assertSent(fn ($request) => str_contains($request['contents'][0]['parts'][0]['text'], 'Số sao: 4/5'));
        $this->assertDatabaseHas('reviews', ['id' => 8, 'manager_reply' => null]);
    }

    public function test_incomplete_ai_reply_is_not_offered_to_manager(): void
    {
        config()->set('ai.providers.gemini.api_key', 'test-key');
        Http::fake(['*generateContent' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => '{"suggestions":["K-SPICY xin cảm ơn quý khách đã","Cảm ơn","Xin chào"]}']]]]],
        ])]);
        $this->login(true);
        $this->postJson('/api/reviews/8/suggest-reply')->assertStatus(502);
        $this->assertDatabaseHas('reviews', ['id' => 8, 'manager_reply' => null]);
    }

    public function test_customer_cannot_request_ai_draft(): void
    {
        $this->login(false);
        $this->postJson('/api/reviews/8/suggest-reply')->assertForbidden();
    }
}
