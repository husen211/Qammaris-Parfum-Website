<?php

namespace App\Exceptions;

/** Biteship gave no clear answer: the driver may be booked, or cancelled, after all. */
class CourierRequestUnanswered extends InvalidOrderTransition {}
