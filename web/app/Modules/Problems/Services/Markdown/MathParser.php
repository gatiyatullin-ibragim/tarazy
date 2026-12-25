<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services\Markdown;

use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/** `$$…$$` (display) before `$…$` (inline, one line). `\$` is a literal dollar (CommonMark escape). */
final class MathParser implements InlineParserInterface
{
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('\$\$(?:[^$\\\\]|\\\\.)+?\$\$|\$(?:[^$\\\\\n]|\\\\.)+?\$');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $match = $inlineContext->getFullMatch();
        $display = str_starts_with($match, '$$');
        $tex = trim(substr($match, $display ? 2 : 1, $display ? -2 : -1));
        if ($tex === '') {
            return false;
        }
        $inlineContext->getCursor()->advanceBy($inlineContext->getFullMatchLength());
        $inlineContext->getContainer()->appendChild(new Math($tex, $display));

        return true;
    }
}
