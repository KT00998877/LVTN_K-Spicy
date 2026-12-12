<?php

namespace App\Services\AI\Gemini;

use App\Services\AI\Contracts\CopyGenerator;
use App\Services\AI\MockCopyGenerator;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class GeminiCopyGenerator implements CopyGenerator
{
    private const ARTICLE_TIMEOUT = 24;
    private const UNAVAILABLE_STATUSES = [502, 503, 504];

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
            $options = [
                'responseMimeType' => 'application/json',
                'maxOutputTokens' => $isArticle ? 4096 : 8192,
            ];
            $result = $isArticle ? $this->generateArticle($prompt, $options) : $this->client->generateText($prompt, $options);
            $copy = json_decode($result['text'], true);
            if (!is_array($copy) || !is_string($copy['headline'] ?? null)
                || ($isArticle && !is_string($copy['body'] ?? null))) {
                throw new RuntimeException('Gemini trả về JSON không hợp lệ.');
            }

            return [
                'headline' => (string) ($copy['headline'] ?? ''),
                'caption' => $copy['caption'] ?? null,
                'body' => $copy['body'] ?? null,
                'hashtags' => is_array($copy['hashtags'] ?? null) ? $copy['hashtags'] : [],
                'meta' => array_merge(is_array($copy['meta'] ?? null) ? $copy['meta'] : [], ['provider_raw' => $result['raw']]),
                'prompt_used' => $prompt,
            ];
        } catch (\Throwable $exception) {
            Log::warning('GeminiCopyGenerator request failed', [
                'error' => $exception->getMessage(),
            ]);
            if ($isArticle) {
                $message = match (true) {
                    $exception instanceof ConnectionException => 'Không kết nối được dịch vụ viết bài AI. Vui lòng thử lại.',
                    in_array($exception->getCode(), self::UNAVAILABLE_STATUSES, true) => 'Dịch vụ viết bài AI tạm thời không khả dụng. Vui lòng thử lại sau.',
                    $exception->getCode() === 429 => 'Dịch vụ viết bài AI đã đạt giới hạn yêu cầu. Vui lòng thử lại sau.',
                    default => 'AI chưa tạo được bản nháp hợp lệ. Vui lòng thử viết lại.',
                };
                throw ValidationException::withMessages(['body' => $message]);
            }
            $copy = $this->fallback->generate($context);
            $copy['meta']['fallback_reason'] = $exception->getMessage();

            return $copy;
        }
    }

    private function generateArticle(string $prompt, array $options): array
    {
        $startedAt = hrtime(true);
        try {
            return $this->client->generateText($prompt, $options, self::ARTICLE_TIMEOUT);
        } catch (RuntimeException $exception) {
            $fallbackModel = trim((string) config('ai.providers.gemini.blog_fallback_model'));
            $remaining = self::ARTICLE_TIMEOUT - (int) ceil((hrtime(true) - $startedAt) / 1e9);
            if (!in_array($exception->getCode(), self::UNAVAILABLE_STATUSES, true)
                || $fallbackModel === '' || $fallbackModel === config('ai.providers.gemini.model') || $remaining <= 0) {
                throw $exception;
            }

            $options['maxOutputTokens'] = 2500;
            return $this->client->generateText($prompt, $options, $remaining, $fallbackModel);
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
        $revisionFeedback = isset($context['revision_feedback'])
            ? "\nYÊU CẦU KHI VIẾT LẠI: {$context['revision_feedback']}"
            : '';

        return <<<PROMPT
Bạn viết bài giới thiệu món ăn cho website của nhà hàng {$brand}. Viết bằng tiếng Việt tự nhiên, cụ thể và hấp dẫn, để người đọc biết món nào đáng thử và có thể chọn món gì.

Ưu tiên nội dung:
- Nếu có featured_items, đây là các món, combo hoặc ưu đãi phải được quảng bá. primary_dish là món chủ đạo. subject chỉ là bối cảnh hoặc góc kể chuyện. Đưa món chủ đạo vào tiêu đề và đoạn mở đầu, rồi dành phần lớn thân bài mô tả và giới thiệu các món đã chọn. Ví dụ, với chủ đề Giáng sinh và món Mì cay gà, hãy mở bằng món: “Mì cay gà giữa đêm Giáng sinh sẽ có gì?”.
- Dùng đúng tên từng mục đã chọn trong thân bài. Khi có combo, giới thiệu cả món chính và món đi kèm dựa trên component_details. Dùng mô tả, khẩu phần, cấp cay mặc định và giá khi có. Chỉ nói về nguyên liệu hoặc cách chế biến nếu dữ liệu có nêu.
- Giữ giá bán lẻ, giá combo và giá flash sale tách biệt. Nếu nêu giá flash sale hoặc ưu đãi, ghi đúng điều kiện và thời hạn có trong dữ liệu. Kết bằng lời mời thử món hoặc xem thực đơn, không tự hứa ưu đãi.

Yêu cầu đầu ra:
- headline: một dòng tiêu đề cụ thể, tối đa 80 ký tự, nêu món chủ đạo và gợi đúng chủ đề. Đây là dòng đầu của bài, không lặp lại tiêu đề trong body.
- caption: tóm tắt 1–2 câu, 35–55 từ, đủ ý để hiển thị ở danh sách bài viết.
- body: bài viết Markdown dài từ {$minWords} đến {$maxWords} từ tiếng Việt trong thân bài, chưa tính headline và caption. Hướng tới 600–700 từ. ĐẾM từ trước khi trả về: nếu thân bài dưới {$minWords} từ, viết thêm mục hoặc đoạn chi tiết hơn cho tới khi đạt. Có mở bài, các mục với tiêu đề ## và đoạn kết. Với bài có nhiều món hoặc combo, dùng đúng tên món trong tiêu đề mục giới thiệu để hệ thống chèn ảnh. Chỉ đề cập món ăn, nguyên liệu, giá, ưu đãi, thời gian, địa chỉ khi context cung cấp thông tin đó.
- hashtags: mảng rỗng vì bài chỉ đăng trên website.
- Giữ giọng điệu theo tone trong context. Không tự bịa trải nghiệm khách hàng, đánh giá, xuất xứ nguyên liệu, khuyến mãi hoặc lời hứa sức khỏe.
- Trong thân bài, dùng Markdown **Tên món** và **49.000 VNĐ** cho tên món và giá thực tế từ context. Bọc riêng tên món và từng giá, không in đậm cả câu.
- Hệ thống sẽ chèn ảnh thực đơn. Không đưa URL ảnh hoặc cú pháp chèn ảnh vào body. Không thêm giải thích ngoài JSON và không dùng HTML.{$revisionFeedback}

Chỉ trả về JSON hợp lệ theo schema:
{"headline":"string","caption":"string|null","body":"string|null","hashtags":["#tag"],"meta":{}}

Context:
{$json}
PROMPT;
    }
}
