<?php

namespace App\Domain\Ai;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * What was said before in one running conversation. The page keeps it as a sealed text and sends it back with the
 * next question: nothing is stored on the server, two open tabs are two conversations, and nobody can read or change
 * it on the way. It is only accepted from the same person in the same studio, with the same switch for client data.
 */
final class AiMemory
{
    /** Question and answer pairs, and the characters all of them may have together. */
    public const MAX_TURNS = 6;

    public const MAX_CHARACTERS = 8000;

    public const MAX_ANSWER = 1500;

    private const MINUTES = 240;

    /** The sealed text of the largest conversation, with room to spare. */
    public const MAX_SEALED = 60000;

    /**
     * @param  list<array{ask: string, answer: string}>  $turns  as the AI saw them, with stand-ins
     * @param  array<string, string>  $names  the stand-ins in them
     */
    private function __construct(private string $owner, public readonly array $turns = [], public readonly array $names = []) {}

    /** The conversation this sealed text holds, or a new one when it is missing, too old, changed or somebody else's. */
    public static function open(?string $sealed, string $panel, int $tenantId, int $userId, bool $shared): self
    {
        $owner = implode(':', [$panel, $tenantId, $userId, $shared ? 'shared' : 'private']);
        if ($sealed === null || $sealed === '') {
            return new self($owner);
        }
        try {
            $data = json_decode(Crypt::decryptString($sealed), true);
        } catch (DecryptException) {
            return new self($owner);
        }
        if (! is_array($data) || ($data['kind'] ?? null) !== 'ai-memory' || ($data['owner'] ?? null) !== $owner
            || (int) ($data['at'] ?? 0) < now()->subMinutes(self::MINUTES)->timestamp) {
            return new self($owner);
        }

        return new self($owner, array_values((array) $data['turns']), (array) $data['names']);
    }

    /** This conversation with one more question and answer, sealed for the page. The oldest ones go first. */
    public function seal(string $ask, string $answer, AiPrivacy $privacy): string
    {
        $turns = [...$this->turns, ['ask' => $ask, 'answer' => mb_substr($answer, 0, self::MAX_ANSWER)]];
        $turns = array_slice($turns, -self::MAX_TURNS);
        while (count($turns) > 1 && self::length($turns) > self::MAX_CHARACTERS) {
            array_shift($turns);
        }
        $all = json_encode($turns, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return Crypt::encryptString(json_encode(['kind' => 'ai-memory', 'owner' => $this->owner, 'at' => now()->timestamp, 'turns' => $turns,
            'names' => $privacy->used($all)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** @return list<string> what the person wrote before, with the stand-ins */
    public function asked(): array
    {
        return array_column($this->turns, 'ask');
    }

    /** @param  list<array{ask: string, answer: string}>  $turns */
    private static function length(array $turns): int
    {
        return array_sum(array_map(fn (array $turn): int => mb_strlen($turn['ask']) + mb_strlen($turn['answer']), $turns));
    }
}
