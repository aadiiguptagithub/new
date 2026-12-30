<?php

namespace App\Domain\WhatsApp;

use App\Domain\Integrations\MetaGraph;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** The only place that talks to the WhatsApp bridge, the program that holds the numbers linked with a QR code. */
class BridgeClient
{
    public const DOWN = 'The WhatsApp link service does not answer. Try again in a minute, or tell the person who runs your server.';

    private const MAX_AGE = 300;

    /** A server without a bridge simply offers no QR code. */
    public static function configured(): bool
    {
        $url = (string) config('whatsapp.bridge_url');
        $host = (string) parse_url($url, PHP_URL_HOST);
        $private = in_array($host, ['127.0.0.1', 'localhost'], true);

        return strlen(self::secret()) >= 32 && (parse_url($url, PHP_URL_SCHEME) === 'https' || ($private && parse_url($url, PHP_URL_SCHEME) === 'http'));
    }

    /** @return list<array{id: string, state: string, linked: bool, phone: string|null, name: string|null}> */
    public function sessions(): array
    {
        // An older bridge does not say whether a phone was linked. Then every session counts as linked, so none is removed by mistake.
        return array_map(static fn (array $session): array => $session + ['linked' => true, 'phone' => null, 'name' => null], $this->call('GET', '/sessions')->json('sessions') ?? []);
    }

    /** @return array{state: string, qr: string|null} */
    public function show(string $session): array
    {
        $answer = $this->call('GET', '/sessions/'.$session);
        $qr = $answer->json('qr');

        return ['state' => (string) $answer->json('state'), 'qr' => is_string($qr) && preg_match('#\Adata:image/png;base64,[A-Za-z0-9+/=]+\z#', $qr) === 1 ? $qr : null];
    }

    public function start(string $session): void
    {
        $this->call('PUT', '/sessions/'.$session);
    }

    /** Also removes the link on the phone. Returns false when the bridge could not be reached. */
    public function remove(string $session): bool
    {
        try {
            $this->call('DELETE', '/sessions/'.$session);
        } catch (GraphFailure $failure) {
            return $failure->graphCode === 404;
        }

        return true;
    }

    /**
     * Sends a message in Meta's format. The same reference never reaches the customer twice.
     *
     * @param  array<string, mixed>  $content
     * @param  array{path: string, mime: string, name: string}|null  $file
     */
    public function send(string $session, string $reference, ?string $phone, ?string $userId, array $content, ?array $file): string
    {
        $type = (string) $content['type'];
        $message = ['ref' => $reference, 'type' => $type] + ($phone !== null ? ['to' => $phone] : ['recipient' => (string) $userId])
            + array_filter(['text' => $content[$type][$type === 'text' ? 'body' : 'caption'] ?? null], filled(...));
        if ($file !== null) {
            $message['file'] = ['mime' => $file['mime'], 'name' => $file['name'], 'data' => base64_encode((string) file_get_contents($file['path']))];
        }
        $id = $this->call('POST', '/sessions/'.$session.'/messages', $message, 45)->json('id');

        return is_string($id) && $id !== '' ? $id : throw new GraphFailure('WhatsApp did not confirm this message. Try again.');
    }

    /** @return array{mime: string, bytes: int} */
    public function download(string $session, string $file, string $target, int $maximum): array
    {
        $answer = $this->call('GET', '/sessions/'.$session.'/files/'.rawurlencode($file), null, 60);
        $body = $answer->body();
        if ($body === '' || strlen($body) > $maximum || file_put_contents($target, $body) === false) {
            throw new GraphFailure('This file is too large to keep here. Open it in WhatsApp on a phone.');
        }

        return ['mime' => strtolower(trim($answer->header('X-File-Type'))), 'bytes' => strlen($body)];
    }

    /** True when a call to this app really comes from the bridge and is not an old one played again. */
    public static function signed(string $time, string $given, string $method, string $path, string $body): bool
    {
        return self::configured() && preg_match('/\A\d{10}\z/', $time) === 1 && abs(now()->timestamp - (int) $time) <= self::MAX_AGE
            && hash_equals(self::signature($time, $method, $path, $body), $given);
    }

    public static function signature(string $time, string $method, string $path, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $time."\n".$method."\n".$path."\n".$body, self::secret());
    }

    /** @param  array<string, mixed>|null  $data */
    private function call(string $method, string $path, ?array $data = null, int $timeout = 15): Response
    {
        if (! self::configured()) {
            throw new GraphFailure('Linking with a QR code is not set up on this server.');
        }
        $body = $data === null ? '' : json_encode($data, JSON_THROW_ON_ERROR);
        $time = (string) now()->timestamp;
        $http = Http::timeout($timeout)->connectTimeout(4)->withoutRedirecting()->withOptions(MetaGraph::tlsOptions())
            ->withHeaders(['X-Bridge-Time' => $time, 'X-Bridge-Signature' => self::signature($time, $method, $path, $body)]);
        if ($body !== '') {
            $http->withBody($body, 'application/json');
        }
        try {
            $answer = $http->send($method, rtrim((string) config('whatsapp.bridge_url'), '/').$path);
        } catch (ConnectionException) {
            throw new GraphFailure(self::DOWN, temporary: true);
        }
        if ($answer->successful()) {
            return $answer;
        }

        throw match ($answer->json('code')) {
            'not_connected' => new GraphFailure('This number is not connected to WhatsApp right now. It reconnects by itself. Try again in a minute.', temporary: true),
            'not_sent' => new GraphFailure('WhatsApp did not take this message. Try again.', temporary: true),
            'not_fetched' => new GraphFailure('The file could not be fetched from WhatsApp.', temporary: true),
            'too_large' => new GraphFailure('This file is too large to keep here. Open it in WhatsApp on a phone.'),
            'full' => new GraphFailure('This server has no room for another linked number.'),
            'unknown', 'no_file' => new GraphFailure('This is no longer available. Open it in WhatsApp on a phone.', 404),
            default => new GraphFailure(self::DOWN, $answer->status(), true),
        };
    }

    private static function secret(): string
    {
        return (string) config('whatsapp.bridge_secret');
    }
}
