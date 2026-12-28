<?php

declare(strict_types=1);

namespace App\Support;

/** Extract an upload identity without changing the article subject used in NZBs. */
final class CollectionSubject
{
    public const int ARCHIVE = -50;

    public const int MEDIA = -51;

    public const int AUDIOBOOK = -52;

    public const int OPAQUE = -53;

    public const int ISOLATED = -54;

    private const string SUFFIX = '~^(?<stem>.+?)\.(?:(?:mkv|mp4|avi|m4v|ts|mov|wmv|webm)(?:\.\d{3,5})?|part\d+\.rar|rar|r\d{2,3}|(?:7z|zip)(?:\.\d{3,5})?|z\d{2,3}|\d{3}|nfo|sfv|srr|srs|nzb|jpe?g|png|gif|webp|par2|vol\d+[+-]\d+\.par2)$~iD';

    public static function normalize(string $subject): string
    {
        if (! str_contains($subject, '""')) {
            return $subject;
        }

        // Some posters append a second quoted field with the size of this file.
        return preg_replace('~^([^"]*"[^"]+\.(?:part\d+\.rar|rar|par2|7z\.\d+|nfo)")"\d+"(\s+yEnc)$~iD', '$1$2', $subject) ?? $subject;
    }

    /** @return array{id:int,name:string}|null */
    public static function protectedIdentity(string $subject): ?array
    {
        if (preg_match('~^([a-zA-Z0-9]{64}) yEnc$~D', $subject, $opaque)) {
            return ['id' => self::OPAQUE, 'name' => $opaque[1]];
        }
        if (stripos($subject, 'abook.link') === 0
            && preg_match('~^abook\.link[\s-]*"([^"]+)"[\s-]*(?:\d+(?:[.,]\d+)?\s*(?:[kmg]b|bytes?)[\s-]*)?yEnc$~iD', SubjectFileCounter::strip($subject), $book)) {
            $stem = self::stem($book[1]) ?? $book[1];

            return ['id' => self::AUDIOBOOK, 'name' => Utf8::clean($stem)];
        }

        return null;
    }

    /** @return array{id:int,name:string}|null */
    public static function parse(string $subject, string $group): ?array
    {
        if (! str_contains($subject, '.')) {
            return null;
        }
        $base = trim(SubjectFileCounter::strip($subject));
        if (! preg_match('~^(?:-\s*)?(?:"([^"]+)"|([^\s"]+))\s+(?:-\s+)?yEnc$~iD', $base, $m)) {
            return null;
        }
        $file = $m[1] !== '' ? $m[1] : $m[2];
        $stem = self::stem($file);
        if ($stem === null) {
            // Random extensions can distinguish unrelated articles. Keep the entire filename.
            if ($base !== $subject && preg_match('~^[a-zA-Z0-9_-]{8,}\.[a-zA-Z0-9]{2,6}$~D', $file)
                && ! preg_match('~\.(?:flac|lossless|mp3|music|sounds|abooks|audiobooks|e-?books?)\b~i', $group)) {
                return ['id' => self::ISOLATED, 'name' => $file];
            }

            return null;
        }
        // Numbered book bundles can contain several independent stems (book_1.nfo, book_2.nfo).
        if ($group === 'alt.binaries.ebooks' && preg_match('~^(.+)_([1-9]\d?)$~D', $stem, $volume)
            && (SubjectFileCounter::parse($subject)['totalfiles'] ?? 0) >= max(2, (int) $volume[2])) {
            $stem = $volume[1];
        }

        return [
            'id' => preg_match('~\.(?:mkv|mp4|avi|m4v|ts|mov|wmv|webm)(?:\.\d{3,5})?$~iD', $file) ? self::MEDIA : self::ARCHIVE,
            'name' => Utf8::clean($stem),
        ];
    }

    public static function stem(string $filename): ?string
    {
        if (! preg_match(self::SUFFIX, $filename, $m)) {
            return null;
        }
        $stem = $m['stem'];
        if (preg_match('~\.(mp4|mkv|avi)\.\1$~iD', $filename)) {
            $stem = substr($stem, 0, -4);
        }
        if (str_ends_with(strtolower($filename), '.par2')) {
            $stem = preg_replace('~\.(?:rar|7z|zip|mkv|mp4|avi|part\d+\.rar)(?:\.\d{3,5})?$~iD', '', $stem) ?? $stem;
        }

        return trim($stem) === '' ? null : $stem;
    }

    /** @param array{id:int,name:string} $match */
    public static function key(array $match, int $total): string
    {
        // Frame both fields so "Set1" + 23 can never equal "Set12" + 3.
        if ($match['id'] <= self::ARCHIVE) {
            $family = match ($match['id']) {
                self::AUDIOBOOK => 'book',
                self::OPAQUE => 'opaque',
                self::ISOLATED => 'isolated',
                default => 'file',
            };

            return $family."\0".$match['name']."\0".$total;
        }

        return $match['name'].$total;
    }
}
