<?php

namespace App\Services\AI\Gemini;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiClient
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly string $baseUrl,
        private readonly int $timeout,
    ) {}

    /** @return array{text:string, usage:array<string, mixed>, raw:array<string, mixed>} */
    public function generateText(string $prompt, array $options = [], ?int $deadline = null, ?string $model = null): array
    {
        $this->throwIfNotConfigured();
        $model ??= $this->model;
        $payload = [
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => array_merge([
                'temperature' => 0.7,
                'maxOutputTokens' => 1024,
            ], $options),
        ];
        $url = sprintf(
            '%s/models/%s:generateContent',
            rtrim($this->baseUrl, '/'),
            rawurlencode($model),
        );
        $startedAt = microtime(true);
        $timeout = $deadline === null ? $this->timeout : min($this->timeout, $deadline);
        $request = Http::connectTimeout(min(5, $timeout))->timeout($timeout)
            ->withHeaders(['X-Goog-Api-Key' => $this->apiKey])
            ->acceptJson()
            ->asJson();
        $caBundle = storage_path('app/cacert.pem');
        if (is_file($caBundle)) {
            $request = $request->withOptions(['verify' => $caBundle]);
        }
        $response = $request->post($url, $payload);
        if ($response->failed()) {
            throw new RuntimeException("Gemini API call failed: HTTP {$response->status()}", $response->status());
        }

        $body = $response->json();
        $text = '';
        foreach ($body['candidates'][0]['content']['parts'] ?? [] as $part) {
            if (empty($part['thought']) && is_string($part['text'] ?? null)) $text .= $part['text'];
        }
        if (trim($text) === '') {
            throw new RuntimeException('Gemini trả về response không có text.');
        }

        return [
            'text' => $text,
            'usage' => $body['usageMetadata'] ?? [],
            'raw' => [
                'status' => $response->status(),
                'latency_ms' => (int) ((microtime(true) - $startedAt) * 1000),
                'model' => $body['modelVersion'] ?? $model,
            ],
        ];
    }

    public function throwIfNotConfigured(): void
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('Gemini provider chưa được cấu hình. Hãy đặt GEMINI_API_KEY hoặc dùng AI_PROVIDER=mock.');
        }
    }
}
