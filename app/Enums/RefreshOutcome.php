<?php

namespace App\Enums;

enum RefreshOutcome: string
{
    /** Newer data was stored. */
    case Updated = 'updated';

    /** The stored revision is still the current one. */
    case Unchanged = 'unchanged';

    /** Newer data was already stored, so this response was ignored. */
    case Stale = 'stale';

    /** Too many earlier attempts ended without a result, so no call was made. */
    case Abandoned = 'abandoned';
}
