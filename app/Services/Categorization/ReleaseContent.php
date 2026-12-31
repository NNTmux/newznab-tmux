<?php

declare(strict_types=1);

namespace App\Services\Categorization;

use App\Models\Category;
use App\Services\NameFixing\Data\NzbSplitSubject;

/** Signals that survive subject cleaning and can also be checked before a filename is stripped. */
final class ReleaseContent
{
    public const string VIDEO = '/\.(?:avi|mkv|mp4|m4v|wmv|mov|mpeg|mpg|m2ts|webm|ts)$/i';

    public const string AUDIO = '/\.(?:flac|mp3|wav|m4a|m4b|aac|ogg|opus|ape|alac)$/i';

    public const string INSTALLER = '/\.(?:iso|exe|msi|bin|dmg|pkg|nsp|xci|deb|appimage|sh)$/i';

    public static function isMediaOrDocument(string $file): bool
    {
        return preg_match(self::VIDEO, $file) || preg_match(self::AUDIO, $file)
            || NzbSplitSubject::isDocumentExtension(pathinfo($file, PATHINFO_EXTENSION))
            || preg_match('/\.(?:jpe?g|png|webp|srt|sub|ass)$/i', $file);
    }

    /** @param list<string> $files
     * @return list<string>
     */
    public static function identityFiles(array $files): array
    {
        if (! preg_grep(self::INSTALLER, $files)) {
            return $files;
        }

        return array_values(array_filter($files, static fn (string $file): bool => ! self::isMediaOrDocument($file)));
    }

    public static function hasMediaMarkers(string $name): bool
    {
        return (bool) preg_match('/\b(?:S\d{1,4}[ .-]?[ED]\d{1,4}|\d{1,2}x\d{2,3}|Season[ .-]?\d+|Episode[ .-]?\d+|HDTV|PDTV|DSR|WEB[ .-]?(?:DL|RIP)|TVRip|Blu[ -]?Ray|[BD][DR]Rip|DVD[ -]?Rip|(?:480|576|720|1080|2160)[pi]|[xh][ .-]?26[45]|HEVC|Xvid|FLAC|MP3|M4B|Audiobook|EPUB|PDF(?![ .-]+(?:Editor|Creator|Reader|Converter))|CBZ)\b/i', str_replace('_', ' ', $name));
    }

    /** A platform in a publication title describes its subject, not its payload. */
    public static function publication(string $title, string $group = '', bool $document = false): ?int
    {
        if (! preg_match('/retromags|issue|vol|guide|manual|strategies|playbook|secrets|pc[ ._-]*game|xbox[ ._-]+world|windows[ ._-]+user/i', $title)) {
            return null;
        }
        $name = str_replace(['.', '_'], ' ', $title);
        if (preg_match('/\b(?:audiobook|unabridged|m4b|mp3|flac|setup|keygen|installer|portable|x64|x86|NSP|XCI|S\d+E\d+|\d{3,4}p|WEB[ -]?DL)\b/i', $name)) {
            return null;
        }

        $retromags = preg_match('/\bretromags\b/i', $name);
        if ($retromags && preg_match('/\bmagazine\b/i', $name)) {
            return Category::BOOKS_MAGAZINES;
        }
        if ($retromags && preg_match('/\b(?:guide|manual|strategies)\b/i', $name)) {
            return Category::BOOKS_EBOOK;
        }
        $book = $document || $retromags || preg_match('/e-?books?/i', $group)
            || preg_match('/\b(?:PDF|CBZ|CBR|EPUB|magazine)\b/i', $name);
        $periodical = preg_match('/\b(?:PC\s*Game(?:r|s)|Xbox World|Windows User)\b/i', $name);
        $issue = preg_match('/\bIssue\s*#?\s*\d{1,4}\b|\bVol(?:ume)?\s*(?:\d+|[IVXL]+)\s*,?\s*(?:No|Number|#)\s*\d+\b/i', $name);
        $dated = preg_match('/\b(?:19|20)\d{2}\b/', $name);
        if (($issue && ($retromags || $periodical || ($book && $dated && ! preg_match('/\bcomics?\b/i', $name) && ! preg_match('/comics?/i', $group))))
            || ($periodical && $book && preg_match('/\b(?:19|20)\d{2}\s+(?:0?[1-9]|1[0-2])\b/', $name))) {
            return Category::BOOKS_MAGAZINES;
        }

        if ($book && preg_match('/\b(?:(?:strategy|player[’\x27]?s?|game|cheat|walkthrough)\s+guide|(?:workshop|service|user|owner[’\x27]?s?|game)\s+manual|official (?:strategies|playbook)|game secrets)\b/i', $name)) {
            return Category::BOOKS_EBOOK;
        }

        return null;
    }
}
