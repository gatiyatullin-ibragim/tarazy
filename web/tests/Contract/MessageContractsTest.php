<?php

declare(strict_types=1);

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/*
 * Every fixture in contracts/v1/fixtures is checked against its schema: valid ones must pass, invalid ones must fail.
 * The Rust contract test (phase 3) loads the same files, so both sides agree on every message.
 */

function contractsDir(): string
{
    foreach ([dirname(__DIR__, 3).'/contracts', '/contracts'] as $dir) {
        if (is_dir($dir.'/v1')) {
            return $dir;
        }
    }
    throw new RuntimeException('contracts/ not found next to web/ or at /contracts');
}

function contractValidator(): Validator
{
    $validator = new Validator;
    $validator->setMaxErrors(5);
    foreach (glob(contractsDir().'/v1/*.schema.json') ?: [] as $file) {
        $schema = json_decode((string) file_get_contents($file), false, flags: JSON_THROW_ON_ERROR);
        $validator->resolver()?->registerRaw($schema, $schema->{'$id'});
    }

    return $validator;
}

/** @return array<string, array{string, string}> */
function fixtures(string $expect): array
{
    $cases = [];
    foreach (glob(contractsDir()."/v1/fixtures/*/{$expect}/*.json") ?: [] as $file) {
        $message = basename(dirname($file, 2));
        $cases[$message.'/'.basename($file, '.json')] = ["urn:tarazy:contracts:v1:{$message}", $file];
    }

    return $cases;
}

it('has fixtures for every schema', function () {
    $schemas = array_map(fn ($f) => basename($f, '.schema.json'), glob(contractsDir().'/v1/*.schema.json') ?: []);
    foreach ($schemas as $s) {
        expect(glob(contractsDir()."/v1/fixtures/{$s}/valid/*.json"))->not->toBeEmpty()
            ->and(glob(contractsDir()."/v1/fixtures/{$s}/invalid/*.json"))->not->toBeEmpty();
    }
    expect($schemas)->toContain('judge-job', 'judge-result', 'judge-progress');
});

it('accepts the valid fixture', function (string $schemaId, string $file) {
    $result = contractValidator()->validate(json_decode((string) file_get_contents($file), false, flags: JSON_THROW_ON_ERROR), $schemaId);
    $errors = $result->error() ? json_encode((new ErrorFormatter)->format($result->error()), JSON_UNESCAPED_UNICODE) : '';
    expect($result->isValid())->toBeTrue("{$file}: {$errors}");
})->with(fixtures('valid'));

it('rejects the invalid fixture', function (string $schemaId, string $file) {
    $result = contractValidator()->validate(json_decode((string) file_get_contents($file), false, flags: JSON_THROW_ON_ERROR), $schemaId);
    expect($result->isValid())->toBeFalse("{$file} should be rejected");
})->with(fixtures('invalid'));
