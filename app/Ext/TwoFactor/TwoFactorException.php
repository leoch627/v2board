<?php

namespace App\Ext\TwoFactor;

/** User-facing two-factor error; the message is safe to show. */
class TwoFactorException extends \RuntimeException
{
    private $reason;

    public function __construct(string $message, string $reason = 'failed')
    {
        parent::__construct($message);
        $this->reason = $reason;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
