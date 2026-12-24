<?php

namespace Kinde\KindeSDK\Sdk\Utils;

use GuzzleHttp\Client;

/**
 * The HTTP client for calls to Kinde. Guzzle waits forever by default, so a stalled connection would hang the page.
 */
final class HttpClient
{
    /** Seconds to wait for a connection. */
    public const CONNECT_TIMEOUT = 5;

    /** Seconds to wait for the whole request, including connecting. */
    public const TIMEOUT = 15;

    public static function create(): Client
    {
        return new Client([
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'timeout' => self::TIMEOUT,
        ]);
    }
}
