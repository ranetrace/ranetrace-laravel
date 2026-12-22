<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

/**
 * What the API said when it was asked whether it takes the ingest key. Only
 * Accepted, Refused and Missing say something about the key itself.
 */
enum KeyAnswer: string
{
    case Accepted = 'accepted';
    case Refused = 'refused';
    case Missing = 'missing';
    case Throttled = 'throttled';
    case Unreachable = 'unreachable';
    case Unexpected = 'unexpected';
    case NotChecked = 'not_checked';
}
