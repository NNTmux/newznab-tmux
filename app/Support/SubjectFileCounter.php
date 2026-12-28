<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Use the same validated span for the declared file total and collection name.
 * The segment counter has already been removed by HeaderParser.
 */
final class SubjectFileCounter
{
    private const string PATTERN = '~"[^"]*"(*SKIP)(*F)|(?:[\[(]-?\s*|\s)(\d{1,5})(\s*/\s*|[\s_]of[\s_]|-)(\d{1,5})(?:\s*[\])]|(?=[\s:]|$))~i';

    /** @return array{filenumber:int,totalfiles:int}|null */
    public static function parse(string $subject): ?array
    {
        $match = self::find($subject);

        return $match === null ? null : ['filenumber' => $match[0], 'totalfiles' => $match[1]];
    }

    public static function strip(string $subject): string
    {
        $match = self::find($subject);

        return $match === null ? $subject : substr_replace($subject, ' ', $match[2], $match[3]);
    }

    /** @return array{int,int,int,int}|null File, total, byte offset and length */
    private static function find(string $subject): ?array
    {
        $offset = 0;
        while (preg_match(self::PATTERN, $subject, $m, PREG_OFFSET_CAPTURE, $offset)) {
            [$text, $start] = $m[0];
            $offset = $start + strlen($text);
            $file = (int) $m[1][0];
            $total = (int) $m[3][0];
            if ($total === 0 || $file > $total || ($m[2][0] === '-' && $file >= 1900 && $file <= 2099)) {
                continue;
            }

            return [$file, $total, $start, strlen($text)];
        }

        return null;
    }
}
