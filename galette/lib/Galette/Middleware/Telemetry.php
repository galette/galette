<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Middleware;

use DateInterval;
use Galette\Util\Telemetry as TelemetryData;
use Throwable;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Analog\Analog;
use Galette\Core\Logs;
use Safe\DateTime;

use function Safe\filemtime;
use function Safe\fclose;
use function Safe\fopen;
use function Safe\fwrite;

/**
 * Galette Slim telemetry middleware
 *
 * Telemetry is sent every week, once the page has been built, unless it has been
 * refused; what decides is in Galette\Util\Telemetry.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Telemetry
{
    /**
     * @param TelemetryData $telemetry Telemetry
     */
    public function __construct(private readonly TelemetryData $telemetry)
    {
    }

    /**
     * Middleware invokable class
     *
     * @param Request        $request PSR7 request
     * @param RequestHandler $handler Request response
     */
    public function __invoke(Request $request, RequestHandler $handler): Response
    {
        $response = $handler->handle($request);
        $telemetry = $this->telemetry;

        try {
            if (!$telemetry->isDue()) {
                return $response;
            }

            //one attempt a week, even when it fails
            $cfile = GALETTE_CACHE_DIR . 'telemetry.cache';
            if (file_exists($cfile)) {
                $tried = (new DateTime())->setTimestamp(filemtime($cfile));
                $retry = $tried->add(new DateInterval(TelemetryData::AUTO_INTERVAL));
                if (new DateTime() <= $retry) {
                    return $response;
                }
            }

            //create/update cache file
            $stream = fopen($cfile, 'w+');
            fwrite($stream, $telemetry->getSentDate());
            fclose($stream);

            //send telemetry data
            try {
                $telemetry->send(TelemetryData::TRIGGER_AUTO);
            } catch (Throwable $e) {
                Logs::exception($e, 'Unable to send telemetry data', Analog::INFO);
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to check telemetry expiry or write its cache file', Analog::WARNING);
        }
        return $response;
    }
}
