<?php

namespace App\Services\AI\Contracts;

interface CopyGenerator
{
    public const MAX_BLOG_WORDS = 500;

    /** @return array<string, mixed> */
    public function generate(array $context): array;

    public function providerName(): string;
}
