<?php

namespace App\Exceptions;

/** MEMBER-03: the points or vouchers picked at the checkout cannot be used as shown, so no order was made; the customer picks again. */
class CheckoutMemberRefused extends OnlineOrderRejected {}
