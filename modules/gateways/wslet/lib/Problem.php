<?php

namespace Wslet\Whmcs;

/**
 * A payment that cannot start. The code picks the text the client sees,
 * the message is the full reason and is only shown in the Gateway Log.
 */
final class Problem extends \RuntimeException
{
    const UNAVAILABLE = 'unavailable';
    const BUSY = 'busy';
    const TOO_SMALL = 'too_small';
    const SUPPORT = 'support';
    const RETRY = 'retry';
    const EXPIRED = 'expired';
    const CHANGED = 'changed';

    private $notice;

    public function __construct(string $notice, string $message)
    {
        parent::__construct($message);
        $this->notice = $notice;
    }

    public function notice(): string
    {
        return $this->notice;
    }
}
