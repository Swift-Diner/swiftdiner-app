<?php

namespace App\Exceptions;

use RuntimeException;

/** Google confirmed the person, but no account can be opened for them. The sign-in page words each reason. */
class GoogleSignInRefused extends RuntimeException
{
    private function __construct(public readonly string $reason)
    {
        parent::__construct("Google sign-in refused: {$reason}");
    }

    public static function unconfirmedEmail(): self
    {
        return new self('unconfirmed');
    }

    public static function needsPassword(): self
    {
        return new self('password');
    }

    public static function unavailable(): self
    {
        return new self('unavailable');
    }
}
