<?php

declare(strict_types=1);

namespace App\Services\Nzb;

use App\Models\UsenetGroup;
use SimpleXMLElement;

final class NzbPayloadValidator
{
    public const MAX_NFO_BYTES = 65535;

    private const DEFAULT_MAX_BYTES = 100 * 1024 * 1024;

    public static function maxBytes(): int
    {
        // The global XML helper is also used before Laravel bootstraps.
        if (! app()->bound('config')) {
            return self::DEFAULT_MAX_BYTES;
        }

        return max(1, (int) config('nntmux.nzb_max_bytes', self::DEFAULT_MAX_BYTES));
    }

    /**
     * Validate the structure consumed by the importer. Segment ordinals may be
     * absent, unordered or incomplete on posts that can be repaired with PAR2.
     */
    public static function parse(string $contents): SimpleXMLElement|false
    {
        if ($contents === '' || strlen($contents) > self::maxBytes()) {
            return false;
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET);
            if ($xml === false || strtolower($xml->getName()) !== 'nzb' || ! isset($xml->file[0])) {
                return false;
            }

            $totalBytes = 0;
            foreach ($xml->file as $file) {
                if (trim((string) $file['subject']) === '' || ! isset($file->segments->segment[0])
                    || ! self::hasGroup($file)) {
                    return false;
                }

                foreach ($file->segments->segment as $segment) {
                    $bytes = (string) $segment['bytes'];
                    $length = filter_var(ltrim($bytes, '0'), FILTER_VALIDATE_INT);
                    if (! ctype_digit($bytes) || $length === false || $length < 1 || $length > PHP_INT_MAX - $totalBytes
                        || trim((string) $segment) === '') {
                        return false;
                    }
                    $totalBytes += $length;
                }
            }

            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function hasGroup(SimpleXMLElement $file): bool
    {
        foreach ($file->groups->group ?? [] as $group) {
            if (UsenetGroup::isValidGroup(trim((string) $group)) !== false) {
                return true;
            }
        }

        return false;
    }
}
