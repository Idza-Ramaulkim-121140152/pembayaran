<?php

namespace App\Support;

final class HttpTrust
{
    public static function options(): array
    {
        // On Windows, use the OS certificate store if PHP has no configured CA bundle.
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')
            && !ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
            return ['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]];
        }

        return [];
    }
}
