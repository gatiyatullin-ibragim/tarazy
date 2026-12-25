<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services\Markdown;

use League\CommonMark\Node\Inline\AbstractInline;

/** A TeX formula: `$…$` inline or `$$…$$` displayed. Kept as text; the browser renders it as MathML. */
final class Math extends AbstractInline
{
    public function __construct(public readonly string $tex, public readonly bool $display)
    {
        parent::__construct();
    }
}
