<?php

namespace Tests\Feature;

use App\Models\{Category, MenuItem, MenuItemSuggestion, Role, User};
use Illuminate\Http\Client\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketingBlogProviderFallbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ai.default' => 'gemini',
            'ai.providers.gemini.api_key' => 'test-key',
            'ai.providers.gemini.base_url' => 'https://gemini.test/v1beta',
            'ai.providers.gemini.model' => 'primary',
            'ai.providers.gemini.blog_fallback_model' => 'backup',
        ]);
        $manager = User::factory()->create(['is_active' => true]);
        $manager->roles()->attach(Role::create(['code' => 'MANAGER', 'name' => 'Quản lý']));
        $this->actingAs($manager, 'sanctum');
    }

    public function test_blog_is_saved_when_the_backup_model_recovers_from_a_503(): void
    {
        $body = '## Món ăn mùa Giáng sinh' . "\n\n" . str_repeat('một bữa ăn ấm áp ', 110);
        Http::preventStrayRequests();
        Http::fake([
            'https://gemini.test/v1beta/models/primary:generateContent' => Http::response([], 503),
            'https://gemini.test/v1beta/models/backup:generateContent' => Http::response([
                'candidates' => [['content' => ['parts' => [
                    ['thought' => true, 'text' => 'Internal reasoning'],
                    ['text' => json_encode(['headline' => 'Giáng sinh ấm áp', 'body' => $body], JSON_THROW_ON_ERROR)],
                ]]]],
            ]),
        ]);

        $this->getJson('/api/staff/manager/marketing/context')->assertOk()->assertJsonMissingPath('data.topic_suggestions');
        $this->postJson('/api/staff/manager/marketing/assets', [
            'channel' => 'BLOG', 'content_type' => 'BLOG_ARTICLE', 'news_section' => 'NEWS',
            'subject' => 'Giáng sinh tại nhà hàng',
        ])->assertCreated();

        Http::assertSentCount(2);
        $this->assertDatabaseHas('marketing_asset_versions', ['provider_model' => 'backup', 'headline' => 'Giáng sinh ấm áp']);
    }

    public function test_blog_reports_an_outage_when_both_models_return_503(): void
    {
        Http::fake(['https://gemini.test/*' => Http::response([], 503)]);
        $this->postJson('/api/staff/manager/marketing/assets', [
            'channel' => 'BLOG', 'content_type' => 'BLOG_ARTICLE', 'news_section' => 'NEWS',
            'subject' => 'Giáng sinh tại nhà hàng',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.body.0', 'Dịch vụ viết bài AI tạm thời không khả dụng. Vui lòng thử lại sau.');

        Http::assertSentCount(2);
        $this->assertDatabaseCount('marketing_assets', 0);
        $this->assertDatabaseCount('marketing_asset_versions', 0);
    }

    public function test_blog_uses_selected_combo_details_and_publishes_menu_photos(): void
    {
        $category = Category::create(['name' => 'Mì cay Hàn Quốc', 'slug' => 'mi-cay-han-quoc', 'is_active' => true]);
        $main = MenuItem::create([
            'category_id' => $category->id, 'slug' => 'mi-cay-ga', 'name' => 'Mì cay gà',
            'description' => 'Mì cùng thịt gà và nấm kim châm.', 'price' => 85000, 'size' => 'LARGE', 'spicy_level' => 3,
            'image_url' => '/storage/menu/mi-cay-ga.jpg', 'is_active' => true, 'is_available' => true,
            'auto_availability_enabled' => false,
        ]);
        $side = MenuItem::create([
            'category_id' => $category->id, 'slug' => 'tra-dao', 'name' => 'Trà đào',
            'description' => 'Trà đào vị chua ngọt.', 'price' => 30000,
            'image_url' => '/storage/menu/tra-dao.jpg', 'is_active' => true, 'is_available' => true,
            'auto_availability_enabled' => false,
        ]);
        $combo = MenuItemSuggestion::create([
            'menu_item_id' => $main->id, 'suggested_item_id' => $side->id,
            'title' => 'Combo gà và trà', 'combo_price' => 100000, 'is_active' => true,
        ]);
        Http::fakeSequence('https://gemini.test/v1beta/models/primary:generateContent')
            ->push($this->geminiArticle('Giáng sinh ở quán', str_repeat('một bữa ăn ấm áp ', 110)))
            ->push($this->geminiArticle("Giáng sinh\nở quán", "Combo gà và trà dành cho dịp Giáng sinh.\n\n## Mì cay gà\n\n"
                .'Thưởng thức món cùng Trà đào. '.str_repeat('một bữa ăn ấm áp ', 110)));

        $base = '/api/staff/manager/marketing/assets';
        $draft = $this->postJson($base, [
            'channel' => 'BLOG', 'content_type' => 'BLOG_ARTICLE', 'news_section' => 'NEWS',
            'subject' => 'Giáng sinh', 'selections' => [['type' => 'combo', 'id' => $combo->id]],
        ])->assertCreated()->assertJsonPath('data.versions.0.headline', 'Mì cay gà — Giáng sinh ở quán');

        Http::assertSentCount(2);
        Http::assertSent(function (Request $request) use ($main, $side): bool {
            $prompt = $request['contents'][0]['parts'][0]['text'];
            [, $json] = explode('Context:', $prompt, 2);
            $context = json_decode($json, true);
            $item = $context['featured_items'][0];

            return $context['primary_dish'] === $main->name && $context['subject'] === 'Giáng sinh'
                && $item['price'] === 100000 && $item['saving'] === 15000
                && $item['component_details'][0]['description'] === $main->description
                && $item['component_details'][0]['spicy_level'] === 3
                && $item['component_details'][1]['description'] === $side->description
                && str_contains($context['revision_feedback'] ?? '', 'Combo gà và trà');
        });

        $blog = $this->postJson("$base/{$draft->json('data.id')}/publish-to-blog", [
            'version_id' => $draft->json('data.versions.0.id'),
        ])->assertCreated()->assertJsonPath('data.cover_image', $main->image_url)->json('data');
        $this->postJson("/api/staff/manager/blogs/{$blog['id']}/publish")->assertOk();
        $published = $this->getJson("/api/news/{$blog['slug']}")->assertOk();
        $published->assertJsonPath('data.title', 'Mì cay gà — Giáng sinh ở quán');
        $content = $published->json('data.content');
        $this->assertStringContainsString('<img src="'.$main->image_url.'"', $content);
        $this->assertStringContainsString('<img src="'.$side->image_url.'"', $content);
    }

    private function geminiArticle(string $headline, string $body): array
    {
        return ['candidates' => [['content' => ['parts' => [
            ['text' => json_encode(compact('headline', 'body'), JSON_THROW_ON_ERROR)],
        ]]]]];
    }
}
