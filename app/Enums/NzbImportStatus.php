<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * NZB import result values used while processing imported NZB files.
 */
enum NzbImportStatus: string
{
    case Inserted = 'inserted';

    case Duplicate = 'duplicate';

    case Blacklisted = 'blacklisted';

    case NoGroup = 'nogroup';

    case Invalid = 'invalid';

    case Failed = 'failed';

    public function shouldDeletePayload(bool $delete, bool $deleteFailed): bool
    {
        return match ($this) {
            self::Inserted => $delete,
            self::Duplicate, self::Blacklisted, self::NoGroup => $delete || $deleteFailed,
            self::Invalid => $deleteFailed,
            self::Failed => false,
        };
    }
}
