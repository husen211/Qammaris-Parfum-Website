<?php

namespace App\Exceptions;

/** MEMBER-03: the member's points and vouchers do not cover the whole order, and no way to pay the rest was chosen. */
class PaymentMethodMissing extends CheckoutChanged
{
    public function __construct()
    {
        parent::__construct('Pilih metode pembayaran.');
    }
}
