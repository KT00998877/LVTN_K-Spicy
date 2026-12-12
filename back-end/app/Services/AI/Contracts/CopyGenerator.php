<?php

namespace App\Services\AI\Contracts;

interface CopyGenerator
{
    /** Bài blog phải đủ dài để thành một bài đọc hoàn chỉnh: tối thiểu 500 từ. */
    public const MIN_BLOG_WORDS = 500;

    /** Chặn AI viết lan man quá dài. */
    public const MAX_BLOG_WORDS = 900;

    /** @return array<string, mixed> */
    public function generate(array $context): array;

    public function providerName(): string;
}
