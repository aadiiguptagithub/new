<?php

namespace App\Domain\WhatsApp\Jobs;

use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\BridgeClient;
use App\Domain\WhatsApp\Channels;
use App\Domain\WhatsApp\GraphClient;
use App\Domain\WhatsApp\GraphFailure;
use App\Domain\WhatsApp\LinkedNumbers;
use App\Domain\WhatsApp\MediaStore;
use App\Domain\WhatsApp\Messenger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Keeps a private copy of a file a customer sent. Meta deletes its own copy after some days. */
final class DownloadMedia implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 90;

    /** @var list<int> */
    public array $backoff = [30, 180];

    public function __construct(public int $tenantId, public int $messageId)
    {
        $this->onQueue('whatsapp');
    }

    public function handle(TenantContext $context, Channels $channels, GraphClient $graph, BridgeClient $bridge, MediaStore $files, Messenger $messenger): void
    {
        $context->set($this->tenantId);
        $target = tempnam(sys_get_temp_dir(), 'wa-');
        try {
            $message = $this->message();
            if ($message === null || $target === false) {
                return;
            }
            $channel = $channels->rows()->where('channel.id', $message->channel_id)->firstOrFail();
            $maximum = (int) config('whatsapp.download_bytes');
            if ($channel->type === LinkedNumbers::TYPE) {
                $media = $bridge->download($channel->phone_number_id, (string) $message->media_id, $target, $maximum);
            } else {
                $token = $channels->secrets($channel)['access_token'] ?? throw new GraphFailure('This number was disconnected before the file arrived.');
                $media = $graph->downloadMedia($token, (string) $message->media_id, $target, $maximum);
            }
            $kept = $files->keepReceived($target, $media['mime']);
            $name = Str::of(pathinfo((string) $message->media_name, PATHINFO_FILENAME))->replaceMatches('/[^\p{L}\p{N}._ ()-]+/u', '')->trim(' .')->limit(120, '')->value();
            DB::table('whatsapp_messages')->where('id', $message->id)->update([
                'media_state' => 'ready', 'media_path' => $kept['path'], 'media_mime' => $kept['mime'], 'media_size' => $media['bytes'],
                'media_name' => ($name !== '' ? $name : ucfirst($message->type)).'.'.pathinfo($kept['path'], PATHINFO_EXTENSION), 'updated_at' => now(),
            ]);
            $messenger->touch((int) $message->conversation_id);
        } catch (GraphFailure $failure) {
            if ($failure->temporary) {
                throw $failure;
            }
            $this->giveUp($failure->getMessage());
        } catch (EntitlementDenied) {
            $this->giveUp('Your storage is full, so this file was not kept. Open it in WhatsApp on a phone.');
        } finally {
            if (is_string($target)) {
                @unlink($target);
            }
            $context->clear();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->giveUp('The file could not be fetched from WhatsApp. Open it in WhatsApp on a phone.');
    }

    private function message(): ?object
    {
        return DB::table('whatsapp_messages as message')->join('whatsapp_conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
            ->where('message.tenant_id', $this->tenantId)->where('message.id', $this->messageId)->where('message.media_state', 'pending')
            ->first(['message.*', 'conversation.channel_id']);
    }

    private function giveUp(string $reason): void
    {
        $message = $this->message();
        if ($message !== null) {
            DB::table('whatsapp_messages')->where('id', $message->id)->update(['media_state' => 'failed', 'error' => Str::limit($reason, 290), 'updated_at' => now()]);
            DB::table('whatsapp_conversations')->where('id', $message->conversation_id)->update(['version' => DB::raw('version + 1')]);
        }
    }
}
