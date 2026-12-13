<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Qammaris App answered a member redemption request and changed nothing (MEMBER-02 step 4): a 4xx with the App's error
 * code, e.g. POINTS_INSUFFICIENT. Unlike a timeout or a 5xx, the App's state is known: it is what it was before.
 */
class QammarisAppRefused extends RuntimeException
{
    public function __construct(public readonly string $appCode, public readonly int $status)
    {
        parent::__construct('qammaris_app_refused');
    }
}
