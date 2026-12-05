<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class MiniAppR2
{
    public function configured(): bool
    {
        $settings = config('miniapp.r2');

        return preg_match('/\Ahttps:\/\/[a-z0-9]+(?:\.[a-z0-9-]+)?\.r2\.cloudflarestorage\.com\/?\z/', (string) $settings['endpoint'])
            && preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', (string) $settings['bucket'])
            && preg_match('/\A[A-Za-z0-9]+\z/', (string) $settings['key']) && filled($settings['secret']);
    }

    public function read(string $object): ?string
    {
        $response = $this->request('GET', $object);
        if ($response->notFound() && str_contains($response->body(), '<Code>NoSuchKey</Code>')) {
            return null;
        }

        return $this->requireSuccess($response)->body();
    }

    public function write(string $object, string $contents, string $type): void
    {
        $this->requireSuccess($this->request('PUT', $object, $contents, $type));
    }

    private function requireSuccess(Response $response): Response
    {
        if (! $response->successful()) {
            throw new RuntimeException('Mini App R2 returned HTTP '.$response->status());
        }

        return $response;
    }

    private function request(string $method, string $object, string $contents = '', ?string $type = null): Response
    {
        $settings = config('miniapp.r2');
        $origin = rtrim($settings['endpoint'], '/');
        $host = parse_url($origin, PHP_URL_HOST);
        $path = '/'.$settings['bucket'].'/'.implode('/', array_map('rawurlencode', explode('/', $object)));
        $time = now()->utc()->format('Ymd\THis\Z');
        $date = substr($time, 0, 8);
        $payloadHash = hash('sha256', $contents);
        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
        $canonicalHeaders = "host:{$host}\nx-amz-content-sha256:{$payloadHash}\nx-amz-date:{$time}\n";
        $canonicalRequest = implode("\n", [$method, $path, '', $canonicalHeaders, $signedHeaders, $payloadHash]);
        $scope = $date.'/auto/s3/aws4_request';
        $signingData = implode("\n", ['AWS4-HMAC-SHA256', $time, $scope, hash('sha256', $canonicalRequest)]);

        // Signature V4 for the R2 path-style endpoint.
        $signingKey = 'AWS4'.$settings['secret'];
        foreach ([$date, 'auto', 's3', 'aws4_request'] as $step) {
            $signingKey = hash_hmac('sha256', $step, $signingKey, true);
        }
        $signature = hash_hmac('sha256', $signingData, $signingKey);

        $client = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)->withHeaders([
            'Host' => $host,
            'X-Amz-Date' => $time,
            'X-Amz-Content-Sha256' => $payloadHash,
            'Authorization' => "AWS4-HMAC-SHA256 Credential={$settings['key']}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}",
        ]);
        if ($type !== null) {
            $client->withBody($contents, $type);
        }

        return $client->send($method, $origin.$path);
    }
}
