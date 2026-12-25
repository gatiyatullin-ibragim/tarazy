<?php

declare(strict_types=1);

namespace App\Support;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;

/**
 * Validates messages crossing the PHP↔Rust boundary against contracts/v1 (the same schemas the contract
 * tests use). A message that fails is never applied.
 */
final class MessageValidator
{
    private ?Validator $validator = null;

    public function __construct(private readonly string $contractsDir) {}

    /** Returns null if valid, otherwise a short description of the first errors. */
    public function check(string $contract, mixed $data): ?string
    {
        $result = $this->validator()->validate($data, "urn:tarazy:contracts:v1:{$contract}");
        if ($result->isValid()) {
            return null;
        }
        $error = $result->error();
        if ($error === null) {
            return 'invalid';
        }

        return json_encode((new ErrorFormatter)->format($error, false), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function validator(): Validator
    {
        if ($this->validator !== null) {
            return $this->validator;
        }
        $files = glob($this->contractsDir.'/v1/*.schema.json') ?: [];
        if ($files === []) {
            throw new RuntimeException("no contract schemas in {$this->contractsDir}/v1");
        }
        $v = new Validator;
        $v->setMaxErrors(3);
        foreach ($files as $file) {
            $schema = json_decode((string) file_get_contents($file), false, flags: JSON_THROW_ON_ERROR);
            if (! is_object($schema) || ! isset($schema->{'$id'}) || ! is_string($schema->{'$id'})) {
                throw new RuntimeException("{$file} has no \$id");
            }
            $v->resolver()?->registerRaw($schema, $schema->{'$id'});
        }

        return $this->validator = $v;
    }
}
