<?php

namespace App\Lob;

use RuntimeException;

/** A Lob error. `transient` = worth retrying (rate limit, Lob down, network). Never carries the key. */
final class LobException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly bool $transient = false)
    {
        parent::__construct($message, $status);
    }
}
