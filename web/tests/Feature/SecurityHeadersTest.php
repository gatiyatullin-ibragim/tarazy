<?php

declare(strict_types=1);

it('sends a strict content security policy without unsafe-inline', function () {
    $res = $this->get('/login');
    $csp = (string) $res->headers->get('Content-Security-Policy');
    expect($csp)->toContain("default-src 'self'")
        ->toContain("frame-ancestors 'none'")
        ->toContain("object-src 'none'")
        ->toMatch("/script-src 'self' 'nonce-[A-Za-z0-9]+'/")
        ->not->toContain('unsafe-inline')
        ->not->toContain('unsafe-eval');
    $res->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('puts the same nonce on the inline theme script', function () {
    $res = $this->get('/login');
    preg_match("/'nonce-([A-Za-z0-9]+)'/", (string) $res->headers->get('Content-Security-Policy'), $m);
    expect($res->getContent())->toContain('<script nonce="'.$m[1].'">');
});

it('answers the health check', function () {
    $this->get('/up')->assertOk();
});
