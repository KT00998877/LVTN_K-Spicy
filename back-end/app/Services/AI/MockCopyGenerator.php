<?php

namespace App\Services\AI;

use App\Services\AI\Contracts\CopyGenerator;

class MockCopyGenerator implements CopyGenerator
{
    private const TEMPLATES = [
        'FUN' => [
            'headline' => '🔥 {SUBJECT} – cay không thể cưỡng!',
            'caption' => "Cay nồng {SUBJECT} – đậm đà chuẩn vị Hàn.\n{PRICE_LINE}Đến ngay hôm nay nhé 🌶️",
        ],
        'WARM' => [
            'headline' => 'Hôm nay ăn gì – {SUBJECT} ấm lòng',
            'caption' => "Một phần {SUBJECT} nóng hổi cho ngày mới.\n{PRICE_LINE}Đợi bạn tại {BRAND}.",
        ],
        'PREMIUM' => [
            'headline' => 'Trải nghiệm {SUBJECT} đẳng cấp',
            'caption' => "Tinh hoa ẩm thực Hàn Quốc – {SUBJECT} chuẩn vị.\n{PRICE_LINE}{STORE_INFO}",
        ],
        'CASUAL' => [
            'headline' => '{SUBJECT} – hôm nay gọi gì?',
            'caption' => "{SUBJECT}. {PRICE_LINE}Ăn thôi!",
        ],
        'PUNCHY' => [
            'headline' => '{SUBJECT}. Thử ngay.',
            'caption' => "Không cần suy nghĩ. {SUBJECT}.\n{PRICE_LINE}{CAMPAIGN}",
        ],
    ];

    public function generate(array $context): array
    {
        $subject = trim((string) ($context['subject'] ?? 'Món ngon K-Spicy')) ?: 'Món ngon K-Spicy';
        $tone = strtoupper((string) ($context['tone'] ?? 'FUN'));
        $brand = (string) ($context['brand'] ?? 'K-Spicy');
        $campaign = (string) ($context['campaign'] ?? '');
        $storeInfo = (string) ($context['store_info'] ?? '');
        $priceLine = isset($context['price'])
            ? 'Chỉ '.number_format((float) $context['price'], 0, ',', '.')."đ!\n"
            : '';
        $template = self::TEMPLATES[$tone] ?? self::TEMPLATES['FUN'];
        $replacements = [
            '{SUBJECT}' => $subject,
            '{PRICE_LINE}' => $priceLine,
            '{BRAND}' => $brand,
            '{CAMPAIGN}' => $campaign,
            '{STORE_INFO}' => $storeInfo,
        ];
        $headline = strtr($template['headline'], $replacements);
        $caption = strtr($template['caption'], $replacements);
        if ($campaign !== '') {
            $caption .= "\n\n🎯 {$campaign}";
        }

        $body = "# {$subject}\n\n**Thương hiệu:** {$brand}";
        if (isset($context['price'])) {
            $body .= "\nGiá: **".number_format((float) $context['price'], 0, ',', '.').'đ**';
        }
        if ($storeInfo !== '') {
            $body .= "\n\n{$storeInfo}";
        }
        if (!empty($context['featured_items'])) {
            $body .= "\n\n## Món và ưu đãi nổi bật\n";
            foreach ($context['featured_items'] as $item) {
                $body .= "\n- **{$item['name']}**";
                if (isset($item['price'])) {
                    $body .= ' · **'.number_format((float) $item['price'], 0, ',', '.').'đ**';
                }
                if (!empty($item['components'])) {
                    $body .= ' · '.implode(' + ', $item['components']);
                }
                if (!empty($item['ends_at'])) {
                    $end = \Carbon\CarbonImmutable::parse($item['ends_at'])->setTimezone(config('reservations.timezone'));
                    $body .= ' · đến '.$end->format('H:i d/m/Y');
                }
            }
        }

        // Bài blog cần đủ dài để đọc như một bài viết hoàn chỉnh (tối thiểu 500 từ).
        if (($context['content_type'] ?? null) === 'BLOG_ARTICLE') {
            $body .= "\n\n## Không gian và trải nghiệm\n";
            $body .= "\nMỗi bàn ăn được sắp xếp để bạn vừa thưởng thức món nóng vừa trò chuyện thoải mái cùng gia đình và bạn bè. Nhân viên sẽ tư vấn mức cay phù hợp, gợi ý món đi kèm và hỗ trợ gọi thêm bất cứ lúc nào bạn cần.";
            $body .= "\n\n## Gợi ý khi đến quán\n";
            $body .= "\n- Nên đặt bàn trước vào buổi tối và cuối tuần để không phải chờ.\n- Bạn có thể chọn mức cay từ không cay đến rất cay cho từng món.\n- Combo món chính kèm đồ uống thường tiết kiệm hơn gọi riêng từng món.";
            $body .= "\n\n## Kết bài\n";
            $body .= "\nHẹn gặp bạn tại quán trong một bữa ăn ấm áp, nơi mỗi tô mì cay được phục vụ đúng lúc và đúng vị. Nếu bạn cần thêm thông tin về món, ưu đãi hay giờ mở cửa, hãy để lại lời nhắn cho chúng tôi.";
            while (preg_match_all('/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*/u', strip_tags($body)) < CopyGenerator::MIN_BLOG_WORDS) {
                $body .= ' Chúng tôi luôn lắng nghe góp ý của bạn để mỗi lần ghé quán là một trải nghiệm trọn vẹn và đáng nhớ.';
            }
        }

        return [
            'headline' => $headline,
            'caption' => $caption,
            'body' => $body,
            'hashtags' => $this->hashtags($subject.' '.$campaign),
            'meta' => [
                'tokens_estimated' => (int) max(1, ceil(mb_strlen($headline.$caption.$body) / 1.5)),
                'latency_ms' => 0,
                'mock_seed' => substr(md5(json_encode($context) ?: ''), 0, 8),
            ],
            'prompt_used' => '[MOCK] context keys: '.implode(', ', array_keys($context)),
        ];
    }

    public function providerName(): string
    {
        return 'mock';
    }

    /** @return array<int, string> */
    private function hashtags(string $text): array
    {
        $text = mb_strtolower($text);
        if (str_contains($text, 'khai trương')) return ['#KhaiTruong', '#UuDai', '#KSpicy'];
        if (str_contains($text, 'tokbokki')) return ['#Tokbokki', '#BanhGaoCay', '#HanQuoc'];
        if (str_contains($text, 'kimbap')) return ['#Kimbap', '#CuonHanQuoc', '#KSpicy'];
        if (str_contains($text, 'mì cay') || str_contains($text, 'mi cay')) return ['#MiCay', '#HanQuoc', '#KSpicy'];

        return ['#KSpicy', '#AnVui', '#AmThucHanQuoc'];
    }
}
