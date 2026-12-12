<?php

namespace App\Services\AI\Gemini;

use App\Services\AI\Contracts\CopyGenerator;
use App\Services\AI\MockCopyGenerator;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;

class GeminiCopyGenerator implements CopyGenerator
{
    public function __construct(
        private readonly GeminiClient $client,
        private readonly MockCopyGenerator $fallback,
    ) {}

    public function generate(array $context): array
    {
        $isArticle = ($context['content_type'] ?? null) === 'BLOG_ARTICLE';
        if ((string) config('ai.providers.gemini.api_key', '') === '') {
            if ($isArticle) {
                throw ValidationException::withMessages(['body' => 'Dịch vụ viết bài AI chưa được cấu hình.']);
            }
            $copy = $this->fallback->generate($context);
            $copy['meta']['fallback_reason'] = 'Gemini API key is missing.';

            return $copy;
        }

        $prompt = $this->prompt($context);
        try {
            $result = $this->client->generateText($prompt, [
                'responseMimeType' => 'application/json',
                'maxOutputTokens' => $isArticle ? 4096 : 8192,
            ], $isArticle ? 24 : null);
            $copy = json_decode($result['text'], true);
            if (!is_array($copy) || !is_string($copy['headline'] ?? null)
                || ($isArticle && !is_string($copy['body'] ?? null))) {
                throw new \RuntimeException('Gemini trả về JSON không hợp lệ.');
            }

            return [
                'headline' => (string) ($copy['headline'] ?? ''),
                'caption' => $copy['caption'] ?? null,
                'body' => $copy['body'] ?? null,
                'hashtags' => is_array($copy['hashtags'] ?? null) ? $copy['hashtags'] : [],
                'meta' => array_merge($copy['meta'] ?? [], ['provider_raw' => $result['raw']]),
                'prompt_used' => $prompt,
            ];
        } catch (\Throwable $exception) {
            Log::warning('GeminiCopyGenerator request failed', [
                'error' => $exception->getMessage(),
            ]);
            if ($isArticle) {
                throw ValidationException::withMessages(['body' => $exception instanceof ConnectionException
                    ? 'AI chưa phản hồi kịp. Vui lòng thử viết lại.'
                    : 'AI chưa tạo được bản nháp hợp lệ. Vui lòng thử viết lại.']);
            }
            $copy = $this->fallback->generate($context);
            $copy['meta']['fallback_reason'] = $exception->getMessage();

            return $copy;
        }
    }

    public function providerName(): string
    {
        return 'gemini';
    }

    private function prompt(array $context): string
    {
        $json = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $minWords = self::MIN_BLOG_WORDS;
        $maxWords = self::MAX_BLOG_WORDS;
        $brand = $context['brand'] ?? config('app.restaurant_name');
        $lengthFeedback = isset($context['length_feedback'])
            ? "\nLƯU Ý ĐỘ DÀI: {$context['length_feedback']}"
            : '';

        return <<<PROMPT
Bạn là biên tập viên nội dung cho trang khách hàng của nhà hàng {$brand}. Viết bài bằng tiếng Việt tự nhiên, giàu hình ảnh vị giác nhưng rõ ràng và đáng tin. Đây là bài đọc trên website, không phải caption mạng xã hội.

Yêu cầu đầu ra:
- headline: tiêu đề hấp dẫn, cụ thể, tối đa 80 ký tự; tránh giật tít và sáo ngữ.
- caption: tóm tắt 1–2 câu, 35–55 từ, đủ ý để hiển thị ở danh sách bài viết.
- body: bài viết Markdown dài từ {$minWords} đến {$maxWords} từ tiếng Việt trong thân bài, chưa tính headline và caption. Hướng tới 600–700 từ. ĐẾM từ trước khi trả về: nếu thân bài dưới {$minWords} từ, viết thêm mục hoặc đoạn chi tiết hơn cho tới khi đạt. Có mở bài, các mục với tiêu đề ## và đoạn kết. Với bài có nhiều món hoặc combo, dùng đúng tên món trong tiêu đề mục giới thiệu để hệ thống chèn ảnh. Chỉ đề cập món ăn, nguyên liệu, giá, ưu đãi, thời gian, địa chỉ khi context cung cấp thông tin đó.
- hashtags: mảng rỗng vì bài chỉ đăng trên website.
- Giữ giọng điệu theo tone trong context. Không tự bịa trải nghiệm khách hàng, đánh giá, xuất xứ nguyên liệu, khuyến mãi hoặc lời hứa sức khỏe.
- Nếu có featured_items, giới thiệu đầy đủ các mục đã chọn. Giữ riêng giá và điều kiện từng ưu đãi, nêu hạn áp dụng khi có, không tự cộng dồn ưu đãi hoặc mở rộng sang món ngoài phạm vi áp dụng.
- Trong thân bài, dùng Markdown **Tên món** và **49.000 VNĐ** cho tên món và giá thực tế từ context. Bọc riêng tên món và từng giá, không in đậm cả câu.
- Không thêm lời giải thích bên ngoài JSON và không dùng HTML trong body.{$lengthFeedback}

Chỉ trả về JSON hợp lệ theo schema:
{"headline":"string","caption":"string|null","body":"string|null","hashtags":["#tag"],"meta":{}}

Context:
{$json}
PROMPT;
    }
}
