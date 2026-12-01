<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TrimStrings as Middleware;

class TrimStrings extends Middleware
{
    /**
     * The names of the attributes that should not be trimmed.
     *
     * @var array<int, string>
     */
   protected $except = [
    'current_password',
    'password',
    'password_confirmation',
    'payment_reference',
    ];

    /**
     * Bulk approval sends one reference per installment
     * (payment_references.<followup id>). Like payment_reference, these are
     * validated raw by PaymentReferenceInput and trimmed by the controller.
     */
    protected function transform($key, $value)
    {
        if (is_string($key) && strncmp($key, 'payment_references.', 19) === 0) {
            return $value;
        }

        return parent::transform($key, $value);
    }
}
