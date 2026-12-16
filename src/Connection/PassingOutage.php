<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Connection;

use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionClosedException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionFailedException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionTimedOutException;
use Throwable;

final class PassingOutage
{
    private const array LOGIN_COMMANDS = [
        'AUTHENTICATE',
        'LOGIN',
    ];

    public static function is(Throwable $exception): bool
    {
        return $exception instanceof ImapConnectionClosedException
            || $exception instanceof ImapConnectionFailedException
            || $exception instanceof ImapConnectionTimedOutException
            || self::isRefusedLogin($exception);
    }

    private static function isRefusedLogin(Throwable $exception): bool
    {
        return $exception instanceof ImapCommandException
            && in_array(strtoupper($exception->command()->command()), self::LOGIN_COMMANDS, true);
    }
}
