<?php

namespace App\Domain\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class AiProviderClient
{
    /**
     * Send a strictly system-scoped completion request to Google AI Studio (Gemini),
     * ChatGPT (OpenAI), DeepSeek (dl.new or official), or any OpenAI-compatible endpoint.
     *
     * @param  array{provider: string, protocol: string, base_url: string, model: string, api_key: string, source?: string, tenant_id?: int|null}  $runtime
     * @param  list<array{ask: string, answer: string}>  $before  what was said before in this conversation, oldest first
     * @return array{reply: string, model: string, latency_ms: int}
     */
    public function ask(array $runtime, string $systemInstruction, string $userPrompt, array $before = []): array
    {
        $pinnedIp = app(AiConnectionStore::class)->assertSafePublicHttpsUrl($runtime['base_url']);
        $host = strtolower(trim((string) (parse_url($runtime['base_url'], PHP_URL_HOST) ?? ''), '[]'));
        $started = hrtime(true);
        $timeout = max(5, min(90, (int) config('ai.timeout_seconds', 45)));
        $maxTokens = max(256, min(4096, (int) config('ai.max_output_tokens', 2800)));

        if ($runtime['protocol'] === 'gemini') {
            $reply = $this->callGeminiNative($runtime, $systemInstruction, $userPrompt, $timeout, $maxTokens, $host, $pinnedIp, $before);
        } else {
            $reply = $this->callOpenAiCompatible($runtime, $systemInstruction, $userPrompt, $timeout, $maxTokens, $host, $pinnedIp, $before);
        }

        $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);

        return [
            'reply' => $reply,
            'model' => $runtime['model'],
            'latency_ms' => $latencyMs,
        ];
    }

    /**
     * Every request to a provider goes through here: a refusal, a timeout and an answer that never comes become one
     * exception that knows the reason, and the tokens of an answer are counted for the company.
     *
     * @param  array{provider: string, protocol: string, base_url: string, model: string, api_key: string, source?: string, tenant_id?: int|null}  $runtime
     * @param  callable(): Response  $request
     * @param  list<int>  $allowed  refusals the caller has its own words for
     */
    private function send(array $runtime, callable $request, array $allowed = []): Response
    {
        try {
            $response = $request();
        } catch (ConnectionException $error) {
            throw AiProviderException::fromConnection($error, $runtime);
        }
        if (! $response->successful()) {
            $refusal = AiProviderException::fromResponse($response, $runtime);
            if (in_array($response->status(), $allowed, true) && ! in_array($refusal->reason, [AiProviderException::KEY, AiProviderException::CREDIT, AiProviderException::TOO_LONG], true)) {
                throw new RuntimeException('Current AI provider ('.$runtime['provider'].') audio file upload support nahi karta. Live "Record voice" use karein, ya Settings → AI Connect mein Google Gemini / OpenAI connect karein.');
            }

            throw $refusal;
        }
        $tokens = $response->json('usage.total_tokens') ?? $response->json('usageMetadata.totalTokenCount');
        if (is_int($tokens) && $tokens > 0 && ($runtime['tenant_id'] ?? 0) > 0) {
            app(AiCompanyControl::class)->count((int) $runtime['tenant_id'], 0, $tokens);
        }

        return $response;
    }

    /**
     * @param  array{provider: string, protocol: string, base_url: string, model: string, api_key: string, source?: string, tenant_id?: int|null}  $runtime
     * @param  list<array{ask: string, answer: string}>  $before
     */
    private function callOpenAiCompatible(
        array $runtime,
        string $systemInstruction,
        string $userPrompt,
        int $timeout,
        int $maxTokens,
        string $host,
        ?string $pinnedIp,
        array $before = [],
    ): string {
        $endpoint = rtrim($runtime['base_url'], '/').'/chat/completions';
        $messages = [['role' => 'system', 'content' => $systemInstruction]];
        foreach ($before as $turn) {
            $messages[] = ['role' => 'user', 'content' => $turn['ask']];
            $messages[] = ['role' => 'assistant', 'content' => $turn['answer']];
        }
        $messages[] = ['role' => 'user', 'content' => $userPrompt];

        $response = $this->send($runtime, fn (): Response => $this->httpClient($timeout, $host, $pinnedIp)
            ->withToken($runtime['api_key'])
            ->post($endpoint, [
                'model' => $runtime['model'],
                'messages' => $messages,
                'temperature' => 0.2,
                'max_tokens' => $maxTokens,
            ]));

        $content = $response->json('choices.0.message.content');
        if (is_array($content)) {
            $parts = [];
            foreach ($content as $part) {
                if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $parts[] = $part['text'];
                }
            }
            $content = implode("\n", $parts);
        }

        if (! is_string($content) || trim($content) === '') {
            throw AiProviderException::because($response->json('choices.0.finish_reason') === 'content_filter' ? AiProviderException::REFUSED : AiProviderException::EMPTY, $runtime);
        }

        return trim($content);
    }

    /**
     * @param  array{provider: string, protocol: string, base_url: string, model: string, api_key: string, source?: string, tenant_id?: int|null}  $runtime
     * @param  list<array{ask: string, answer: string}>  $before
     */
    private function callGeminiNative(
        array $runtime,
        string $systemInstruction,
        string $userPrompt,
        int $timeout,
        int $maxTokens,
        string $host,
        ?string $pinnedIp,
        array $before = [],
    ): string {
        $modelSlug = ltrim($runtime['model'], '/');
        if (! str_starts_with($modelSlug, 'models/')) {
            $modelSlug = 'models/'.$modelSlug;
        }
        $endpoint = rtrim($runtime['base_url'], '/').'/'.$modelSlug.':generateContent';
        $contents = [];
        foreach ($before as $turn) {
            $contents[] = ['role' => 'user', 'parts' => [['text' => $turn['ask']]]];
            $contents[] = ['role' => 'model', 'parts' => [['text' => $turn['answer']]]];
        }
        $contents[] = ['role' => 'user', 'parts' => [['text' => $userPrompt]]];

        $response = $this->send($runtime, fn (): Response => $this->httpClient($timeout, $host, $pinnedIp)
            ->withHeaders(['x-goog-api-key' => $runtime['api_key']])
            ->post($endpoint, [
                'systemInstruction' => [
                    'parts' => [
                        ['text' => $systemInstruction],
                    ],
                ],
                'contents' => $contents,
                'generationConfig' => [
                    'temperature' => 0.2,
                    'maxOutputTokens' => $maxTokens,
                ],
            ]));

        $parts = $response->json('candidates.0.content.parts');
        $texts = [];
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $texts[] = $part['text'];
                }
            }
        }

        $joined = trim(implode("\n", $texts));
        if ($joined === '') {
            throw $this->emptyGemini($response, $runtime);
        }

        return $joined;
    }

    /** @param  array{provider: string, protocol: string, base_url: string, model: string, api_key: string, source?: string, tenant_id?: int|null}  $runtime */
    private function emptyGemini(Response $response, array $runtime): AiProviderException
    {
        $refused = $response->json('promptFeedback.blockReason') !== null || in_array($response->json('candidates.0.finishReason'), ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'RECITATION'], true);

        return AiProviderException::because($refused ? AiProviderException::REFUSED : AiProviderException::EMPTY, $runtime);
    }

    private function httpClient(int $timeout, string $host = '', ?string $pinnedIp = null): PendingRequest
    {
        $client = Http::timeout($timeout)->connectTimeout(8)->withoutRedirecting()->acceptJson();
        $options = [];

        $options['progress'] = static function (int|float $dlTotal, int|float $dlNow): void {
            if ($dlNow > 2_097_152 || $dlTotal > 2_097_152) {
                throw new RuntimeException('AI provider response exceeded maximum allowed size.');
            }
        };
        if ($pinnedIp !== null && $host !== '' && filter_var($host, FILTER_VALIDATE_IP) === false && defined('CURLOPT_RESOLVE')) {
            $formattedIp = str_contains($pinnedIp, ':') ? '['.$pinnedIp.']' : $pinnedIp;
            $options['curl'] = [CURLOPT_RESOLVE => [$host.':443:'.$formattedIp]];
        }

        if (! ini_get('curl.cainfo') && ! ini_get('openssl.cafile')) {
            $candidates = [
                base_path('../.tools/php/cacert.pem'),
                'C:/xampp/apache/bin/curl-ca-bundle.crt',
                'C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt',
                'C:/Program Files/Git/usr/ssl/certs/ca-bundle.crt',
            ];
            foreach ($candidates as $bundle) {
                if (is_file($bundle)) {
                    $options['verify'] = $bundle;
                    break;
                }
            }
        }

        return $client->withOptions($options);
    }

    /**
     * Transcribe an uploaded or recorded audio clip into clean site-visit remark text using
     * Google AI Studio (Gemini native audio) or OpenAI-compatible Whisper transcription.
     *
     * @param  array{provider: string, protocol: string, base_url: string, model: string, api_key: string, source?: string, tenant_id?: int|null}  $runtime
     * @return array{transcript: string, model: string, latency_ms: int}
     */
    public function transcribeAudio(array $runtime, string $audioBytes, string $mimeType, string $filename = 'voice-note.webm'): array
    {
        $pinnedIp = app(AiConnectionStore::class)->assertSafePublicHttpsUrl($runtime['base_url']);
        $host = strtolower(trim((string) (parse_url($runtime['base_url'], PHP_URL_HOST) ?? ''), '[]'));
        $started = hrtime(true);
        $timeout = max(15, min(90, (int) config('ai.timeout_seconds', 45)));

        if ($runtime['protocol'] === 'gemini') {
            $modelSlug = ltrim($runtime['model'], '/');
            if (! str_starts_with($modelSlug, 'models/')) {
                $modelSlug = 'models/'.$modelSlug;
            }
            $endpoint = rtrim($runtime['base_url'], '/').'/'.$modelSlug.':generateContent';
            $instruction = 'Transcribe this interior design site-visit voice note accurately into clean, concise English or Hinglish remark text (keep numbers, measurements, room names, materials, and budgets exact). Return only the transcribed remark text with no preamble or quotes.';

            $response = $this->send($runtime, fn (): Response => $this->httpClient($timeout, $host, $pinnedIp)
                ->withHeaders(['x-goog-api-key' => $runtime['api_key']])
                ->post($endpoint, [
                    'systemInstruction' => [
                        'parts' => [['text' => $instruction]],
                    ],
                    'contents' => [
                        [
                            'role' => 'user',
                            'parts' => [
                                ['text' => 'Transcribe this site-visit audio remark cleanly.'],
                                [
                                    'inlineData' => [
                                        'mimeType' => $mimeType,
                                        'data' => base64_encode($audioBytes),
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'generationConfig' => [
                        'temperature' => 0.1,
                        'maxOutputTokens' => 1500,
                    ],
                ]), [400, 404, 405, 501]);

            $parts = $response->json('candidates.0.content.parts');
            $texts = [];
            if (is_array($parts)) {
                foreach ($parts as $part) {
                    if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                        $texts[] = $part['text'];
                    }
                }
            }
            $transcript = trim(implode("\n", $texts));
        } else {
            $endpoint = rtrim($runtime['base_url'], '/').'/audio/transcriptions';
            $response = $this->send($runtime, fn (): Response => $this->httpClient($timeout, $host, $pinnedIp)
                ->withToken($runtime['api_key'])
                ->attach('file', $audioBytes, $filename)
                ->post($endpoint, [
                    'model' => 'whisper-1',
                    'response_format' => 'json',
                ]), [400, 404, 405, 501]);
            $transcript = trim((string) ($response->json('text') ?? ''));
        }

        if ($transcript === '') {
            throw new RuntimeException('Aura AI could not detect speech in this audio clip.');
        }

        return [
            'transcript' => $transcript,
            'model' => $runtime['model'],
            'latency_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
        ];
    }

    /**
     * Execute a strictly JSON-structured multimodal (optional audio + text) request.
     *
     * @param  array{provider: string, protocol: string, base_url: string, model: string, api_key: string, source?: string, tenant_id?: int|null}  $runtime
     * @param  array{bytes: string, mime_type: string, filename?: string}|null  $inlineAudio
     * @return array{data: array<string, mixed>, model: string, latency_ms: int}
     */
    public function askStructuredJson(
        array $runtime,
        string $systemInstruction,
        string $userPrompt,
        ?array $inlineAudio = null,
    ): array {
        $pinnedIp = app(AiConnectionStore::class)->assertSafePublicHttpsUrl($runtime['base_url']);
        $host = strtolower(trim((string) (parse_url($runtime['base_url'], PHP_URL_HOST) ?? ''), '[]'));
        $started = hrtime(true);
        $timeout = max(15, min(90, (int) config('ai.timeout_seconds', 45)));

        if ($runtime['protocol'] === 'gemini') {
            $modelSlug = ltrim($runtime['model'], '/');
            if (! str_starts_with($modelSlug, 'models/')) {
                $modelSlug = 'models/'.$modelSlug;
            }
            $endpoint = rtrim($runtime['base_url'], '/').'/'.$modelSlug.':generateContent';
            $userParts = [['text' => $userPrompt]];
            if ($inlineAudio !== null) {
                $userParts[] = [
                    'inlineData' => [
                        'mimeType' => $inlineAudio['mime_type'],
                        'data' => base64_encode($inlineAudio['bytes']),
                    ],
                ];
            }

            $response = $this->send($runtime, fn (): Response => $this->httpClient($timeout, $host, $pinnedIp)
                ->withHeaders(['x-goog-api-key' => $runtime['api_key']])
                ->post($endpoint, [
                    'systemInstruction' => [
                        'parts' => [['text' => $systemInstruction]],
                    ],
                    'contents' => [
                        [
                            'role' => 'user',
                            'parts' => $userParts,
                        ],
                    ],
                    'generationConfig' => [
                        'temperature' => 0.1,
                        'maxOutputTokens' => 2400,
                        'responseMimeType' => 'application/json',
                    ],
                ]));

            $parts = $response->json('candidates.0.content.parts');
            $texts = [];
            if (is_array($parts)) {
                foreach ($parts as $part) {
                    if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                        $texts[] = $part['text'];
                    }
                }
            }
            $raw = trim(implode("\n", $texts));
            if ($raw === '') {
                throw $this->emptyGemini($response, $runtime);
            }
        } else {
            $effectivePrompt = $userPrompt;
            if ($inlineAudio !== null) {
                $transcribed = $this->transcribeAudio(
                    $runtime,
                    $inlineAudio['bytes'],
                    $inlineAudio['mime_type'],
                    $inlineAudio['filename'] ?? 'voice-command.webm'
                );
                $effectivePrompt .= "\n\nSPOKEN_AUDIO_TRANSCRIPT:\n".$transcribed['transcript'];
            }
            $raw = $this->callOpenAiCompatible($runtime, $systemInstruction, $effectivePrompt, $timeout, 2400, $host, $pinnedIp);
        }

        $cleaned = trim((string) preg_replace('/\A```(?:json)?\s*|\s*```\z/i', '', $raw));
        $decoded = json_decode($cleaned, true);
        if (! is_array($decoded)) {
            $firstBrace = strpos($cleaned, '{');
            $lastBrace = strrpos($cleaned, '}');
            if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
                $decoded = json_decode(substr($cleaned, $firstBrace, $lastBrace - $firstBrace + 1), true);
            }
        }

        if (! is_array($decoded)) {
            throw AiProviderException::because(AiProviderException::UNREADABLE, $runtime);
        }

        return [
            'data' => $decoded,
            'model' => $runtime['model'],
            'latency_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
        ];
    }
}
