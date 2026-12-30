<?php

namespace App\Domain\Boq;

/** A size, quantity or formula that cannot be used, with the form field the member has to correct. */
class MeasurementRefused extends \DomainException
{
    public function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    /**
     * A line needs a quantity to be priced.
     *
     * @param  array<string, mixed>  $result  what the costing engine worked out
     * @param  array<string, mixed>  $input  what was typed
     */
    public static function whenEmpty(array $result, array $input): void
    {
        if (bccomp((string) ($result['measured_quantity'] ?? '0'), '0', 4) > 0) {
            return;
        }
        $direct = ($input['method'] ?? 'manual') === 'manual';
        throw new self($direct ? 'Quantity: enter a number above 0.' : 'The sizes give a quantity of 0. Enter sizes above 0.',
            'rows.'.array_key_first($input['rows'] ?? [0 => []]).'.'.($direct ? 'Q' : 'L'));
    }
}
