<?php

namespace App\Services;

use App\Support\HttpTrust;
use App\Models\AiUsageLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class OpenRouterService
{
    private const ENDPOINT = 'https://openrouter.ai/api/v1/chat/completions';

    public function __construct(
        private PaymentVerificationConfigService $configService
    ) {}

    public function getApiKey(): string
    {
        $config = $this->configService->getConfig();
        $key = trim((string) ($config['openrouter_api_key'] ?? ''));
        if ($key !== '') {
            return $key;
        }

        return trim((string) config('services.openrouter.api_key', ''));
    }

    public function isConfigured(): bool
    {
        return $this->getApiKey() !== '';
    }

    public function getVisionModel(): string
    {
        $config = $this->configService->getConfig();
        $model = trim((string) ($config['openrouter_model'] ?? ''));
        if ($model !== '') {
            return $model;
        }

        return trim((string) config('services.openrouter.payment_vision_model', 'google/gemini-2.5-flash'))
            ?: 'google/gemini-2.5-flash';
    }

    public function getChatModel(): string
    {
        $config = $this->configService->getConfig();
        $model = trim((string) ($config['openrouter_chat_model'] ?? ''));
        if ($model !== '') {
            return $model;
        }

        return trim((string) config('services.openrouter.chat_model', 'google/gemini-2.5-flash'))
            ?: 'google/gemini-2.5-flash';
    }

    public function chatJson(string $prompt, string $feature, array $options = []): array
    {
        $messages = [];
        $system = trim((string) ($options['system'] ?? ''));
        if ($system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];

        $primary = trim((string) ($options['model'] ?? '')) ?: $this->getChatModel();
        $models = $options['models'] ?? [$primary, 'google/gemini-2.5-flash', 'openai/gpt-4o-mini'];

        return $this->executeWithFallback($models, $messages, 'chat', $feature, $options);
    }

    public function visionJson(
        string $prompt,
        string $base64OrDataUrl,
        string $mimeType,
        string $feature,
        array $options = []
    ): array {
        $dataUrl = str_starts_with($base64OrDataUrl, 'data:')
            ? $base64OrDataUrl
            : "data:{$mimeType};base64,{$base64OrDataUrl}";

        $messages = [];
        $system = trim((string) ($options['system'] ?? ''));
        if ($system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }
        $messages[] = [
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => $prompt],
                ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]],
            ],
        ];

        $primary = trim((string) ($options['model'] ?? '')) ?: $this->getVisionModel();
        $models = $options['models'] ?? [$primary, 'google/gemini-2.5-flash', 'openai/gpt-4o-mini'];

        return $this->executeWithFallback($models, $messages, 'vision', $feature, $options);
    }

    public function getMonitoringSummary(int $days = 7): array
    {
        $days = max(1, min(90, $days));

        try {
            if (!Schema::hasTable('ai_usage_logs')) {
                return $this->emptySummary($days);
            }
        } catch (\Throwable) {
            return $this->emptySummary($days);
        }

        $since = now()->subDays($days);
        $baseQuery = AiUsageLog::query()->where('created_at', '>=', $since);

        $totalCalls = (clone $baseQuery)->count();
        $successCalls = (clone $baseQuery)->where('status', 'success')->count();
        $errorCalls = (clone $baseQuery)->where('status', 'error')->count();
        $promptTokens = (int) (clone $baseQuery)->sum('prompt_tokens');
        $completionTokens = (int) (clone $baseQuery)->sum('completion_tokens');
        $totalTokens = (int) (clone $baseQuery)->sum('total_tokens');
        $totalCostUsd = round((float) (clone $baseQuery)->sum('cost_usd'), 6);
        $avgDurationMs = $totalCalls > 0 ? (int) round((float) (clone $baseQuery)->avg('duration_ms')) : 0;

        $byFeature = (clone $baseQuery)
            ->selectRaw('feature, COUNT(*) as calls, SUM(CASE WHEN status = "success" THEN 1 ELSE 0 END) as success_calls, SUM(CASE WHEN status = "error" THEN 1 ELSE 0 END) as error_calls, COALESCE(SUM(total_tokens), 0) as total_tokens, COALESCE(SUM(cost_usd), 0) as cost_usd')
            ->groupBy('feature')
            ->orderByDesc('calls')
            ->get()
            ->map(fn ($row) => [
                'feature' => $row->feature,
                'calls' => (int) $row->calls,
                'success_calls' => (int) $row->success_calls,
                'error_calls' => (int) $row->error_calls,
                'total_tokens' => (int) $row->total_tokens,
                'cost_usd' => round((float) $row->cost_usd, 6),
            ])
            ->values()
            ->all();

        $byModel = (clone $baseQuery)
            ->selectRaw('model, COUNT(*) as calls, SUM(CASE WHEN status = "error" THEN 1 ELSE 0 END) as error_calls, COALESCE(SUM(total_tokens), 0) as total_tokens')
            ->groupBy('model')
            ->orderByDesc('calls')
            ->get()
            ->map(fn ($row) => [
                'model' => $row->model ?: '-',
                'calls' => (int) $row->calls,
                'error_calls' => (int) $row->error_calls,
                'total_tokens' => (int) $row->total_tokens,
            ])
            ->values()
            ->all();

        $recentErrors = (clone $baseQuery)
            ->where('status', 'error')
            ->latest('id')
            ->limit(8)
            ->get(['id', 'feature', 'mode', 'model', 'error_message', 'duration_ms', 'created_at'])
            ->map(fn ($row) => [
                'id' => $row->id,
                'feature' => $row->feature,
                'mode' => $row->mode,
                'model' => $row->model,
                'error_message' => $row->error_message,
                'duration_ms' => (int) $row->duration_ms,
                'created_at' => $row->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'days' => $days,
            'configured' => $this->isConfigured(),
            'chat_model' => $this->getChatModel(),
            'vision_model' => $this->getVisionModel(),
            'total_calls' => $totalCalls,
            'success_calls' => $successCalls,
            'error_calls' => $errorCalls,
            'success_rate' => $totalCalls > 0 ? round(($successCalls / $totalCalls) * 100, 1) : 100.0,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $totalTokens,
            'total_cost_usd' => $totalCostUsd,
            'avg_duration_ms' => $avgDurationMs,
            'by_feature' => $byFeature,
            'by_model' => $byModel,
            'recent_errors' => $recentErrors,
        ];
    }

    private function executeWithFallback(
        array $models,
        array $messages,
        string $mode,
        string $feature,
        array $options
    ): array {
        $apiKey = $this->getApiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'data' => null,
                'raw_text' => null,
                'model' => null,
                'error' => 'OpenRouter API key belum dikonfigurasi.',
                'usage' => [],
            ];
        }

        $candidateModels = array_values(array_unique(array_filter(array_map(
            fn ($m) => trim((string) $m),
            $models
        ))));

        if (empty($candidateModels)) {
            $candidateModels = [$mode === 'vision' ? $this->getVisionModel() : $this->getChatModel()];
        }

        $timeout = (int) ($options['timeout'] ?? ($mode === 'vision' ? 35 : 22));
        $temperature = (float) ($options['temperature'] ?? 0.2);
        $maxTokens = (int) ($options['max_tokens'] ?? 900);
        $meta = is_array($options['meta'] ?? null) ? $options['meta'] : [];

        $lastError = 'OpenRouter gagal merespons.';

        foreach ($candidateModels as $model) {
            $startedAt = microtime(true);
            $payload = [
                'model' => $model,
                'messages' => $messages,
                'temperature' => $temperature,
                'max_tokens' => $maxTokens,
            ];

            if (!str_contains($model, ':free') && ($options['json_mode'] ?? true)) {
                $payload['response_format'] = ['type' => 'json_object'];
            }

            try {
                $response = Http::timeout($timeout)
                    ->withOptions(HttpTrust::options())
                    ->withHeaders([
                        'Authorization' => 'Bearer ' . $apiKey,
                        'HTTP-Referer' => config('app.url', 'https://rumahkitanet.my.id'),
                        'X-Title' => config('app.name', 'Rumah Kita Network Billing'),
                        'Content-Type' => 'application/json',
                    ])
                    ->post(self::ENDPOINT, $payload);

                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

                if (!$response->successful()) {
                    $errBody = (string) $response->json('error.message', $response->body());
                    $lastError = 'HTTP ' . $response->status() . ': ' . mb_substr(trim($errBody), 0, 240);
                    $this->recordUsage($feature, $mode, $model, 'error', [], $durationMs, $lastError, $meta);
                    continue;
                }

                $json = $response->json();
                $rawText = $this->extractMessageText($json['choices'][0]['message']['content'] ?? '');
                $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
                $parsed = $this->decodeJsonObject($rawText);

                if (!is_array($parsed) && ($options['require_json'] ?? true)) {
                    $lastError = 'Respons OpenRouter bukan JSON valid.';
                    $this->recordUsage($feature, $mode, $model, 'error', $usage, $durationMs, $lastError, $meta);
                    continue;
                }

                $this->recordUsage($feature, $mode, $model, 'success', $usage, $durationMs, null, $meta);

                return [
                    'ok' => true,
                    'data' => $parsed,
                    'raw_text' => $rawText,
                    'model' => $model,
                    'error' => null,
                    'usage' => $usage,
                ];
            } catch (\Throwable $e) {
                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                $lastError = mb_substr($e->getMessage(), 0, 240);
                $this->recordUsage($feature, $mode, $model, 'error', [], $durationMs, $lastError, $meta);
                Log::warning('OpenRouterService exception', [
                    'feature' => $feature,
                    'mode' => $mode,
                    'model' => $model,
                    'error' => $lastError,
                ]);
            }
        }

        return [
            'ok' => false,
            'data' => null,
            'raw_text' => null,
            'model' => end($candidateModels) ?: null,
            'error' => $lastError,
            'usage' => [],
        ];
    }

    private function extractMessageText(mixed $content): string
    {
        if (is_string($content)) {
            return trim($content);
        }

        if (is_array($content)) {
            $parts = [];
            foreach ($content as $item) {
                if (is_array($item) && isset($item['text'])) {
                    $parts[] = (string) $item['text'];
                } elseif (is_string($item)) {
                    $parts[] = $item;
                }
            }

            return trim(implode("\n", $parts));
        }

        return '';
    }

    private function decodeJsonObject(string $rawText): ?array
    {
        if ($rawText === '') {
            return null;
        }

        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $rawText) ?? $rawText;
        $clean = trim($clean);

        $decoded = json_decode($clean, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/\{.*\}/s', $clean, $matches)) {
            $decoded = json_decode($matches[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    private function recordUsage(
        string $feature,
        string $mode,
        ?string $model,
        string $status,
        array $usage,
        int $durationMs,
        ?string $errorMessage,
        array $meta
    ): void {
        try {
            if (!Schema::hasTable('ai_usage_logs')) {
                return;
            }

            $promptTokens = (int) ($usage['prompt_tokens'] ?? 0);
            $completionTokens = (int) ($usage['completion_tokens'] ?? 0);
            $totalTokens = (int) ($usage['total_tokens'] ?? ($promptTokens + $completionTokens));
            $costUsd = isset($usage['cost']) && is_numeric($usage['cost']) ? (float) $usage['cost'] : null;

            AiUsageLog::create([
                'feature' => mb_substr($feature, 0, 64),
                'mode' => $mode,
                'model' => $model ? mb_substr($model, 0, 120) : null,
                'status' => $status,
                'prompt_tokens' => max(0, $promptTokens),
                'completion_tokens' => max(0, $completionTokens),
                'total_tokens' => max(0, $totalTokens),
                'cost_usd' => $costUsd,
                'duration_ms' => max(0, $durationMs),
                'error_message' => $errorMessage ? mb_substr($errorMessage, 0, 1000) : null,
                'meta' => empty($meta) ? null : $meta,
            ]);
        } catch (\Throwable) {
            // Jangan gagalkan alur utama jika logging AI gagal.
        }
    }

    private function emptySummary(int $days): array
    {
        return [
            'days' => $days,
            'configured' => $this->isConfigured(),
            'chat_model' => $this->getChatModel(),
            'vision_model' => $this->getVisionModel(),
            'total_calls' => 0,
            'success_calls' => 0,
            'error_calls' => 0,
            'success_rate' => 100.0,
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'total_tokens' => 0,
            'total_cost_usd' => 0.0,
            'avg_duration_ms' => 0,
            'by_feature' => [],
            'by_model' => [],
            'recent_errors' => [],
        ];
    }
}
