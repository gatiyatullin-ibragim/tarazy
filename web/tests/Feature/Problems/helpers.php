<?php

declare(strict_types=1);

use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Services\DemoProblems;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** An in-memory S3 bucket behind Http::fake: PUT stores, HEAD/GET read; requests must be signed. */
function fakeBucket(): ArrayObject
{
    $objects = new ArrayObject;
    Http::fake(function (Request $request) use ($objects) {
        expect($request->header('Authorization')[0] ?? '')->toStartWith('AWS4-HMAC-SHA256 Credential=');
        $key = basename(parse_url($request->url(), PHP_URL_PATH) ?: '');

        return match ($request->method()) {
            'PUT' => (function () use ($objects, $key, $request) {
                $objects[$key] = $request->body();

                return Http::response('', 200);
            })(),
            'HEAD' => Http::response('', isset($objects[$key]) ? 200 : 404),
            'GET' => isset($objects[$key]) ? Http::response($objects[$key], 200) : Http::response('', 404),
            default => Http::response('', 405),
        };
    });

    return $objects;
}

function unpublish(Problem $p): void
{
    $p->forceFill(['published_version_id' => null])->save();
}

/**
 * A zip in a temporary file built from path → bytes (and optional raw tweaks of the archive).
 *
 * @param  array<string, string>  $files
 * @param  null|Closure(ZipArchive): void  $tweak
 */
function zipOf(array $files, ?Closure $tweak = null): string
{
    $path = tempnam(sys_get_temp_dir(), 'pkg');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $bytes) {
        $zip->addFromString($name, $bytes);
    }
    if ($tweak !== null) {
        $tweak($zip);
    }
    $zip->close();

    return $path;
}

/** A small valid package (two-weights) as files. */
function demoFiles(string $slug = 'two-weights'): array
{
    return app(DemoProblems::class)->files($slug);
}

/** How many audit entries carry this action. */
function audits(string $action): int
{
    return DB::table('audit_log')->where('action', $action)->count();
}
