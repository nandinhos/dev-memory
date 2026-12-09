<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Protocolos de API suportados pelo Motor de Curadoria.
 * Permite conectar provedores Anthropic, OpenAI-compatible, Google Gemini e Ollama
 * preservando a mesma camada de retry, validação de schema e reparo JSON.
 */
enum CurationProtocol: string
{
    case ANTHROPIC = 'anthropic';
    case OPENAI = 'openai';
    case GEMINI = 'gemini';
    case OLLAMA = 'ollama';

    public static function fromSafe(?string $value): self
    {
        if (! is_string($value) || trim($value) === '') {
            return self::ANTHROPIC;
        }

        return self::tryFrom(strtolower(trim($value))) ?? self::ANTHROPIC;
    }

    public function label(): string
    {
        return match ($this) {
            self::ANTHROPIC => 'Anthropic Messages (/v1/messages)',
            self::OPENAI => 'OpenAI Compatible (/chat/completions)',
            self::GEMINI => 'Google Gemini Native (:generateContent)',
            self::OLLAMA => 'Ollama Native (/api/chat)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::ANTHROPIC => 'Anthropic',
            self::OPENAI => 'OpenAI',
            self::GEMINI => 'Gemini',
            self::OLLAMA => 'Ollama',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::ANTHROPIC => 'bg-neo-yellow text-black',
            self::OPENAI => 'bg-neo-green text-black',
            self::GEMINI => 'bg-neo-teal text-black',
            self::OLLAMA => 'bg-black text-white',
        };
    }

    public function requiresApiKey(): bool
    {
        return $this !== self::OLLAMA;
    }

    public function authHint(): string
    {
        return match ($this) {
            self::ANTHROPIC => 'Header x-api-key + anthropic-version',
            self::OPENAI => 'Header Authorization: Bearer (OpenAI, OpenRouter, Groq, DeepSeek, Together, vLLM)',
            self::GEMINI => 'Header x-goog-api-key (Google AI Studio / Gemini API)',
            self::OLLAMA => 'Chave opcional (Bearer se houver proxy autenticado)',
        };
    }

    /**
     * Catálogo de presets rápidos para preenchimento em 1 clique no painel.
     *
     * @return list<array{id: string, label: string, protocol: string, base_url: string, model: string}>
     */
    public static function presets(): array
    {
        return [
            [
                'id' => 'opencode',
                'label' => 'OpenCode Go',
                'protocol' => self::ANTHROPIC->value,
                'base_url' => 'https://opencode.ai/inference/go/anthropic',
                'model' => 'beam-free',
            ],
            [
                'id' => 'anthropic',
                'label' => 'Anthropic',
                'protocol' => self::ANTHROPIC->value,
                'base_url' => 'https://api.anthropic.com',
                'model' => 'claude-sonnet-4-5',
            ],
            [
                'id' => 'minimax',
                'label' => 'MiniMax',
                'protocol' => self::ANTHROPIC->value,
                'base_url' => 'https://api.minimax.io/anthropic',
                'model' => 'MiniMax-M2.5',
            ],
            [
                'id' => 'openai',
                'label' => 'OpenAI',
                'protocol' => self::OPENAI->value,
                'base_url' => 'https://api.openai.com/v1',
                'model' => 'gpt-4o-mini',
            ],
            [
                'id' => 'openrouter',
                'label' => 'OpenRouter',
                'protocol' => self::OPENAI->value,
                'base_url' => 'https://openrouter.ai/api/v1',
                'model' => 'anthropic/claude-sonnet-4.5',
            ],
            [
                'id' => 'groq',
                'label' => 'Groq',
                'protocol' => self::OPENAI->value,
                'base_url' => 'https://api.groq.com/openai/v1',
                'model' => 'llama-3.3-70b-versatile',
            ],
            [
                'id' => 'deepseek',
                'label' => 'DeepSeek',
                'protocol' => self::OPENAI->value,
                'base_url' => 'https://api.deepseek.com/v1',
                'model' => 'deepseek-chat',
            ],
            [
                'id' => 'gemini',
                'label' => 'Google Gemini',
                'protocol' => self::GEMINI->value,
                'base_url' => 'https://generativelanguage.googleapis.com',
                'model' => 'gemini-2.5-flash',
            ],
            [
                'id' => 'ollama',
                'label' => 'Ollama',
                'protocol' => self::OLLAMA->value,
                'base_url' => 'https://ollama.seu-dominio.com',
                'model' => 'qwen2.5:14b',
            ],
        ];
    }

    public function resolveEndpoint(string $baseUrl, string $model): string
    {
        $base = rtrim(trim($baseUrl), '/');

        return match ($this) {
            self::ANTHROPIC => str_ends_with($base, '/v1/messages')
                ? $base
                : $base.'/v1/messages',

            self::OPENAI => match (true) {
                str_ends_with($base, '/chat/completions') => $base,
                (bool) preg_match('#(/v\d+[a-z0-9-]*|/openai)$#i', $base) => $base.'/chat/completions',
                default => $base.'/v1/chat/completions',
            },

            self::GEMINI => match (true) {
                str_contains($base, ':generateContent') => $base,
                (bool) preg_match('#/v\d+[a-z0-9-]*$#i', $base) => $base.'/models/'.rawurlencode($model).':generateContent',
                default => $base.'/v1beta/models/'.rawurlencode($model).':generateContent',
            },

            self::OLLAMA => str_ends_with($base, '/api/chat')
                ? $base
                : $base.'/api/chat',
        };
    }

    /**
     * Monta URL, headers e payload normalizados para o protocolo selecionado.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @return array{url: string, headers: array<string, string>, payload: array<string, mixed>}
     */
    public function buildRequest(
        string $baseUrl,
        string $apiKey,
        string $model,
        ?string $systemPrompt,
        array $messages,
        int $maxTokens = 6000,
        float $temperature = 0.1,
        bool $jsonMode = false,
    ): array {
        $url = $this->resolveEndpoint($baseUrl, $model);

        return match ($this) {
            self::ANTHROPIC => $this->buildAnthropicRequest($url, $apiKey, $model, $systemPrompt, $messages, $maxTokens, $temperature),
            self::OPENAI => $this->buildOpenAiRequest($url, $apiKey, $model, $systemPrompt, $messages, $maxTokens, $temperature),
            self::GEMINI => $this->buildGeminiRequest($url, $apiKey, $systemPrompt, $messages, $maxTokens, $temperature, $jsonMode),
            self::OLLAMA => $this->buildOllamaRequest($url, $apiKey, $model, $systemPrompt, $messages, $maxTokens, $temperature, $jsonMode),
        };
    }

    /**
     * Extrai o texto gerado da resposta JSON do provedor.
     *
     * @param  array<string, mixed>  $json
     */
    public function extractText(array $json): string
    {
        return match ($this) {
            self::ANTHROPIC => collect($json['content'] ?? [])
                ->where('type', 'text')
                ->pluck('text')
                ->implode(''),

            self::OPENAI => $this->extractOpenAiText($json),

            self::GEMINI => collect($json['candidates'][0]['content']['parts'] ?? [])
                ->pluck('text')
                ->filter(fn (mixed $v) => is_string($v))
                ->implode(''),

            self::OLLAMA => is_string($json['message']['content'] ?? null)
                ? $json['message']['content']
                : '',
        };
    }

    /**
     * Normaliza o bloco de uso de tokens retornado pelo provedor.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>|null
     */
    public function extractUsage(array $json): ?array
    {
        return match ($this) {
            self::ANTHROPIC, self::OPENAI => is_array($json['usage'] ?? null) ? $json['usage'] : null,

            self::GEMINI => is_array($json['usageMetadata'] ?? null)
                ? [
                    'input_tokens' => $json['usageMetadata']['promptTokenCount'] ?? null,
                    'output_tokens' => $json['usageMetadata']['candidatesTokenCount'] ?? null,
                    'total_tokens' => $json['usageMetadata']['totalTokenCount'] ?? null,
                ]
                : null,

            self::OLLAMA => (isset($json['prompt_eval_count']) || isset($json['eval_count']))
                ? [
                    'input_tokens' => $json['prompt_eval_count'] ?? null,
                    'output_tokens' => $json['eval_count'] ?? null,
                ]
                : null,
        };
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @return array{url: string, headers: array<string, string>, payload: array<string, mixed>}
     */
    private function buildAnthropicRequest(
        string $url,
        string $apiKey,
        string $model,
        ?string $systemPrompt,
        array $messages,
        int $maxTokens,
        float $temperature,
    ): array {
        $payload = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'temperature' => $temperature,
            'messages' => $messages,
        ];

        if ($systemPrompt !== null && $systemPrompt !== '') {
            $payload['system'] = $systemPrompt;
        }

        return [
            'url' => $url,
            'headers' => [
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                // OpenCode Go exige sessão estável (HTTP 400 MissingSessionID sem ela)
                // e User-Agent próprio; inofensivo nos demais endpoints Anthropic-compatible.
                'x-opencode-session' => 'devmemory-hub',
                'User-Agent' => 'devmemory-hub/1.0',
            ],
            'payload' => $payload,
        ];
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @return array{url: string, headers: array<string, string>, payload: array<string, mixed>}
     */
    private function buildOpenAiRequest(
        string $url,
        string $apiKey,
        string $model,
        ?string $systemPrompt,
        array $messages,
        int $maxTokens,
        float $temperature,
    ): array {
        $headers = [
            'User-Agent' => 'devmemory-hub/1.0',
        ];

        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer '.$apiKey;
        }

        $allMessages = $messages;
        if ($systemPrompt !== null && $systemPrompt !== '') {
            array_unshift($allMessages, ['role' => 'system', 'content' => $systemPrompt]);
        }

        return [
            'url' => $url,
            'headers' => $headers,
            'payload' => [
                'model' => $model,
                'max_tokens' => $maxTokens,
                'temperature' => $temperature,
                'messages' => $allMessages,
            ],
        ];
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @return array{url: string, headers: array<string, string>, payload: array<string, mixed>}
     */
    private function buildGeminiRequest(
        string $url,
        string $apiKey,
        ?string $systemPrompt,
        array $messages,
        int $maxTokens,
        float $temperature,
        bool $jsonMode,
    ): array {
        $headers = [
            'User-Agent' => 'devmemory-hub/1.0',
        ];

        if ($apiKey !== '') {
            $headers['x-goog-api-key'] = $apiKey;
        }

        $contents = array_map(static fn (array $m): array => [
            'role' => $m['role'] === 'assistant' ? 'model' : 'user',
            'parts' => [['text' => (string) $m['content']]],
        ], $messages);

        $generationConfig = [
            'temperature' => $temperature,
            'maxOutputTokens' => $maxTokens,
        ];

        if ($jsonMode) {
            $generationConfig['responseMimeType'] = 'application/json';
        }

        $payload = [
            'contents' => $contents,
            'generationConfig' => $generationConfig,
        ];

        if ($systemPrompt !== null && $systemPrompt !== '') {
            $payload['systemInstruction'] = [
                'parts' => [['text' => $systemPrompt]],
            ];
        }

        return [
            'url' => $url,
            'headers' => $headers,
            'payload' => $payload,
        ];
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @return array{url: string, headers: array<string, string>, payload: array<string, mixed>}
     */
    private function buildOllamaRequest(
        string $url,
        string $apiKey,
        string $model,
        ?string $systemPrompt,
        array $messages,
        int $maxTokens,
        float $temperature,
        bool $jsonMode,
    ): array {
        $headers = [
            'User-Agent' => 'devmemory-hub/1.0',
        ];

        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer '.$apiKey;
        }

        $allMessages = $messages;
        if ($systemPrompt !== null && $systemPrompt !== '') {
            array_unshift($allMessages, ['role' => 'system', 'content' => $systemPrompt]);
        }

        $payload = [
            'model' => $model,
            'stream' => false,
            'options' => [
                'temperature' => $temperature,
                'num_predict' => $maxTokens,
            ],
            'messages' => $allMessages,
        ];

        if ($jsonMode) {
            $payload['format'] = 'json';
        }

        return [
            'url' => $url,
            'headers' => $headers,
            'payload' => $payload,
        ];
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function extractOpenAiText(array $json): string
    {
        $content = $json['choices'][0]['message']['content'] ?? '';

        if (is_string($content)) {
            return $content;
        }

        if (is_array($content)) {
            return collect($content)
                ->map(fn (mixed $part) => is_array($part) ? (string) ($part['text'] ?? '') : (is_string($part) ? $part : ''))
                ->implode('');
        }

        return '';
    }
}
