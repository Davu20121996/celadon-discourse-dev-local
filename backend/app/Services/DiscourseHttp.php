<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class DiscourseHttp
{
    public static function client(string $forum): PendingRequest
    {
        $origin = rtrim((string) config('services.discourse.internal_url'), '/');
        if ($origin === '' && app()->runningUnitTests()) {
            return Http::baseUrl($forum)->withoutRedirecting();
        }

        // Only a Docker service name, never a public domain, URL path or proxy.
        if (! preg_match('#\Ahttp://[a-zA-Z0-9_-]+(?::[1-9][0-9]{0,4})?\z#', $origin)
            || parse_url($origin) === false) {
            throw new RuntimeException('Invalid DISCOURSE_INTERNAL_URL');
        }

        $port = parse_url($forum, PHP_URL_PORT);

        return Http::baseUrl($origin)->withoutRedirecting()->withOptions(['proxy' => ''])
            ->withHeaders([
                'Host' => parse_url($forum, PHP_URL_HOST).($port ? ':'.$port : ''),
                'X-Forwarded-Proto' => 'https',
            ]);
    }
}
