<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Contracts;

/** Brief 6.3. Priority between them is decided by the judge (docs/security/sandbox.md). */
enum Verdict: string
{
    case OK = 'OK';
    case WA = 'WA';
    case TLE = 'TLE';
    case MLE = 'MLE';
    case RE = 'RE';
    case CE = 'CE';
    case OLE = 'OLE';
    case SV = 'SV';
    case IE = 'IE';
}
