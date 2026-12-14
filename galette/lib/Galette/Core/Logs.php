<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Galette\Debug\DebugBar;
use Throwable;
use WeakMap;

use function Safe\filemtime;
use function Safe\glob;
use function Safe\preg_replace;
use function Safe\realpath;
use function Safe\strtotime;
use function Safe\unlink;

/**
 * Logs
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Logs
{
    /**
     * Clean old logs (older than one month per default)
     */
    public static function cleanup(): void
    {
        $interval = strtotime('-1 month');
        $match = glob(
            realpath(GALETTE_LOGS_PATH) . '/*.log',
            GLOB_BRACE
        );

        foreach ($match as $logfile) {
            if (filemtime($logfile) <= $interval) {
                unlink($logfile);
            }
        }
    }

    /**
     * Exceptions already written to the log, to avoid repeating traces
     * when an exception is logged again while bubbling up
     *
     * @var ?WeakMap<Throwable, true>
     */
    private static ?WeakMap $logged = null;

    /**
     * Values to keep out of the messages of an exception chain
     *
     * @var ?WeakMap<Throwable, string[]>
     */
    private static ?WeakMap $hidden = null;

    /**
     * Shortest value to hide: shorter ones would mangle the messages
     */
    private const int HIDDEN_MIN_LENGTH = 4;

    /**
     * Databases truncate the values they quote, but never below this length
     */
    private const int HIDDEN_PREFIX_LENGTH = 32;

    /**
     * Log an exception with everything needed to understand it without debug mode:
     * class, location, previous exceptions chain, request and stack trace.
     *
     * When the exception (or one of its previous) has already been logged,
     * only a reminder line is written.
     *
     * Below WARNING (expected cases: bad user input, not found...), a single line
     * is written, and the exception is not marked as logged: it will be detailed
     * if it ends up as a real error.
     *
     * Values registered with hideValues() are removed from the messages.
     *
     * @param Throwable $e       Exception to log
     * @param string    $message Context message (what was being done)
     * @param int       $level   Analog log level
     */
    public static function exception(Throwable $e, string $message = '', int $level = Analog::ERROR): void
    {
        DebugBar::addException($e);

        $chain = [];
        $current = $e;
        do {
            $chain[] = $current;
        } while ($current = $current->getPrevious());

        $hidden = self::hiddenValues($chain);
        $headline = ($message !== '' ? $message . ' | ' : '') . self::message($e, $hidden);

        if ($level > Analog::WARNING) {
            $request = self::requestLine();
            Analog::log(
                $headline . ' (' . $e::class . ')' . ($request !== null ? ' | Request: ' . $request : ''),
                $level
            );
            return;
        }

        if (self::markLogged($chain)) {
            Analog::log(
                $headline . ' (' . $e::class . ', details already logged)',
                $level
            );
            return;
        }

        $lines = [$headline];
        foreach ($chain as $i => $current) {
            $lines[] = ($i === 0 ? 'Exception: ' : 'Caused by: ')
                . $current::class
                . ($i === 0 ? '' : ': ' . self::message($current, $hidden))
                . ' at ' . $current->getFile() . ':' . $current->getLine();
        }

        $request = self::requestLine();
        if ($request !== null) {
            $lines[] = 'Request: ' . $request;
        }

        $root = $chain[array_key_last($chain)];
        $lines[] = 'Stack trace' . (count($chain) > 1 ? ' (' . $root::class . ')' : '') . ':';
        $lines[] = self::trace($root);

        Analog::log(implode("\n", $lines), $level);
    }

    /**
     * Keep values out of the logged messages of an exception and of the exceptions wrapping it:
     * database errors may quote values of the failing query, which can hold passwords,
     * tokens or personal data. Hiding is language independent, the messages are not.
     *
     * @param Throwable    $e      Exception
     * @param array<mixed> $values Values to hide; only strings are, numbers or booleans are kept
     */
    public static function hideValues(Throwable $e, array $values): void
    {
        self::$hidden ??= new WeakMap();

        $strings = [];
        foreach ($values as $value) {
            if (is_string($value) && mb_strlen($value) >= self::HIDDEN_MIN_LENGTH) {
                $strings[] = $value;
            }
        }
        self::$hidden[$e] = array_merge(self::$hidden[$e] ?? [], $strings);
    }

    /**
     * Mark every exception of a chain as logged
     *
     * @param Throwable[] $chain Exceptions chain
     *
     * @return bool true if one of them was already logged
     */
    private static function markLogged(array $chain): bool
    {
        self::$logged ??= new WeakMap();

        $already_logged = false;
        foreach ($chain as $current) {
            if (isset(self::$logged[$current])) {
                $already_logged = true;
            }
            self::$logged[$current] = true;
        }
        return $already_logged;
    }

    /**
     * Values to hide from an exception chain, null when there is nothing to hide
     *
     * @param Throwable[] $chain Exceptions chain
     *
     * @return ?string[]
     */
    private static function hiddenValues(array $chain): ?array
    {
        $values = null;
        foreach ($chain as $current) {
            if (self::$hidden !== null && isset(self::$hidden[$current])) {
                $values = array_merge($values ?? [], self::$hidden[$current]);
            }
        }
        if ($values !== null) {
            //longest first, a value may contain another one
            usort($values, fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        }
        return $values;
    }

    /**
     * Exception message, without hidden values
     *
     * @param Throwable $e      Exception
     * @param ?string[] $hidden Values to hide, null when there is nothing to hide
     */
    private static function message(Throwable $e, ?array $hidden): string
    {
        $message = $e->getMessage();
        if ($hidden === null) {
            return $message;
        }

        //PostgreSQL quotes the failing part of the query, then a line with a caret under the error
        $message = preg_replace('/\R[^\n]*\R[ \t]*\^[ \t]*$/m', '', $message);

        foreach ($hidden as $value) {
            $message = str_replace($value, '***', $message);
            if (strlen($value) <= self::HIDDEN_PREFIX_LENGTH) {
                continue;
            }
            //value truncated by the database: hide what is quoted of it
            $prefix = substr($value, 0, self::HIDDEN_PREFIX_LENGTH);
            while (($pos = strpos($message, $prefix)) !== false) {
                $length = self::HIDDEN_PREFIX_LENGTH;
                $max = min(strlen($value), strlen($message) - $pos);
                while ($length < $max && $message[$pos + $length] === $value[$length]) {
                    ++$length;
                }
                $message = substr_replace(string: $message, replace: '***', offset: $pos, length: $length);
            }
        }

        return $message;
    }

    /**
     * Current HTTP request, without query string
     */
    private static function requestLine(): ?string
    {
        if (PHP_SAPI === 'cli' || !isset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'])) {
            return null;
        }

        return $_SERVER['REQUEST_METHOD'] . ' ' . explode('?', (string)$_SERVER['REQUEST_URI'])[0];
    }

    /**
     * Stack trace without call arguments, they may contain passwords or personal data
     *
     * @param Throwable $e Exception
     */
    private static function trace(Throwable $e): string
    {
        $lines = [];
        foreach ($e->getTrace() as $i => $frame) {
            $lines[] = sprintf(
                '#%d %s%s%s()',
                $i,
                isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? '?') . '): ' : '[internal function]: ',
                isset($frame['class']) ? $frame['class'] . ($frame['type'] ?? '::') : '',
                $frame['function']
            );
        }
        $lines[] = '#' . count($lines) . ' {main}';

        return implode("\n", $lines);
    }
}
