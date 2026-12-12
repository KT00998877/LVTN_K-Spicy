<?php

namespace App\Services\Marketing;

use App\Models\{Blog, MarketingAsset, MarketingAssetVersion, MenuItem, MenuItemSuggestion};
use App\Services\AI\AiManager;
use App\Services\AI\Contracts\CopyGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * MarketingAssetService — Điều phối vòng đời MarketingAsset.
 *
 * Trách nhiệm:
 *  - Tạo asset + tự sinh version đầu tiên.
 *  - Sinh thêm version mới (giữ lịch sử, không ghi đè).
 *  - Duyệt version (tick is_selected) → chuyển asset sang APPROVED.
 *  - Từ chối / archive asset.
 *
 * Phase 6.2+ sẽ thêm publish-to-blog ở đây.
 */
class MarketingAssetService
{
    public function __construct(
        private readonly AiManager $ai,
    ) {}

    /**
     * Tạo asset mới + sinh version 1 ngay lập tức.
     *
     * @param  array<string,mixed> $input  Có: created_by, channel, content_type, subject, tone,
     *                                     optional: campaign_id, menu_item_id, promotion_id
     * @return MarketingAsset
     */
    public function createWithFirstVersion(array $input): MarketingAsset
    {
        $this->validateInput($input, requireSubject: true);
        $copy = $this->generateCopy($input['content_type'], $input['context'] ?? []);

        return DB::transaction(function () use ($input, $copy) {
            $asset = MarketingAsset::create([
                'created_by'      => $input['created_by'],
                'campaign_id'     => $input['campaign_id'] ?? null,
                'channel'         => $input['channel'],
                'content_type'    => $input['content_type'],
                'subject'         => $input['subject'],
                'tone'            => strtoupper((string) ($input['tone'] ?? 'FUN')),
                'context_payload' => $input['context_payload'] ?? null,
                'status'          => 'DRAFT',
            ]);

            $this->storeVersion($asset, $copy, 1);

            return $asset->fresh(['versions']);
        });
    }

    /**
     * Sinh thêm 1 version mới (version_number tự tăng).
     *
     * @param  array<string,mixed> $context Context đầy đủ cho AI.
     * @return MarketingAssetVersion
     */
    public function appendVersion(MarketingAsset $asset, array $context): MarketingAssetVersion
    {
        $copy = $this->generateCopy($asset->content_type, $context);

        return DB::transaction(function () use ($asset, $copy) {
            $locked = MarketingAsset::whereKey($asset->id)->lockForUpdate()->firstOrFail();
            $next = ((int) $locked->versions()->max('version_number')) + 1;
            return $this->storeVersion($locked, $copy, $next);
        });
    }

    private function generateCopy(string $contentType, array $context): array
    {
        $context['content_type'] = $contentType;
        $copy = $this->ai->copy()->generate($context);
        if ($contentType === 'BLOG_ARTICLE') {
            $feedback = $this->articleFeedback($copy, $context);
            if ($feedback) {
                $copy = $this->ai->copy()->generate([...$context, 'revision_feedback' => implode(' ', $feedback)]);
                $feedback = $this->articleFeedback($copy, $context);
            }
            if ($feedback) {
                throw ValidationException::withMessages(['body' => 'Bản nháp chưa đạt yêu cầu. '.implode(' ', $feedback)]);
            }

            $headline = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($copy['headline'] ?? ''))) ?? '');
            $headline = $headline !== '' ? $headline : ($context['subject'] ?? 'Bài viết nhà hàng');
            $primaryDish = $context['primary_dish'] ?? null;
            if ($primaryDish && mb_stripos($headline, $primaryDish) === false) {
                $headline = $primaryDish.' — '.$headline;
            }
            $copy['headline'] = Str::limit($headline, 120, '…', preserveWords: true);
        }

        return $copy;
    }

    private function articleFeedback(array $copy, array $context): array
    {
        $text = $this->bodyText((string) ($copy['body'] ?? ''));
        $wordCount = (int) preg_match_all('/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*/u', $text);
        $minimum = CopyGenerator::MIN_BLOG_WORDS;
        $maximum = CopyGenerator::MAX_BLOG_WORDS;
        $feedback = [];
        if ($wordCount < $minimum || $wordCount > $maximum) {
            $feedback[] = "Thân bài có {$wordCount} từ. Hãy viết đủ {$minimum}–{$maximum} từ.";
        }

        $missing = collect($context['featured_items'] ?? [])
            ->flatMap(fn ($item) => [$item['name'] ?? null, ...($item['components'] ?? [])])
            ->filter()->unique()->filter(fn (string $name) => mb_stripos($text, $name) === false);
        if ($missing->isNotEmpty()) {
            $feedback[] = 'Cần giới thiệu các món hoặc ưu đãi đã chọn bằng đúng tên: '.$missing->implode(', ').'.';
        }

        return $feedback;
    }

    private function bodyText(string $markdown): string
    {
        $html = Str::markdown($markdown, [
            'html_input' => 'strip', 'allow_unsafe_links' => false,
        ]);

        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function storeVersion(MarketingAsset $asset, array $copy, int $next): MarketingAssetVersion
    {
        return MarketingAssetVersion::create([
            'asset_id'       => $asset->id,
            'version_number' => $next,
            'provider'       => strtoupper($this->ai->providerName()),
            'provider_model' => $copy['meta']['provider_raw']['model']
                                ?? config("ai.providers.{$this->ai->providerName()}.model"),
            'headline'       => $copy['headline'],
            'caption'        => $copy['caption'],
            'body'           => $copy['body'],
            'hashtags'       => $copy['hashtags'],
            'meta'           => $copy['meta'],
            'prompt_used'    => $copy['prompt_used'],
            'is_selected'    => false,
        ]);
    }

    /**
     * Tick một version là selected → set các version khác cùng asset về false → đánh dấu asset APPROVED.
     */
    public function selectVersion(MarketingAsset $asset, int $versionId, int $approvedBy): MarketingAsset
    {
        if ($asset->status === 'ARCHIVED') {
            throw ValidationException::withMessages([
                'asset' => 'Asset đã archive, không thể duyệt.',
            ]);
        }

        DB::transaction(function () use ($asset, $versionId, $approvedBy) {
            $version = $asset->versions()->where('id', $versionId)->first();
            if (!$version) {
                throw ValidationException::withMessages([
                    'version' => 'Version không thuộc asset này.',
                ]);
            }

            // Bỏ chọn version cũ
            $asset->versions()->where('id', '!=', $versionId)->update(['is_selected' => false]);
            $version->update(['is_selected' => true]);

            $asset->update([
                'status'      => 'APPROVED',
                'approved_at' => now(),
                'approved_by' => $approvedBy,
            ]);
        });

        return $asset->fresh(['versions']);
    }

    public function archive(MarketingAsset $asset): MarketingAsset
    {
        $asset->update(['status' => 'ARCHIVED']);
        return $asset;
    }

    /**
     * Manager sửa trực tiếp nội dung 1 version. Đánh dấu provider=HUMAN để audit.
     * Nếu asset đang APPROVED → đẩy về IN_REVIEW (sửa sau lưng = cần duyệt lại).
     */
    public function updateVersion(
        MarketingAsset $asset,
        MarketingAssetVersion $version,
        array $data,
        int $editorId,
    ): MarketingAsset {
        if ($asset->status === 'ARCHIVED') {
            throw ValidationException::withMessages([
                'asset' => 'Asset đã archive, không thể sửa.',
            ]);
        }

        // Bài blog phải đủ dài (tối thiểu 500 từ) mới đọc như một bài viết hoàn chỉnh.
        if ($asset->content_type === 'BLOG_ARTICLE' && isset($data['body']) && trim((string) $data['body']) !== '') {
            $text = html_entity_decode(strip_tags(\Illuminate\Support\Str::markdown((string) $data['body'])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $wordCount = preg_match_all('/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*/u', $text);
            if ($wordCount < CopyGenerator::MIN_BLOG_WORDS) {
                throw ValidationException::withMessages([
                    'body' => 'Thân bài cần tối thiểu '.CopyGenerator::MIN_BLOG_WORDS.' từ (hiện có '.$wordCount.' từ).',
                ]);
            }
        }

        DB::transaction(function () use ($asset, $version, $data) {
            $patch = array_filter($data, fn ($v) => $v !== null);
            // Đánh dấu version này là do người sửa (audit trail).
            if (array_key_exists('headline', $patch) || array_key_exists('caption', $patch)
                || array_key_exists('body', $patch) || array_key_exists('hashtags', $patch)) {
                $patch['provider'] = 'HUMAN';
            }
            $version->fill($patch)->save();

            // Nếu asset đã được duyệt trước đó → sửa version = cần duyệt lại.
            if ($asset->status === 'APPROVED' || $asset->status === 'SCHEDULED' || $asset->status === 'PUBLISHED') {
                $asset->update([
                    'status'      => 'IN_REVIEW',
                    'approved_at' => null,
                    'approved_by' => null,
                ]);
            }
        });

        return $asset->fresh(['versions']);
    }

    /**
     * Manager xoá 1 bản viết không ổn để viết lại bản khác.
     * Không cho xoá bản đang được chọn duyệt hoặc bản cuối cùng còn lại.
     */
    public function deleteVersion(MarketingAsset $asset, MarketingAssetVersion $version): MarketingAsset
    {
        if ($asset->status === 'ARCHIVED') {
            throw ValidationException::withMessages([
                'asset' => 'Asset đã archive, không thể xoá bản viết.',
            ]);
        }
        if ($version->is_selected) {
            throw ValidationException::withMessages([
                'version' => 'Bản viết đang được chọn duyệt, không thể xoá. Hãy chọn bản khác trước.',
            ]);
        }
        if ($asset->versions()->count() <= 1) {
            throw ValidationException::withMessages([
                'version' => 'Đây là bản viết cuối cùng. Hãy viết thêm bản khác trước khi xoá.',
            ]);
        }

        $version->delete();

        return $asset->fresh(['versions']);
    }

    /**
     * Khôi phục asset đã archive về DRAFT (đưa vào pipeline lại).
     */
    public function restore(MarketingAsset $asset): MarketingAsset
    {
        if ($asset->status !== 'ARCHIVED') {
            throw ValidationException::withMessages([
                'asset' => 'Chỉ asset đang ở trạng thái lưu trữ mới khôi phục được.',
            ]);
        }

        $asset->update([
            'status'      => 'DRAFT',
            'approved_at' => null,
            'approved_by' => null,
        ]);

        // Bỏ chọn tất cả version cũ (nếu còn vương tích selected) để manager duyệt lại.
        $asset->versions()->update(['is_selected' => false]);

        return $asset;
    }

    /**
     * Xoá vĩnh viễn asset + versions (cascade). Chỉ cho phép khi đã ARCHIVED.
     */
    public function forceDelete(MarketingAsset $asset): void
    {
        if ($asset->status !== 'ARCHIVED') {
            throw ValidationException::withMessages([
                'asset' => 'Cần lưu trữ asset trước khi xoá vĩnh viễn.',
            ]);
        }

        $asset->delete(); // cascade xoá versions + uploads + publishes theo migration.
    }

    /**
     * Đẩy 1 version của asset lên bảng blogs (DRAFT) — manager có thể chỉnh sửa + publish sau.
     *
     * Logic:
     *  - title: ưu tiên tiêu đề của bản viết (hoặc param override).
     *  - excerpt: lấy từ caption (cắt 240 ký tự).
     *  - content: body (nếu có), fallback caption.
     *  - category: param → context_payload.promotion_id (PROMOTION) → NEWS.
     *  - news_section: param → OPENING nếu category OPENING → PROMOTION nếu category=PROMOTION → NEWS.
     *  - status: DRAFT (manager phải publish thủ công).
     */
    public function pushToBlog(
        MarketingAsset $asset,
        MarketingAssetVersion $version,
        array $options,
        int $authorId,
    ): Blog {
        $title = (string) ($options['title'] ?? ($version->headline ?: $asset->subject));
        $title = $title !== '' ? $title : 'Bài viết từ AI Marketing Studio';

        $excerpt = $version->caption ? mb_substr((string) $version->caption, 0, 240) : null;
        $content = $version->body ?: ($version->caption ?: '');
        if (!str_contains($content, '<')) {
            $content = \Illuminate\Support\Str::markdown($content, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        }
        $content = app(\App\Services\BlogService::class)->sanitizeHtml($content);

        // Mục tin đã chọn khi tạo bản thảo quyết định nơi bài xuất hiện trên website.
        $selectedSection = ((array) $asset->context_payload)['news_section'] ?? null;
        $category = $options['category'] ?? null;
        if (!$category) {
            $ctx = (array) $asset->context_payload;
            $category = match ($selectedSection) {
                'PROMOTION' => 'PROMOTION',
                'OPENING' => 'EVENT',
                'NEWS' => 'NEWS',
                default => !empty($ctx['promotion_id']) ? 'PROMOTION' : 'NEWS',
            };
        }
        $category = strtoupper((string) $category);

        $newsSection = $options['news_section'] ?? $selectedSection;
        if (!$newsSection) {
            $newsSection = match ($category) {
                'PROMOTION' => 'PROMOTION',
                'EVENT'     => 'OPENING',
                default     => 'NEWS',
            };
        }
        $newsSection = strtoupper((string) $newsSection);

        $context = (array) $asset->context_payload;
        $menuItemId = array_key_exists('menu_item_id', $options)
            ? $options['menu_item_id']
            : ($context['cover_menu_item_id'] ?? $context['menu_item_id'] ?? null);
        $coverImage = $menuItemId
            ? MenuItem::query()->whereKey($menuItemId)->where('is_active', true)->value('image_url')
            : null;
        $content = $this->addMenuIllustrations($content, $context);
        $content = $this->emphasizeMenuDetails($content, $context);
        $content = app(\App\Services\BlogService::class)->sanitizeHtml($content);

        return DB::transaction(function () use ($asset, $version, $title, $excerpt, $content, $category, $newsSection, $authorId, $coverImage) {
            $blog = Blog::create([
                'title'        => $title,
                'slug'         => $this->generateBlogSlug($title),
                'excerpt'      => $excerpt,
                'content'      => $content,
                'reading_time' => app(\App\Services\BlogService::class)->estimateReadingMinutes($content),
                'cover_image'  => $coverImage,
                'category'     => $category,
                'news_section' => $newsSection,
                'status'       => 'DRAFT',
                'author_id'    => $authorId,
                'published_at' => null,
            ]);

            // Log publish để truy vết.
            \App\Models\MarketingPublish::create([
                'asset_id'         => $asset->id,
                'version_id'       => $version->id,
                'channel'          => 'BLOG',
                'status'           => 'PENDING',
                'response_payload' => ['blog_id' => (int) $blog->id, 'mode' => 'push_to_blog_draft'],
                'published_at'     => null,
                'published_by'     => $authorId,
            ]);

            return $blog;
        });
    }

    private function addMenuIllustrations(string $content, array $context): string
    {
        $selections = collect($context['selections'] ?? []);
        if ($selections->isEmpty() && !empty($context['menu_item_id'])) {
            $selections->push(['type' => 'menu', 'id' => $context['menu_item_id']]);
        }
        if ($selections->isEmpty()) return $content;

        $comboIds = $selections->where('type', 'combo')->pluck('id');
        $combos = $comboIds->isEmpty() ? collect() : MenuItemSuggestion::whereIn('id', $comboIds)
            ->get(['id', 'menu_item_id', 'suggested_item_id'])->keyBy('id');
        $ids = $selections->flatMap(function (array $selection) use ($combos): array {
            if (in_array($selection['type'], ['menu', 'flash_sale'], true)) return [(int) $selection['id']];
            if ($selection['type'] === 'combo' && ($combo = $combos->get($selection['id']))) {
                return [(int) $combo->menu_item_id, (int) $combo->suggested_item_id];
            }

            return [];
        })->unique();
        $items = MenuItem::whereIn('id', $ids)->whereNotNull('image_url')->get(['id', 'name', 'image_url'])->keyBy('id');
        $images = [];
        foreach ($ids as $id) {
            $item = $items->get($id);
            if (!$item || !$item->image_url) continue;
            $images[$id] = [
                'name' => $item->name,
                'html' => '<figure><img src="'.e($item->image_url).'" alt="'.e($item->name).'"><figcaption>'.e($item->name).'</figcaption></figure>',
            ];
        }
        if (!$images) return $content;

        $content = preg_replace_callback('/<h[2-4]\b[^>]*>.*?<\/h[2-4]>/is', static function (array $match) use (&$images): string {
            $heading = html_entity_decode(strip_tags($match[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $block = $match[0];
            foreach ($images as $id => $image) {
                if (mb_stripos($heading, $image['name']) === false) continue;
                $block .= $image['html'];
                unset($images[$id]);
            }

            return $block;
        }, $content);

        if ($images) {
            $gallery = implode('', array_column($images, 'html'));
            $openingEnd = strpos($content, '</p>');
            $content = $openingEnd === false
                ? $gallery.$content
                : substr_replace($content, $gallery, $openingEnd + strlen('</p>'), 0);
        }

        return $content;
    }

    private function emphasizeMenuDetails(string $content, array $context): string
    {
        $names = [];
        foreach ($context['featured_items'] ?? [] as $item) {
            if ($item['type'] === 'promotion') continue;
            $names[] = $item['name'];
            array_push($names, ...($item['components'] ?? []));
        }
        if (!$names && !empty($context['menu_item_id'])) {
            $name = MenuItem::whereKey($context['menu_item_id'])->value('name');
            if ($name) $names[] = $name;
        }
        $names = array_map('mb_strtolower', $names);

        return preg_replace_callback('~<strong>(.*?)</strong>~is', static function (array $match) use ($names): string {
            $text = trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $isPrice = preg_match('/^\d+(?:[.,\h]\d+)*\h*(?:VNĐ|VND|đ|₫)$/iu', $text);
            if ($isPrice || in_array(mb_strtolower($text), $names, true)) {
                return '<strong class="menu-highlight">'.$match[1].'</strong>';
            }

            return $match[0];
        }, $content);
    }

    private function generateBlogSlug(string $title): string
    {
        $base = \Illuminate\Support\Str::slug($title) ?: 'bai-viet';
        $slug = $base;
        $i = 1;
        while (Blog::where('slug', $slug)->exists()) {
            $i++;
            $slug = $base.'-'.$i;
        }
        return $slug;
    }

    /* ===== Validation ===== */

    private function validateInput(array $input, bool $requireSubject): void
    {
        $rules = [
            'channel'         => 'required|string|in:FACEBOOK,INSTAGRAM,TIKTOK,ZALO,BLOG,EMAIL',
            'content_type'    => 'required|string|in:POST,STORY,REEL_SCRIPT,BLOG_ARTICLE,EMAIL_BLAST',
            'tone'            => 'nullable|string|in:FUN,WARM,PREMIUM,CASUAL,PUNCHY',
            'created_by'      => 'required|integer|exists:users,id',
            'campaign_id'     => 'nullable|integer|exists:campaigns,id',
            'menu_item_id'    => 'nullable|integer|exists:menu_items,id',
            'promotion_id'    => 'nullable|integer|exists:promotions,id',
        ];
        if ($requireSubject) {
            $rules['subject'] = 'required|string|max:200';
        } else {
            $rules['subject'] = 'nullable|string|max:200';
        }

        validator($input, $rules)->validate();
    }
}
