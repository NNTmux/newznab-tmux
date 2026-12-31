<?php

declare(strict_types=1);

namespace App\Services\Categorization;

use App\Models\Category;
use App\Services\NameFixing\Data\NzbSplitSubject;
use App\Services\NameFixing\Patterns\GamePatterns;

/** Historical corrections need independent evidence in addition to the pipeline decision. */
final readonly class ConsoleReview
{
    public const array METADATA = ['consoleinfo_id', 'gamesinfo_id', 'bookinfo_id', 'musicinfo_id', 'videos_id',
        'tv_episodes_id', 'movieinfo_id', 'imdbid', 'anidbid'];

    private function __construct(
        public string $status,
        public string $reason,
        public ?int $category = null,
    ) {}

    public static function isConsole(int $category): bool
    {
        return $category >= Category::GAME_ROOT && $category <= Category::GAME_OTHER;
    }

    private static function key(string $name): string
    {
        return (string) preg_replace('/[^\pL\pN]/u', '', mb_strtolower($name));
    }

    /** @param list<string> $files */
    public static function inspect(CategorizationPipeline $pipeline, object $row, array $files, int $height): self
    {
        $current = (int) $row->categories_id;
        $title = (string) $row->searchname;
        if ($row->additional_pp_claim_token !== null || $row->nzb_creation_claim_token !== null) {
            return new self('skipped', 'Active processing claim');
        }
        if ($current === Category::OTHER_HASHED || intdiv($current, 1000) * 1000 === Category::XXX_ROOT || self::key($title) === '') {
            return new self('review', 'Protected or missing identity');
        }

        $payload = [];
        foreach ($files as $file) {
            if (preg_match('~(?:^|[ ._/\\\\-])(?:sample|trailer|proof|extras?)(?:[ ._/\\\\-]|$)~i', $file)) {
                continue;
            }
            // A PS5 game can contain videos and audio inside its installed app tree.
            if (preg_match('~(?:^|/)PPSA\d{4,6}-app0/~i', str_replace('\\', '/', $file))) {
                $payload['ps5'] = $file;

                continue;
            }
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $type = match (true) {
                in_array($extension, ['nsp', 'xci'], true) => 'switch',
                $extension === 'pkg' => 'pkg',
                in_array($extension, ['exe', 'msi'], true) => 'pc',
                preg_match('/\.(?:iso|bin|rom|wbfs|rvz|wud|wux|wad|xex|xbe|vpk|cia|nds|3ds|dll|pak|uasset)$/i', $file) === 1 => 'game',
                preg_match(ReleaseContent::VIDEO, $file) === 1 => 'video',
                preg_match(ReleaseContent::AUDIO, $file) === 1 => 'audio',
                NzbSplitSubject::isDocumentExtension($extension) => 'document',
                default => null,
            };
            if ($type !== null) {
                $payload[$type] ??= $file;
            }
        }
        if (count($payload) > 1 || ($height > 0 && $payload !== [] && ! isset($payload['video']))) {
            return new self('review', 'Mixed or contradictory payload');
        }

        $pass = $pipeline->evaluate($row->groups_id, $title, sourceName: $row->name,
            contentFileName: $payload === [] || isset($payload['ps5']) ? null : reset($payload), groupName: $row->group_name);
        $best = $pass->bestResult;
        $target = $best->categoryId;
        if ($pass->lockedToMisc || $pass->context->hasAdultMarkers() || $pass->context->isAdultGroup()) {
            return new self('review', 'Protected classification');
        }
        if ($target === $current && $best->confidence >= 0.8) {
            return new self('unchanged', $best->matchedBy);
        }

        $linked = (int) $row->predb_id > 0;
        if ($linked && self::key((string) $row->predb_title) !== self::key($title)) {
            return new self('review', 'Missing or conflicting PreDB title');
        }
        if (! $linked && $row->isrenamed && ! str_contains(self::key($row->name), self::key($title))) {
            return new self('review', 'Independent rename');
        }
        if (self::isConsole($target)) {
            $platform = ConsolePlatform::detect($title, isset($payload['switch']) ? 'nsp' : null);
            $package = ($target === Category::GAME_SWITCH && isset($payload['switch']))
                || ($target === Category::GAME_PS5 && isset($payload['ps5']))
                || (in_array($target, [Category::GAME_PS5, Category::GAME_PS4], true) && isset($payload['pkg']));
            $posted = ConsolePlatform::detect($row->name);
            if ($platform?->category !== $target || ($posted !== null && $posted->category !== $target)
                || ConsolePlatform::conflictingSubject($row->name)
                || $height > 0 || ($payload !== [] && ! $package) || (! $linked && ! $package)) {
                return new self('review', 'Unconfirmed platform or conflicting payload');
            }
            $reason = $package ? 'Platform and package' : 'Platform and matching PreDB title';
        } else {
            if (! self::isConsole($current) || $best->confidence < 0.8 || ConsolePlatform::detect($title) !== null) {
                return new self('review', 'Insufficient evidence');
            }
            $reason = match (true) {
                in_array($target, Category::TV_GROUP, true) && $pass->context->hasEpisodeToken()
                    && ($height > 0 || isset($payload['video'])) => 'Episode and video',
                in_array($target, Category::MOVIES_GROUP, true) && preg_match('/\b(?:19|20)\d{2}\b/', $pass->context->releaseName)
                    && ReleaseContent::hasMediaMarkers($title) && ($height > 0 || isset($payload['video'])) => 'Film year, media markers and video',
                in_array($target, [Category::MUSIC_LOSSLESS, Category::MUSIC_MP3, Category::MUSIC_FOREIGN], true)
                    && isset($payload['audio']) && preg_match('/\b(?:FLAC|MP3)\b/i', $pass->context->releaseName) => 'Audio title and tracks',
                in_array($target, [Category::BOOKS_EBOOK, Category::BOOKS_MAGAZINES, Category::BOOKS_COMICS], true)
                    && isset($payload['document']) => 'Publication and document',
                $target === Category::PC_GAMES && isset($payload['pc']) && GamePatterns::isPcGame($title) => 'PC game and executable',
                $target === Category::PC_0DAY && isset($payload['pc']) && preg_match('/\b(?:x64|x86|setup|installer|portable)\b/i', $pass->context->releaseName) => 'Software and executable',
                default => null,
            };
            if ($reason === null) {
                return new self('review', 'Unconfirmed media or application');
            }
        }

        foreach (self::METADATA as $column) {
            if ((int) $row->$column > 0) {
                return new self('skipped', 'Existing metadata link: '.$column);
            }
        }

        return new self('repair', $reason, $target);
    }
}
