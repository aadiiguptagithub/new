<?php

namespace App\Domain\Crm;

/** Where a lead stands on its hand-over to BOQ work, as the lead page and the call drawer show it. */
final readonly class BoqRequestState
{
    /**
     * @param  object|null  $open  the request that is open now
     * @param  object|null  $lastCancelled  the latest cancelled request, shown while no request is open
     * @param  bool  $listed  the lead is in the BOQ Builder list (through a request, or added there directly)
     * @param  string|null  $blocker  why a request cannot be sent right now
     * @param  bool  $needsConfirmation  the sender has to say how the client confirmed, because no approved visit recorded a yes
     * @param  bool  $hasBoq  a BOQ exists for the lead, so the request can no longer be cancelled
     * @param  array<string, mixed>|null  $visitAnswer  what the visitor recorded on site about the BOQ
     */
    public function __construct(
        public ?object $open,
        public ?object $lastCancelled,
        public bool $listed,
        public ?string $blocker,
        public bool $needsConfirmation,
        public bool $hasBoq,
        public ?array $visitAnswer,
    ) {}

    public function canSend(): bool
    {
        return $this->blocker === null;
    }

    public function canCancel(): bool
    {
        return $this->open !== null && ! $this->hasBoq;
    }
}
