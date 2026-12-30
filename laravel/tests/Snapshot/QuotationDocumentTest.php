<?php

test('Q08 normalized commercial quotation text matches the reviewed golden and excludes internal costing', function () {
    $snapshot = [
        'company' => ['name' => 'Snapshot Studio', 'tagline' => 'Design with clarity', 'address' => 'Sample Avenue', 'email' => 'studio@example.test', 'phone' => '+910000000010', 'gstin' => 'SYNTHETIC-GST'],
        'number' => 'Q-2026-000001', 'date' => '2026-12-05', 'edition' => 1,
        'recipient' => ['name' => '<Client & Co>', 'email' => 'client@example.test', 'phone' => '+910000000011'],
        'title' => 'Living room estimate', 'charge_label' => 'Additional work',
        'lines' => [['room' => 'Living room', 'name' => 'Wall panel', 'specification' => 'Oak finish', 'quantity' => '2.0000', 'unit' => 'sqft',
            'amounts' => ['discount_minor' => 10000, 'tax_minor' => 34200, 'total_minor' => 224200, 'cost_minor' => 9854321, 'margin_minor' => 8765432]]],
        'totals' => ['subtotal_minor' => 200000, 'discount_minor' => 10000, 'taxable_minor' => 190000, 'tax_minor' => 34200, 'additional_charge_minor' => 5000, 'charge_tax_minor' => 900, 'grand_total_minor' => 230100],
    ];
    $html = view('workspace.quotations.document', compact('snapshot'))->render();
    expect($html)->not->toContain('<Client & Co>')->not->toContain('9854321')->not->toContain('8765432');
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
    $nodes = (new DOMXPath($document))->query('//article//text()');
    $text = implode(' ', array_map(fn ($node) => trim($node->textContent), iterator_to_array($nodes)));
    $normalized = preg_replace('/\s+/u', ' ', trim($text));
    $expected = trim(file_get_contents(__DIR__.'/goldens/quotation-document.txt'));
    expect($normalized)->toBe($expected);
});
