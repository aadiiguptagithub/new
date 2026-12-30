<?php

namespace App\Domain\Boq;

interface QuotationTransport
{
    public function ready(): bool;

    public function send(array $snapshot, string $url, string $pdf, string $reference): void;
}
