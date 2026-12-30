<?php

namespace App\Domain\WhatsApp;

use App\Domain\Integrations\MetaGraph;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** The only place that talks to Meta's WhatsApp Cloud API. Our own token travels in a header, never in an address. */
class GraphClient
{
    /** Files are only fetched from Meta's own servers. */
    private const MEDIA_HOSTS = ['fbsbx.com', 'fbcdn.net', 'whatsapp.net', 'facebook.com'];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function get(string $token, string $path, array $data = []): array
    {
        return $this->send(fn (PendingRequest $http): Response => $http->get($this->url($path), $data), $token);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function post(string $token, string $path, array $data = []): array
    {
        return $this->send(fn (PendingRequest $http): Response => $http->post($this->url($path), $data), $token);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function delete(string $token, string $path, array $data = []): array
    {
        return $this->send(fn (PendingRequest $http): Response => $http->delete($this->url($path).'?'.http_build_query($data)), $token);
    }

    /** Stores a file with Meta for sending. Returns its media id. */
    public function uploadMedia(string $token, string $phoneNumberId, string $path, string $mime, string $name): string
    {
        $answer = $this->send(fn (PendingRequest $http): Response => $http->timeout(45)
            ->attach('file', (string) file_get_contents($path), $name, ['Content-Type' => $mime])
            ->post($this->url($phoneNumberId.'/media'), ['messaging_product' => 'whatsapp', 'type' => $mime]), $token);

        return $this->text($answer, 'id');
    }

    /** Uploads the sample file of a template for Meta's reviewers. Returns the handle the template refers to. */
    public function uploadSample(string $token, string $appId, string $path, string $mime, string $name): string
    {
        $session = $this->post($token, $appId.'/uploads', ['file_name' => $name, 'file_length' => (int) filesize($path), 'file_type' => $mime]);
        $answer = $this->send(fn (PendingRequest $http): Response => $http->timeout(45)
            ->withHeaders(['Authorization' => 'OAuth '.$token, 'file_offset' => '0'])
            ->withBody((string) file_get_contents($path), $mime)
            ->post($this->url($this->text($session, 'id'))), null);

        return $this->text($answer, 'h');
    }

    /**
     * Saves a customer's file to $target.
     *
     * @return array{mime: string, bytes: int}
     */
    public function downloadMedia(string $token, string $mediaId, string $target, int $maximum): array
    {
        $media = $this->get($token, $mediaId);
        $url = $this->text($media, 'url');
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $known = array_filter(self::MEDIA_HOSTS, static fn (string $suffix): bool => $host === $suffix || str_ends_with($host, '.'.$suffix));
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || $known === []) {
            throw new GraphFailure('Meta gave an unexpected address for this file.');
        }
        if ((int) ($media['file_size'] ?? 0) > $maximum) {
            throw new GraphFailure('This file is too large to keep here. Open it in WhatsApp on a phone.');
        }
        try {
            $response = $this->http($token)->timeout(45)->withOptions(['sink' => $target,
                'progress' => static function ($total, $received) use ($maximum): int {
                    // Stops a file that turns out larger than Meta said.
                    return $received > $maximum ? 1 : 0;
                }])->get($url);
        } catch (ConnectionException) {
            throw new GraphFailure('The file could not be fetched from Meta.', temporary: true);
        }
        clearstatcache(true, $target);
        $bytes = is_file($target) ? (int) filesize($target) : 0;
        if (! $response->successful() || $bytes < 1 || $bytes > $maximum) {
            throw new GraphFailure('The file could not be fetched from Meta.', temporary: ! $response->successful());
        }

        return ['mime' => strtolower(trim(explode(';', (string) ($media['mime_type'] ?? ''))[0])), 'bytes' => $bytes];
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @return array<string, mixed>
     */
    private function send(callable $call, ?string $token): array
    {
        try {
            $response = $call($this->http($token));
        } catch (ConnectionException) {
            throw new GraphFailure('Meta did not answer. Check the internet connection, then try again.', temporary: true, uncertain: true);
        }
        $body = $response->json();
        if ($response->successful() && is_array($body) && ! isset($body['error'])) {
            return $body;
        }
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $code = (int) ($error['code'] ?? 0);
        $words = collect([$error['error_user_msg'] ?? null, $error['error_data']['details'] ?? null, $error['message'] ?? null])
            ->first(static fn ($text): bool => is_string($text) && trim($text) !== '');
        $temporary = $response->serverError() || $response->status() === 429 || in_array($code, [1, 2, 4, 80007, 130429, 131016, 131056], true);

        throw new GraphFailure(
            GraphFailure::explain($code) ?? ($words !== null ? 'Meta says: '.Str::limit(trim((string) $words), 220) : 'Meta could not do this right now. Try again in a few minutes.'),
            $code, $temporary, $response->serverError(),
        );
    }

    private function http(?string $token): PendingRequest
    {
        $http = Http::timeout(20)->connectTimeout(6)->withoutRedirecting()->acceptJson()->withOptions(MetaGraph::tlsOptions());

        return $token === null ? $http : $http->withToken($token);
    }

    private function url(string $path): string
    {
        return config('whatsapp.graph_url').'/'.config('whatsapp.graph_version').'/'.ltrim($path, '/');
    }

    /** @param  array<string, mixed>  $answer */
    private function text(array $answer, string $key): string
    {
        $value = $answer[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new GraphFailure('Meta sent an incomplete answer. Try again in a few minutes.');
        }

        return $value;
    }
}
