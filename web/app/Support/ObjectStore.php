<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Content-addressed blobs in S3-compatible storage (Garage, ADR-0010): `tests/<sha256>`.
 * Only what the platform needs (PUT, HEAD, GET), signed with AWS Signature V4. The same signing is
 * implemented in judge-worker; both are checked against one independently computed vector.
 */
final class ObjectStore
{
    public function __construct(
        private readonly Http $http,
        private readonly string $endpoint,
        private readonly string $region,
        private readonly string $bucket,
        private readonly string $keyId,
        private readonly string $secret,
    ) {}

    public static function sha256(string $bytes): string
    {
        return hash('sha256', $bytes);
    }

    /** Stores the bytes under their hash (idempotent) and returns the hash. */
    public function put(string $bytes): string
    {
        $sha = self::sha256($bytes);
        if ($this->exists($sha)) {
            return $sha;
        }
        $response = $this->request('PUT', $sha, $bytes);
        if (! $response->successful()) {
            throw new RuntimeException("object store PUT tests/{$sha}: HTTP {$response->status()}");
        }

        return $sha;
    }

    public function exists(string $sha): bool
    {
        $status = $this->request('HEAD', $sha)->status();
        if ($status === 200) {
            return true;
        }
        if ($status === 404) {
            return false;
        }
        throw new RuntimeException("object store HEAD tests/{$sha}: HTTP {$status}");
    }

    /** Returns the bytes after checking their hash. */
    public function get(string $sha): string
    {
        $response = $this->request('GET', $sha);
        if (! $response->successful()) {
            throw new RuntimeException("object store GET tests/{$sha}: HTTP {$response->status()}");
        }
        $body = $response->body();
        if (self::sha256($body) !== $sha) {
            throw new RuntimeException("object store GET tests/{$sha}: content hash mismatch");
        }

        return $body;
    }

    /**
     * Signature V4 headers for a path-style request.
     *
     * @return array<string, string>
     */
    public function sign(string $method, string $path, string $payloadHash, int $time): array
    {
        $amzDate = gmdate('Ymd\THis\Z', $time);
        $date = substr($amzDate, 0, 8);
        $host = (string) preg_replace('#^https?://#', '', rtrim($this->endpoint, '/'));
        $canonical = implode("\n", [
            $method, $path, '',
            "host:{$host}", "x-amz-content-sha256:{$payloadHash}", "x-amz-date:{$amzDate}", '',
            'host;x-amz-content-sha256;x-amz-date', $payloadHash,
        ]);
        $scope = "{$date}/{$this->region}/s3/aws4_request";
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonical)]);
        $key = hash_hmac('sha256', $date, 'AWS4'.$this->secret, true);
        $key = hash_hmac('sha256', $this->region, $key, true);
        $key = hash_hmac('sha256', 's3', $key, true);
        $key = hash_hmac('sha256', 'aws4_request', $key, true);
        $signature = hash_hmac('sha256', $toSign, $key);

        return [
            'x-amz-date' => $amzDate,
            'x-amz-content-sha256' => $payloadHash,
            'Authorization' => "AWS4-HMAC-SHA256 Credential={$this->keyId}/{$scope}, "
                ."SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature={$signature}",
        ];
    }

    private function request(string $method, string $sha, string $body = ''): Response
    {
        if (preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
            throw new RuntimeException('not a sha256');
        }
        $path = "/{$this->bucket}/tests/{$sha}";
        $payloadHash = $method === 'PUT' ? hash('sha256', $body) : 'UNSIGNED-PAYLOAD';
        $request = $this->http->withHeaders($this->sign($method, $path, $payloadHash, time()))->timeout(30);
        $url = rtrim($this->endpoint, '/').$path;

        return match ($method) {
            'PUT' => $request->withBody($body, 'application/octet-stream')->put($url),
            'HEAD' => $request->head($url),
            default => $request->get($url),
        };
    }
}
