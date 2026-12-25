<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services\Markdown;

use InvalidArgumentException;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\CommonMark\Util\Xml;

final class MathRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): HtmlElement
    {
        if (! $node instanceof Math) {
            throw new InvalidArgumentException('not a Math node');
        }

        return new HtmlElement('span', ['class' => $node->display ? 'math math-display' : 'math'], Xml::escape($node->tex));
    }
}
