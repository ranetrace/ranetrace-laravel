<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

/**
 * What {@see ReportingDiagnosis} found out about one part of the road to
 * Ranetrace. Unknown means there is no evidence either way, and is never a
 * guess in one direction.
 */
enum ReportingState: string
{
    case Ok = 'ok';
    case Fail = 'fail';
    case Unknown = 'unknown';
}
