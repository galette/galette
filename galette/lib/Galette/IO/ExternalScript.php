<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use Analog\Analog;
use Galette\Core\Logs;
use Galette\Core\Preferences;
use Safe\Exceptions\CurlException;

use function Safe\curl_exec;
use function Safe\curl_init;
use function Safe\curl_setopt;
use function Safe\fclose;
use function Safe\fwrite;
use function Safe\json_encode;
use function Safe\proc_close;
use function Safe\proc_open;
use function Safe\stream_get_contents;

/**
 * External script call
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @deprecated 1.4.0 Webhooks replace the post contribution script, removed in 1.5
 */
class ExternalScript
{
    private string $protocol;
    private string $method;
    private string $uri;
    private bool $as_json = true;
    private string $output;

    /**
     * Main constructor
     *
     * @param Preferences $pref Galette preferences
     */
    public function __construct(Preferences $pref)
    {
        $uri = $pref->pref_new_contrib_script;
        [$protocol, ] = explode('://', $uri);

        if ($protocol == $uri) {
            Analog::log(
                'An URI must be specified',
                Analog::ERROR
            );
        }

        switch ($protocol) {
            case 'galette':
                $this->method = 'galette';
                $uri = $pref->getURL() . str_replace($protocol . '://', '/', $uri);
                $this->protocol = explode('://', $uri)[0];
                break;
            case 'file':
                $this->protocol = $protocol;
                $this->method = $protocol;
                break;
            case 'get':
            case 'post':
                $this->method = $protocol;
                $this->protocol = 'http';

                break;
            case 'gets':
            case 'posts':
                $this->method = trim($protocol, 's');
                $this->protocol = 'https';
                break;
            default:
                throw new \RuntimeException('Unknown protocol.');
        }

        Analog::log(
            static::class . ' instanced with method ' . $this->method
            . ' and protocol ' . $this->protocol,
            Analog::INFO
        );

        if ($protocol !== 'file') {
            $this->uri = str_replace(
                $protocol . '://',
                $this->protocol . '://',
                $uri
            );
        } elseif (file_exists($uri)) {
            $this->uri = str_replace(
                $protocol . '://',
                '',
                $uri
            );
        } else {
            throw new \RuntimeException(
                __METHOD__ . 'File ' . $uri . ' does not exists!'
            );
        }

        Analog::log(
            static::class . ' URI set to ' . $this->uri,
            Analog::INFO
        );
    }

    /**
     * Send data
     *
     * @param array<string,mixed> $params Array of params to send
     */
    public function send(array $params): bool
    {
        if (count($params) == 0) {
            throw new \RuntimeException(__METHOD__ . ': parameters are mandatory.');
        }

        $result = match ($this->method) {
            'get' => $this->sendGet($params),
            'galette', 'post' => $this->sendPost($params),
            'file' => $this->sendToFile($params),
            default => throw new \RuntimeException(
                __METHOD__ . ': unknown method ' . $this->method
            ),
        };

        Analog::log(
            __METHOD__ . ' result: ' . $result . "output:\n" . $this->output,
            Analog::DEBUG
        );

        return $result;
    }

    /**
     * Send data as GET request parameters
     *
     * @param array<string,mixed> $params Array of params to send
     */
    private function sendGet(array $params): bool
    {
        $uri = $this->uri;
        $ch = curl_init();
        if ($this->as_json === true) {
            $uri .= '?params=' . json_encode($params);
        } else {
            $url_params = http_build_query($params, 'galette_');
            $uri .= '?' . $url_params;
        }
        curl_setopt($ch, CURLOPT_URL, $uri);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, value: true);
        return $this->execute($ch);
    }

    /**
     * Send data as POST request fields
     *
     * @param array<string,mixed> $params Array of params to send
     */
    private function sendPost(array $params): bool
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->uri);
        curl_setopt($ch, CURLOPT_POST, (bool)count($params));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, value: true);
        if ($this->as_json === true) {
            curl_setopt(
                $ch,
                CURLOPT_POSTFIELDS,
                [
                    'params' => json_encode($params)
                ]
            );
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
        }
        return $this->execute($ch);
    }

    /**
     * Send data to a script standard input
     *
     * @param array<string,mixed> $params Array of params to send
     */
    private function sendToFile(array $params): bool
    {
        $uri = $this->uri;
        $this->output = '';
        if ($this->as_json === true) {
            $params = json_encode($params);
        } else {
            $imploded = '';
            foreach ($params as $k => $v) {
                $imploded .= ' ' . $k . '=' . $v;
            }
            $params = $imploded;
        }

        $descriptors = [
            0   => ['pipe', 'r'],
            1   => ['pipe', 'w'],
            2   => ['pipe', 'w']
        ];

        $process = proc_open(
            $uri,
            $descriptors,
            $pipes
        );
        try {
            fwrite($pipes[0], $params);
        } catch (\Throwable $e) {
            //a script that does not read its parameters may exit before
            //they are written: what it said still tells how it went
            Logs::exception($e, 'Parameters have not been sent to script ' . $uri, Analog::INFO);
        }
        fclose($pipes[0]);

        //get stdout, if any
        $output = stream_get_contents($pipes[1]);
        if (trim($output) !== '') {
            $this->output .= "\n\nStdOut:\n" . $output;
        }

        //get stderr, if any
        $errors = stream_get_contents($pipes[2]);
        if (trim($errors) !== '') {
            $this->output .= "\n\nStdErr:\n" . $errors;
        }

        //closes pipes and process
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return trim($this->output) === '';
    }

    /**
     * Get full output (only relevant is method is file)
     */
    public function getOutput(): string
    {
        return $this->output;
    }

    /**
     * Execute a cURL request
     *
     * A remote script that cannot be reached is a failure like any other; it
     * must not take down the caller.
     *
     * @param \CurlHandle $ch cURL handle
     */
    private function execute(\CurlHandle $ch): bool
    {
        try {
            $this->output = (string)curl_exec($ch);
        } catch (CurlException $e) {
            // no log: the error becomes the script output, that callers log
            $this->output = $e->getMessage();
            return false;
        }
        return (bool)$this->output;
    }
}
