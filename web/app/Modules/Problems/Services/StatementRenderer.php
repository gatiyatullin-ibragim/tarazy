<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services;

use App\Modules\Problems\Services\Markdown\Math;
use App\Modules\Problems\Services\Markdown\MathParser;
use App\Modules\Problems\Services\Markdown\MathRenderer;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Statement Markdown → HTML (brief §9: "HTML из Markdown проходит строгую очистку"). Two layers:
 * 1. CommonMark escapes raw HTML and refuses unsafe links; formulas become `<span class="math">` with escaped TeX.
 * 2. An allow-list sanitizer keeps only the elements and attributes below, whatever layer 1 produced.
 * Headings move down one level: the page owns the only `<h1>`.
 */
final class StatementRenderer
{
    private ?MarkdownConverter $converter = null;

    private ?HtmlSanitizer $sanitizer = null;

    public function render(string $markdown): string
    {
        $html = $this->converter()->convert($markdown)->getContent();
        $html = (string) preg_replace_callback('#<(/?)h([1-5])\b#', fn (array $m): string => '<'.$m[1].'h'.((int) $m[2] + 1), $html);

        return $this->sanitizer()->sanitize($html);
    }

    private function converter(): MarkdownConverter
    {
        if ($this->converter === null) {
            $environment = new Environment([
                'html_input' => 'escape',
                'allow_unsafe_links' => false,
                'max_nesting_level' => 20,
                'renderer' => ['soft_break' => "\n"],
            ]);
            $environment->addExtension(new CommonMarkCoreExtension);
            $environment->addExtension(new TableExtension);
            $environment->addExtension(new StrikethroughExtension);
            $environment->addInlineParser(new MathParser, 100);
            $environment->addRenderer(Math::class, new MathRenderer);
            $this->converter = new MarkdownConverter($environment);
        }

        return $this->converter;
    }

    private function sanitizer(): HtmlSanitizer
    {
        if ($this->sanitizer === null) {
            $config = (new HtmlSanitizerConfig)
                ->allowElement('p')->allowElement('br')->allowElement('hr')
                ->allowElement('h2')->allowElement('h3')->allowElement('h4')->allowElement('h5')->allowElement('h6')
                ->allowElement('strong')->allowElement('em')->allowElement('del')->allowElement('code')
                ->allowElement('pre')->allowElement('blockquote')->allowElement('ul')->allowElement('ol', ['start'])
                ->allowElement('li')->allowElement('table')->allowElement('thead')->allowElement('tbody')
                ->allowElement('tr')->allowElement('th', ['align'])->allowElement('td', ['align'])
                ->allowElement('span', ['class'])
                ->allowElement('a', ['href', 'title'])
                ->allowLinkSchemes(['https', 'http', 'mailto'])
                ->allowRelativeLinks(false)
                ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
                ->withMaxInputLength(500_000);
            $this->sanitizer = new HtmlSanitizer($config);
        }

        return $this->sanitizer;
    }
}
