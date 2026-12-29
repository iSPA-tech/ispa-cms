<?php

namespace App\Support;

/**
 * What the host name of a site says about who can reach it.
 */
final class SiteAddress
{
    /**
     * Whether a host is a development address: the own machine (`localhost`, loopback), a `*.localhost` or `*.test`
     * domain, or an address of a private network. Same rule as the hub; no readable host is not a development address.
     */
    public static function isDevelopment(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '') {
            return false;
        }
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_ends_with($host, '.localhost') || str_ends_with($host, '.test')) {
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
