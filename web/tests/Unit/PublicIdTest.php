<?php

declare(strict_types=1);

use App\Support\PublicId;

it('renders 128 random bits as 26 Crockford base32 characters', function () {
    $id = PublicId::generate();
    expect($id)->toHaveLength(26)->and(PublicId::isValid($id))->toBeTrue();
    // 130 bits of room for 128 bits: the first character carries 3 bits, so it is 0..7.
    expect($id[0])->toBeIn(str_split('01234567'));
});

it('never uses the letters I, L, O, U', function () {
    $all = implode('', array_map(fn () => PublicId::generate(), range(1, 200)));
    expect($all)->not->toMatch('/[ILOU]/');
});

it('does not repeat in a large sample', function () {
    $ids = array_map(fn () => PublicId::generate(), range(1, 5000));
    expect(array_unique($ids))->toHaveCount(5000);
});

it('rejects malformed ids', function (string $bad) {
    expect(PublicId::isValid($bad))->toBeFalse();
})->with(['', 'short', str_repeat('0', 25), str_repeat('I', 26), str_repeat('a', 26)]);
