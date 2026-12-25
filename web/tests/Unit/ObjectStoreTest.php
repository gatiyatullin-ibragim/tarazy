<?php

declare(strict_types=1);

use App\Support\ObjectStore;
use Illuminate\Http\Client\Factory;

/*
 * The SigV4 vector of contracts/v1/vectors, shared with judge/crates/worker (s3.rs), computed independently with Python: the PHP writer and the
 * Rust reader sign identically.
 */
it('signs a GET exactly like the judge worker', function (): void {
    $store = new ObjectStore(new Factory, 'http://garage:3900', 'garage', 'tarazy-tests', 'GK0123456789abcdef01234567', str_repeat('0', 64));
    $headers = $store->sign('GET', '/tarazy-tests/tests/abc', 'UNSIGNED-PAYLOAD', 1_798_103_703);
    $dir = is_dir(dirname(__DIR__, 3).'/contracts') ? dirname(__DIR__, 3).'/contracts' : '/contracts';
    $expected = trim((string) file_get_contents("{$dir}/v1/vectors/sigv4-get.txt"));

    expect($headers['x-amz-date'])->toBe('20261224T091503Z')
        ->and($headers['Authorization'])->toStartWith('AWS4-HMAC-SHA256 Credential=GK0123456789abcdef01234567/20261224/garage/s3/aws4_request, ')
        ->and($headers['Authorization'])->toEndWith("Signature={$expected}");
});
