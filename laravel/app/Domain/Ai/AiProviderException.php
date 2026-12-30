<?php

namespace App\Domain\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;

/** Why the AI service gave no usable answer: a reason AiFailure has words for, and the technical facts for the log. */
final class AiProviderException extends RuntimeException
{
    public const KEY = 'key';

    public const MODEL = 'model';

    public const CREDIT = 'credit';

    public const LIMIT = 'limit';

    public const TIMEOUT = 'timeout';

    public const UNREACHABLE = 'unreachable';

    public const AWAY = 'away';

    public const TOO_LONG = 'too_long';

    public const REFUSED = 'refused';

    public const NOT_ACCEPTED = 'not_accepted';

    public const EMPTY = 'empty';

    public const UNREADABLE = 'unreadable';

    /**
     * @param  array{provider: string, base_url: string, model: string, source?: string, ...}  $runtime
     */
    private function __construct(public readonly string $reason, private array $runtime, private string $detail, private ?int $status = null)
    {
        parent::__construct('AI service: '.$reason.($status === null ? '' : ' (HTTP '.$status.')'));
    }

    /** @param  array{provider: string, base_url: string, model: string, source?: string, ...}  $runtime */
    public static function because(string $reason, array $runtime, string $detail = ''): self
    {
        return new self($reason, $runtime, $detail);
    }

    /** @param  array{provider: string, base_url: string, model: string, source?: string, ...}  $runtime */
    public static function fromConnection(ConnectionException $error, array $runtime): self
    {
        $text = $error->getMessage();
        $timeout = preg_match('/cURL error 28|timed?\s?-?out/i', $text) === 1;

        return new self($timeout ? self::TIMEOUT : self::UNREACHABLE, $runtime, preg_match('/cURL error \d+/', $text, $found) === 1 ? $found[0] : 'no connection');
    }

    /** @param  array{provider: string, base_url: string, model: string, source?: string, ...}  $runtime */
    public static function fromResponse(Response $response, array $runtime): self
    {
        $status = $response->status();
        $error = $response->json('error');
        $error = is_array($error) ? $error : ['message' => is_string($error) ? $error : (is_string($response->json('message')) ? $response->json('message') : '')];
        $message = is_string($error['message'] ?? null) ? $error['message'] : '';
        $codes = implode(' ', array_filter([$error['code'] ?? null, $error['type'] ?? null, $error['status'] ?? null, $error['details'][0]['reason'] ?? null], 'is_scalar'));
        $all = Str::lower($codes.' '.$message);

        $reason = match (true) {
            preg_match('/api[ _]?key[ _](?:not[ _]valid|invalid|expired)|invalid[ _](?:api[ _]?key|authentication|token)|incorrect api key|unauthorized|authentication/', $all) === 1, $status === 401 => self::KEY,
            $status === 402, preg_match('/insufficient[ _](?:quota|balance|credit|funds)|billing|credit balance|exceeded your current quota/', $all) === 1 => self::CREDIT,
            $status === 429 => self::LIMIT,
            $status === 413, preg_match('/context[ _](?:length|window)|maximum context|too many tokens|token count|too long|request too large/', $all) === 1 => self::TOO_LONG,
            preg_match('/content[ _](?:filter|policy)|safety|moderation/', $all) === 1 => self::REFUSED,
            $status === 404, $status < 500 && preg_match('/model/', $all) === 1 => self::MODEL,
            $status === 403 => self::KEY,
            in_array($status, [408, 504, 524], true) => self::TIMEOUT,
            $status >= 500 => self::AWAY,
            default => self::NOT_ACCEPTED,
        };

        return new self($reason, $runtime, trim(Str::limit($codes, 120).' | '.self::withoutSecrets($message, (string) ($runtime['api_key'] ?? ''))), $status);
    }

    /** Whether the connection is the shared one of the app, which the studio cannot repair. */
    public function sharedConnection(): bool
    {
        return ($this->runtime['source'] ?? '') === 'platform_shared';
    }

    /**
     * For the log: facts about the connection, never the key, the question or anything of a client.
     *
     * @return array<string, int|string|null>
     */
    public function facts(): array
    {
        return [
            'reason' => $this->reason,
            'http_status' => $this->status,
            'provider' => (string) $this->runtime['provider'],
            'host' => (string) (parse_url((string) $this->runtime['base_url'], PHP_URL_HOST) ?: ''),
            'model' => (string) $this->runtime['model'],
            'connection' => (string) ($this->runtime['source'] ?? 'saved'),
            'tenant_id' => isset($this->runtime['tenant_id']) ? (int) $this->runtime['tenant_id'] : null,
            'detail' => $this->detail,
        ];
    }

    /** Services repeat the key or a part of the question in their error text, mostly between quotation marks. */
    private static function withoutSecrets(string $message, string $key): string
    {
        $text = AiText::clean($message, 2000);
        if ($key !== '') {
            $text = str_ireplace($key, '[key]', $text);
        }
        $text = (string) preg_replace(['/"[^"]*"|“[^”]*”|`[^`]*`|(?<![\p{L}])\'[^\']*\'/u', '/\b(?:sk|dl_sk|gsk|pk|key|AIza)[A-Za-z0-9_*.\-]{6,}/', '/\b[A-Za-z0-9_\-]{24,}\b/', '/:\s*[^:]*\*{3,}[^\s]*/'], ['…', '[key]', '[key]', ': [key]'], $text);

        return Str::limit((new AiPrivacy)->mask($text), 180);
    }
}
