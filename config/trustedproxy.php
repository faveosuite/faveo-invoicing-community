<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | The proxy / load-balancer addresses the application sits behind. Laravel
    | only honours X-Forwarded-* headers (so request()->ip() is the visitor,
    | not the proxy) when the request comes from a trusted proxy. The guest
    | store and cart pick the currency from that IP.
    |
    | Accepted values for TRUSTED_PROXIES:
    |
    |   (unset / empty)  Trust loopback + private ranges, the default. Covers a
    |                    local reverse proxy (nginx) or a load balancer on a
    |                    private subnet.
    |
    |   "*"              Trust every upstream, e.g. behind Cloudflare. Use only
    |                    when the app is reachable exclusively through the
    |                    proxy; otherwise a client can fake X-Forwarded-For.
    |
    |   CSV of IPs/CIDRs Trust exactly these hops, e.g. "10.0.0.0/8,203.0.113.5".
    |                    List every hop (CDN + load balancer) or the chain stops early.
    |
    */
    'proxies' => env('TRUSTED_PROXIES'),

    /*
    | Other domains or IPs this site is opened by, comma-separated: a second domain, or the IP a load
    | balancer's health check calls. APP_URL's domain and its subdomains always work; anything else gets a 400.
    */
    'hosts' => env('TRUSTED_HOSTS'),
];
