<?php

declare(strict_types=1);

use App\Modules\Problems\Services\StatementRenderer;

/** Brief §9: HTML from Markdown passes strict sanitising. Each vector must come out inert. */
dataset('xss', [
    'script tag' => ['<script>alert(1)</script>'],
    'img onerror' => ['<img src=x onerror=alert(1)>'],
    'svg onload' => ['<svg onload=alert(1)>'],
    'javascript link' => ['[x](javascript:alert(1))'],
    'javascript link, encoded' => ['[x](jav&#x09;ascript:alert(1))'],
    'data link' => ['[x](data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==)'],
    'vbscript link' => ['[x](vbscript:msgbox(1))'],
    'autolink javascript' => ['<javascript:alert(1)>'],
    'image with javascript' => ['![x](javascript:alert(1))'],
    'raw iframe' => ['<iframe src="https://evil.example"></iframe>'],
    'style tag' => ['<style>body{display:none}</style>'],
    'inline style' => ['<p style="position:fixed">x</p>'],
    'html in math' => ['$<img src=x onerror=alert(1)>$'],
    'closing span in math' => ['$</span><script>alert(1)</script>$'],
    'attribute injection via title' => ['[x](https://e.example "a\" onmouseover=\"alert(1)")'],
    'form' => ['<form action="https://evil.example"><input name=p></form>'],
    'meta refresh' => ['<meta http-equiv="refresh" content="0;url=https://evil.example">'],
]);

it('renders no active content', function (string $markdown): void {
    $html = app(StatementRenderer::class)->render($markdown);
    expect($html)->not->toMatch('/<(script|img|svg|iframe|style|form|input|meta|object|embed)\b/i')
        ->not->toMatch('/\son[a-z]+\s*=/i')
        ->not->toMatch('/\sstyle\s*=/i')
        ->not->toMatch('/href\s*=\s*"\s*(javascript|data|vbscript):/i');
})->with('xss');

it('keeps formulas as escaped text in math spans', function (): void {
    $html = app(StatementRenderer::class)->render('Пусть $a_i < 10^9$ и $$\sum_{i=1}^n a_i$$, цена \$5.');
    expect($html)->toContain('<span class="math">a_i &lt; 10^9</span>')
        ->toContain('<span class="math math-display">\sum_{i&#61;1}^n a_i</span>')
        ->toContain('цена $5');
});

it('does not treat dollars in code as formulas', function (): void {
    expect(app(StatementRenderer::class)->render('`$x$` and'))->toContain('<code>$x$</code>');
});

it('moves headings below the page title and keeps tables and links', function (): void {
    $html = app(StatementRenderer::class)->render("# A\n\n## B\n\n| x | y |\n|---|--:|\n| 1 | 2 |\n\n[site](https://example.org)");
    expect($html)->toContain('<h2>A</h2>')->toContain('<h3>B</h3>')->toContain('<td align="right">2</td>')
        ->toContain('<a href="https://example.org" rel="noopener noreferrer nofollow">site</a>')
        ->not->toContain('<h1');
});

it('survives random input without errors (fuzz)', function (): void {
    $alphabet = ['$', '$$', '\\', '`', '*', '_', '[', ']', '(', ')', '<', '>', '&', '#', '|', '-', "\n", ' ', 'a', 'é', 'javascript:', '"', "'", '=', '<script>', '{', '}'];
    $renderer = app(StatementRenderer::class);
    mt_srand(20261226);
    for ($i = 0; $i < 300; $i++) {
        $s = '';
        for ($j = 0, $n = mt_rand(0, 80); $j < $n; $j++) {
            $s .= $alphabet[mt_rand(0, count($alphabet) - 1)];
        }
        $html = $renderer->render($s);
        expect($html)->not->toMatch('/<script|\son[a-z]+\s*=|href="javascript/i');
    }
});
