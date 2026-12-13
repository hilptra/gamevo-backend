<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | List of trusted proxy IPv4/IPv6 addresses or CIDR ranges parsed from
    | TRUSTED_PROXIES. Defaults to null (fail-closed: trust no proxies).
    |
    */

    'proxies' => (static function (): ?array {
        $raw = env('TRUSTED_PROXIES');

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $isValidIpOrCidr = static function (string $entry): bool {
            if (! str_contains($entry, '/')) {
                return filter_var($entry, FILTER_VALIDATE_IP) !== false;
            }

            $parts = explode('/', $entry, 3);
            if (count($parts) !== 2) {
                return false;
            }

            [$ip, $prefix] = $parts;
            if (! preg_match('/^\d+$/', $prefix)) {
                return false;
            }

            $prefixLength = (int) $prefix;

            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $prefixLength >= 0 && $prefixLength <= 32;
            }

            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                return $prefixLength >= 0 && $prefixLength <= 128;
            }

            return false;
        };

        $entries = [];
        foreach (explode(',', $raw) as $part) {
            $candidate = trim($part);
            if ($candidate === '' || ! $isValidIpOrCidr($candidate)) {
                continue;
            }

            $entries[$candidate] = $candidate;
        }

        return $entries !== [] ? array_values($entries) : null;
    })(),

];
