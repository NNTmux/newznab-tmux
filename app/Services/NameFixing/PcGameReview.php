<?php

declare(strict_types=1);

namespace App\Services\NameFixing;

use App\Models\Category;
use App\Services\Categorization\ReleaseContent;
use App\Services\Categorization\ReleaseContext;
use App\Services\NameFixing\Data\NzbSplitSubject;
use App\Services\NameFixing\Extractors\ObfuscatedSubjectExtractor;
use App\Services\NameFixing\Patterns\GamePatterns;

/** Reconstruct a non-game identity from the original post and its payload, never from a suspect PreDB title. */
final readonly class PcGameReview
{
    private function __construct(
        public string $status,
        public string $reason,
        public ?string $title = null,
        public ?int $category = null,
    ) {}

    private static function repair(string $title, int $category, string $reason): self
    {
        $title = trim($title);
        if (mb_strlen($title) < 3 || mb_strlen($title) > ReleaseUpdateService::MAX_SEARCHNAME_LENGTH
            || (new FileNameCleaner)->looksLikeHashedName($title)) {
            return new self('review', 'Unusable recovered name');
        }

        return new self('repair', $reason, $title, $category);
    }

    /** @param list<string> $files */
    public static function inspectStored(object $release, array $files, bool $foreign, ?object $video): self
    {
        $subject = (string) $release->name;
        if (isset($release->additional_pp_claim_token)) {
            return new self('review', 'Active processing claim');
        }
        if ((int) ($release->predb_id ?? 0) > 0) {
            $canonical = (string) ($release->predb_title ?? '');
            if ($canonical === '' || self::comparisonKey($canonical) !== self::comparisonKey((string) $release->searchname)) {
                return new self('review', 'Missing PreDB row or edited title');
            }
            if (str_contains(self::comparisonKey($subject), self::comparisonKey($canonical))) {
                return new self('unchanged', 'Posted title confirms PreDB');
            }
        }

        if ((int) $release->predb_id === 0 && (int) $release->isrenamed === 1
            && ! str_contains(self::comparisonKey($subject), self::comparisonKey((string) $release->searchname))) {
            return new self('review', 'Existing independent rename');
        }

        return self::inspect($release, $files, $foreign, $video);
    }

    /** @param list<string> $files */
    public static function inspect(object $release, array $files, bool $foreign, ?object $video = null): self
    {
        $subject = (string) $release->name;
        $context = new ReleaseContext($subject, $release->groups_id, $release->group_name ?? '');
        if ($context->hasAdultMarkers() || $context->isAdultGroup()) {
            return new self('review', 'Protected adult content');
        }

        $documents = $videos = $tracks = [];
        foreach ($files as $file) {
            if (preg_match(ReleaseContent::INSTALLER, $file)) {
                return new self('unchanged', 'Installer or disc present');
            }
            if (preg_match('/\.(?:dll|pak|unity3d|uasset|vpk|bsa|ba2)$/i', $file)) {
                return new self('review', 'Possible game data alongside media');
            }
            if (preg_match('/(?:^|[ ._\/\\\\-])(?:sample|trailer|proof|extras?)(?:[ ._\/\\\\-]|$)/i', $file)) {
                continue;
            }
            if (NzbSplitSubject::isDocumentExtension(pathinfo($file, PATHINFO_EXTENSION))) {
                $documents[] = $file;
            } elseif (preg_match(ReleaseContent::VIDEO, $file)) {
                $videos[] = $file;
            } elseif (preg_match(ReleaseContent::AUDIO, $file)) {
                $tracks[] = $file;
            }
        }

        if (count(array_filter([$documents, $videos, $tracks])) > 1) {
            return new self('review', 'Mixed media');
        }

        $publication = ReleaseContent::publication($subject, $context->groupName, $documents !== []);
        if ($publication === null && GamePatterns::isPcGame(preg_replace('/\s*".*$/s', '', $subject) ?? $subject)) {
            return new self('unchanged', 'Posted game name');
        }

        if ($documents !== []) {
            $file = str_replace('\\', '/', $documents[0]);
            $title = pathinfo($file, PATHINFO_FILENAME);
            $category = ReleaseContent::publication($title, $context->groupName, true);
            if (count($documents) === 1 && $category !== null && ($publication === null || $publication === $category)
                && ($publication === null || str_contains(self::comparisonKey($subject), self::comparisonKey($title)))) {
                return self::repair($title, $category, 'Publication: '.basename($file));
            }
            if (preg_match('~^((?:Manual|Workshop Manual) [^/]+)/~i', $file, $folder)
                && ! array_filter($files, static fn (string $path): bool => ! str_starts_with(str_replace('\\', '/', $path), $folder[0]))) {
                return self::repair($folder[1], Category::BOOKS_EBOOK, 'Manual directory containing PDF documents');
            }

            return new self('review', 'Document identity uncertain');
        }

        if ($publication !== null && $files !== [] && ! array_filter($files, static fn (string $file): bool => ! preg_match('/\.(?:jpe?g|png)$/i', $file))
            && preg_match('/^\[Retromags\.com\]\s*(.+?)\s+-\s+retromags-/i', $subject, $match)) {
            return self::repair($match[1], $publication, 'Scanned publication pages');
        }

        if (count($videos) === 1 && $publication === null) {
            return self::movie($subject, $videos[0], $foreign, $video);
        }
        if (count($tracks) >= 2 && $publication === null && preg_match('/\b(?:FLAC|MP3)\b/i', $subject, $format)) {
            $album = (new ObfuscatedSubjectExtractor)->extract($subject) ?? $subject;
            $album = str_replace(['.- ', '.('], [' - ', ' ('], $album);
            $lossless = strcasecmp($format[0], 'flac') === 0;
            if (preg_match('/\b(?:19|20)\d{2}\b/', $album) && str_contains($album, ' - ')
                && ! array_filter($tracks, static fn (string $track): bool => ! str_ends_with(strtolower($track), '.'.strtolower($format[0])))) {
                return self::repair($album, $lossless ? Category::MUSIC_LOSSLESS : Category::MUSIC_MP3, 'Album subject and matching audio tracks');
            }
        }

        return new self('review', 'Insufficient evidence');
    }

    private static function comparisonKey(string $title): string
    {
        return trim((string) preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($title)));
    }

    private static function movie(string $subject, string $file, bool $foreign, ?object $video): self
    {
        $stem = pathinfo(str_replace('\\', '/', $file), PATHINFO_FILENAME);
        if (preg_match('/\b(?:S\d{1,3}(?:E\d+)?|Season|Episode|Staffel|\d{1,2}x\d{2})\b/i', str_replace('_', ' ', $subject.' '.$stem))) {
            return new self('review', 'Possible TV release');
        }

        // Retain the descriptive subject before the quoted PAR2, or the quoted movie name with year.
        $posted = (new ObfuscatedSubjectExtractor)->extract($subject) ?? $subject;
        if (! preg_match('/\b(?:19|20)\d{2}\b/', $posted)) {
            $posted = trim(explode('"', $subject)[0]);
            if (str_contains($posted, ' - ')) {
                $posted = substr($posted, strrpos($posted, ' - ') + 3);
            }
        }

        $tokens = explode(' ', self::comparisonKey($stem));
        $postedTokens = explode(' ', self::comparisonKey($posted));
        // A numbered movie file may use a franchise sequence instead of the posted subtitle.
        if (count($tokens) >= 3 && preg_match('/^\d{1,2}$/', end($tokens))) {
            array_pop($tokens);
        }
        $height = (int) ($video->videoheight ?? 0);
        if (count($tokens) < 2 || $tokens !== array_slice($postedTokens, 0, count($tokens))
            || ! preg_match('/\b(?:19|20)\d{2}\b/', $posted, $year)
            || (preg_match('/\b(?:19|20)\d{2}\b/', $stem, $innerYear) && $year[0] !== $innerYear[0])
            || (! $height && ! preg_match('/\b(?:480|576|720|1080|2160)p\b/i', $posted))) {
            return new self('review', 'Video lacks corroborating movie evidence');
        }

        $category = match (true) {
            $foreign && preg_match('/\b(?:german|deutsch|french|dutch|spanish|italian)\b/i', $posted) => Category::MOVIE_FOREIGN,
            $height >= 2160 || preg_match('/\b2160p\b/i', $posted) => Category::MOVIE_UHD,
            $height >= 720 || preg_match('/\b(?:720|1080)p\b/i', $posted) => Category::MOVIE_HD,
            default => Category::MOVIE_SD,
        };

        return self::repair($posted, $category, 'Movie subject and video: '.$file);
    }
}
