<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * Cloudflare's published edge ranges, copied unchanged.
     *
     * Source: https://www.cloudflare.com/ips-v4 and https://www.cloudflare.com/ips-v6
     * Fetched: 2026-12-31. When Cloudflare changes the lists, update them here and nowhere else.
     */
    public const CLOUDFLARE_RANGES = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /** A web server or tunnel client on the same machine. */
    public const LOOPBACK_RANGES = ['127.0.0.0/8', '::1/128'];

    /**
     * The trusted proxies for the application. Forwarded headers from any other address are ignored.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies = [...self::CLOUDFLARE_RANGES, ...self::LOOPBACK_RANGES];

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO;
}
