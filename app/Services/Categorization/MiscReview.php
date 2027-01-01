<?php

declare(strict_types=1);

namespace App\Services\Categorization;

use App\Enums\VideoResolution;
use App\Models\Category;
use App\Services\Categorization\Categorizers\XxxCategorizer;
use App\Services\Categorization\Pipes\CategorizationPassable;
use App\Services\NameFixing\Data\NzbSplitSubject;

/** Evidence sufficient to move a release out of Other without changing its identity. */
final readonly class MiscReview
{
    public const array CATEGORIES = [Category::OTHER_MISC, Category::OTHER_HASHED];

    private const string LOCAL_EPISODE = '/^(.*?)\b(?:Aflevering|Folge)[ ._-]+(?:(\d{1,2})\.)?(\d{1,4})\b/i';

    private const string EPISODE = '/^(.*?)\b(?:s(\d+)[ ._-]?ep?|(\d+)x)[ ._-]?(\d+)\b/i';

    private const string MOVIE = '/^(.+?)(?:\s*\(|[ ._-]+)((?:19|20)\d{2})(?=$|[) ._-])\)?(.*)$/u';

    public function __construct(public string $reason, public ?int $category = null) {}

    /** @param list<string> $files */
    public static function inspect(
        CategorizationPipeline $pipeline,
        string $title,
        int|string $groupId,
        ?string $groupName,
        array $files,
        string $subject = '',
        string $poster = '',
    ): self {
        $videos = $documents = $audio = $installers = $dvd = [];
        foreach (array_unique($files) as $file) {
            $file = str_replace('\\', '/', $file);
            if (preg_match('/(?:^|[ ._\/-])(?:sample|trailer|proof|extras?)(?:[ ._\/-]|$)/i', $file)) {
                continue;
            }
            if (preg_match(ReleaseContent::INSTALLER, $file) || preg_match('/\.(dll|pak|unity3d|uasset|vpk|bsa|ba2)$/i', $file)) {
                $installers[] = $file;
            } elseif (preg_match('~(?:^|/)VIDEO_TS/(VIDEO_TS\.IFO|VTS_\d{2}_[1-9]\.VOB)$~i', $file, $part)) {
                $dvd[] = $part[1];
            } elseif (preg_match(ReleaseContent::VIDEO, $file)) {
                $videos[] = pathinfo($file, PATHINFO_FILENAME);
            } elseif (preg_match(ReleaseContent::AUDIO, $file)) {
                $audio[] = $file;
            } elseif (NzbSplitSubject::isDocumentExtension(pathinfo($file, PATHINFO_EXTENSION))) {
                $documents[] = $file;
            }
        }
        if (count(array_filter([$videos, $documents, $audio, $installers, $dvd])) > 1) {
            return new self('Conflicting payloads');
        }

        $pass = $pipeline->evaluate($groupId, $title, $poster, sourceName: $subject, groupName: $groupName);
        $context = $pass->context;
        $match = $pass->bestResult;
        $stem = $videos[0] ?? '';
        $name = $context->releaseName;
        $resolution = VideoResolution::detect($name.' '.implode(' ', $videos));
        if ($resolution === VideoResolution::Ambiguous) {
            return new self('Conflicting resolutions');
        }

        if ($documents === [] && $installers === [] && $audio === [] && $dvd === [] && count($videos) <= 1
            && ($stem === '' || self::key($stem) === self::key($title))) {
            if ($match->categoryId === Category::XXX_JAV && XxxCategorizer::productCode($context) !== null) {
                return new self($match->matchedBy, Category::XXX_JAV);
            }
            if ($context->isAdultGroup() && ! AdultContent::hasMainstreamStructure($context)) {
                if ($context->hasConfirmedAdultContent() && in_array($match->categoryId,
                    [Category::XXX_VR, Category::XXX_HD, Category::XXX_UHD, Category::XXX_SD, Category::XXX_OTHER], true)) {
                    return new self('Adult studio or video markers', $match->categoryId);
                }
                if ($stem !== '' && ($quality = AdultContent::videoCategory($stem)) !== null
                    && preg_match('/(?:creampie|threesome|step(?:son|mom|sister)|pornovideoshub|^n0\d{3}[ ._-]|^ph[a-f0-9]{13}[_ .-])/i', $stem)) {
                    return new self('Matching adult clip and resolution', $quality);
                }
            }
        }

        // DVD rips may bundle advertising shortcuts unrelated to the film.
        if ($dvd !== []) {
            $files = preg_grep('/\.url$/i', $files, PREG_GREP_INVERT) ?: [];
        }
        // A comic or film in an adult post must never become a general publication or movie.
        if ($context->hasAdultMarkers() || $context->isAdultGroup()
            || preg_match('/erotic|xxx|hentai|anime/i', $context->groupName)
            || preg_match('/eroti[ck]|xxx|porn|hentai|incest|bdsm|18\+|\b(?:sex|adult|nsfw)\b/i', $title.' '.$subject.' '.implode(' ', $files))) {
            return new self('Protected content');
        }

        if ($context->hasStandaloneSeasonToken() && $videos !== []) {
            return self::season($pass, $videos);
        }
        if (count($videos) > 1) {
            return new self('Conflicting payloads');
        }
        if ($dvd !== []) {
            if (preg_grep('/^VIDEO_TS\.IFO$/i', $dvd) && preg_grep('/^VTS_/i', $dvd)
                && preg_match(self::MOVIE, $title, $film) && preg_match('/\b(?:nl[ ._-]*subs?|subbed)\b/i', $film[3])
                && ! preg_match('/\b(?:season|episode|series|seizoen|concert|dvds)\b/i', $name) && ! $context->hasStandaloneSeasonToken()
                && ! $context->hasEpisodeToken()) {
                return new self('Film title and DVD structure', Category::MOVIE_DVD);
            }

            return new self('Unverified DVD');
        }

        if ($documents !== []) {
            // A generic comic tag also occurs on adult archives in mixed groups.
            $comic = preg_match('/\b(?:comics?|stripboek)\b/i', $title)
                && (preg_match('/\bcomics?\b/i', $context->groupName) || preg_match('/\b(?:all[ ._-]ages|juvenile|children|jeugd)\b/i', $title));
            $label = preg_replace('/^\[(?:stripboek|comics?)\]\s*/i', '', $title) ?? '';
            if ($comic && count($documents) === 1 && preg_match('/\.cb[rz]$/i', $documents[0])
                && self::key($label) === self::key(pathinfo($documents[0], PATHINFO_FILENAME))) {
                return new self('Matching comic archive', Category::BOOKS_COMICS);
            }

            return new self('Unverified publication');
        }

        if ($installers !== []) {
            return self::installer($pipeline, $context, $match, $installers);
        }

        if ($videos === [] && $match->categoryId === Category::MUSIC_LOSSLESS
            && in_array('scene_audio', $pass->miscAnalysis['markers'] ?? [], true)
            && preg_match('/\bFLAC\b/i', $name) && ! preg_grep('/\.flac$/i', $audio, PREG_GREP_INVERT)) {
            return new self('Scene FLAC album', Category::MUSIC_LOSSLESS);
        }
        if ($audio !== []) {
            return new self('Unverified audio');
        }

        return self::video($pipeline, $pass, $title, $stem, $resolution);
    }

    /** @param list<string> $videos */
    private static function season(CategorizationPassable $pass, array $videos): self
    {
        $match = $pass->bestResult;
        if (! in_array($match->categoryId, Category::TV_GROUP, true)
            || ! preg_match('/^(.+?)[ ._-]+S(\d{1,3})\b/i', $pass->context->releaseName, $season)) {
            return new self('Unverified season');
        }
        $series = self::key($season[1]);
        $episodes = [];
        foreach ($videos as $stem) {
            if (! preg_match(self::EPISODE, str_replace('_', ' ', $stem), $episode)
                || (int) ($episode[2].$episode[3]) !== (int) $season[2]
                || AdultContent::hasExplicitMarker($stem)) {
                return new self('Season mismatch');
            }
            $show = self::key($episode[1]);
            if ($show !== $series && ! ($show === 'disney '.$series && $pass->context->matchesPattern('/\bDSNP\b/i'))) {
                return new self('Series mismatch');
            }
            $episodes[(int) $episode[4]] = true;
        }

        return count($episodes) >= 2
            ? new self('Matching season episodes', $match->categoryId)
            : new self('Unverified season');
    }

    /** @param list<string> $installers */
    private static function installer(CategorizationPipeline $pipeline, ReleaseContext $context, CategorizationResult $match, array $installers): self
    {
        $executables = preg_grep('/\.(exe|msi|dmg|pkg|deb|appimage)$/i', $installers) ?: [];
        $name = self::key($context->releaseName);
        foreach ($installers as $path) {
            // The short RAZOR suffix alone isn't a reliable PC game marker.
            if (preg_match('~(?:^|/)([^/]+)_Data/Managed/Assembly-CSharp\.dll$~i', $path, $unity)
                && $name === self::key($unity[1]).' razor' && preg_grep('~/UnityCrashHandler(?:32|64)\.exe$~i', $executables)) {
                return new self('Matching Unity game data', Category::PC_GAMES);
            }
        }
        if (count($executables) === 1) {
            $file = basename(reset($executables));
            if (preg_match('/^(.+?)[ ._-]+setup[ ._-]+(v?\d+(?:\.\d+)+)\.(?:exe|msi)$/i', $file, $setup)
                && mb_strlen($setup[1]) >= 5) {
                if (! preg_match('/^(.+?) (v?\d+(?: \d+)+)(?: |$)/', $name, $posted)
                    || str_replace(' ', '', $posted[1]) !== str_replace(' ', '', self::key($setup[1]))
                    || $posted[2] !== self::key($setup[2])) {
                    return new self('Installer name or version mismatch');
                }
                $software = $pipeline->evaluate($context->groupId, $file, groupName: $context->groupName)->bestResult;
                if ($software->categoryId === Category::PC_0DAY) {
                    return new self('Matching software installer and version', Category::PC_0DAY);
                }
            }
        }

        if ($executables !== [] && $match->confidence >= 0.85 && ! str_ends_with($match->matchedBy, '_poster')
            && in_array($match->categoryId, [Category::PC_GAMES, Category::PC_0DAY, Category::PC_MAC], true)) {
            return new self($match->matchedBy, $match->categoryId);
        }

        return new self('Unverified installer');
    }

    private static function video(CategorizationPipeline $pipeline, CategorizationPassable $pass, string $title, string $stem, ?VideoResolution $resolution): self
    {
        $context = $pass->context;
        $name = $context->releaseName;
        $match = $pass->bestResult;
        $groupId = $context->groupId;
        $file = new ReleaseContext(str_replace('_', ' ', $stem), $groupId, $context->groupName);
        if ($stem !== '' && ($file->hasAdultMarkers() || XxxCategorizer::productCode($file) !== null)) {
            return new self('Protected video');
        }
        if ($context->hasEpisodeToken() && in_array($match->categoryId, Category::TV_GROUP, true)) {
            if ($stem !== '' && ! self::sameEpisode($name, $file->releaseName)) {
                return new self('Episode mismatch');
            }

            return new self($match->matchedBy, $match->categoryId);
        }
        if ($stem === '') {
            if (preg_match('/^.+? - (?:[2-9]|[1-9]\d) (?:films|movies) - (?:mp4|mkv) - .+subs?$/i', $name)) {
                return new self('Counted movie collection', Category::MOVIE_OTHER);
            }

            return new self('Insufficient title evidence');
        }

        if (preg_match(self::LOCAL_EPISODE, $name, $episode)) {
            if (preg_match(self::LOCAL_EPISODE, $file->releaseName, $video)
                && (int) $episode[2] === (int) $video[2] && (int) $episode[3] === (int) $video[3]
                && self::relatedTitles($episode[1], $video[1])) {
                return new self('Matching localized episode', $resolution?->category(false) ?? Category::TV_OTHER);
            }
            if (! preg_match(self::EPISODE, $file->releaseName, $video)
                || (int) $episode[3] !== (int) $video[4]
                || ($episode[2] !== '' && (int) $episode[2] !== (int) ($video[2].$video[3]))
                || (trim($video[1]) !== '' && ! self::relatedTitles($episode[1], $video[1]))) {
                return new self('Unverified localized episode');
            }
        } elseif ($file->hasEpisodeToken() && ! $pass->lockedToMisc
            && ! str_starts_with(self::key($stem), self::key($title).' ')) {
            return new self('Unrelated episode');
        }
        if ($file->hasEpisodeToken()) {
            $tv = $pipeline->evaluate($groupId, $stem, groupName: $context->groupName)->bestResult;
            if (in_array($tv->categoryId, Category::TV_GROUP, true)) {
                return new self('Video episode', $tv->categoryId);
            }
        }
        if ($context->hasEpisodeToken() || $context->hasStandaloneSeasonToken() || $file->hasEpisodeToken()
            || $file->hasStandaloneSeasonToken() || $context->hasSportSourceTag()
            || preg_match('/\b(?:season|episode|staffel|seizoen|series?|miniseries?|folge|aflevering|grand[ ._-]prix|formul[ae][ ._-]?1|kwalificatie|qualifying|concert)\b/i', $name.' '.$stem)) {
            return new self('Possible series');
        }

        return self::movie($pipeline, $pass, $title, $stem, $resolution);
    }

    private static function movie(CategorizationPipeline $pipeline, CategorizationPassable $pass, string $title, string $stem, ?VideoResolution $resolution): self
    {
        $context = $pass->context;
        $category = $pass->bestResult->categoryId;
        $isMovie = in_array($category, Category::MOVIES_GROUP, true);

        // Compact scene basenames need an independently recognizable release format.
        if (self::key($title) === self::key($stem)
            && preg_match('/^(?:watchable-[a-z0-9]{4,}(?:19|20)\d{2}(?:-readnfo)?(?:-us)?-2160|afo-[a-z]{6,}-2160(?:hdr|dv)-web|undertakers-[a-z0-9]{6,}-rn-h265-uhd)$/i', $stem)) {
            return new self('Matching UHD scene video', Category::MOVIE_UHD);
        }
        // An opaque display name can hide a complete scene name in both the subject and the video.
        if ($pass->lockedToMisc && preg_match(self::MOVIE, $stem, $video)
            && $resolution !== null && preg_match(ReleaseContext::WEB_SOURCE, $stem)
            && str_contains(' '.self::key($context->sourceName).' ', ' '.self::key($stem).' ')) {
            $film = $pipeline->evaluate($context->groupId, $stem, groupName: $context->groupName)->bestResult;
            if (in_array($film->categoryId, Category::MOVIES_GROUP, true)) {
                return new self('Matching movie subject and video', $film->categoryId);
            }
        }
        if (preg_match(self::MOVIE, $title, $movie) && preg_match(self::MOVIE, $stem, $video)
            && $movie[2] === $video[2] && self::key($movie[1]) === self::key($video[1])
            && preg_match('/\pL/u', $movie[1]) && ! $pass->lockedToMisc
            && ($isMovie || $category === Category::OTHER_MISC)
            && (str_contains($title, '('.$movie[2].')') || $isMovie
                || preg_match('/\b(?:nl[ ._-]*subs?|gp[ ._-]m|blu[ ._-]?ray|web[ ._-]?(?:rip|dl)|dvd[ ._-]?rip)\b/i', $movie[3]))
            && ! preg_match('/\b(?:19|20)\d{2}[ ._-]\d{2}[ ._-]\d{2}\b/', $context->releaseName.' '.$stem)
            && preg_match('/\b(?:nl[ ._-]*subs?|subbed|subtitles?|(?:480|576|720|1080|2160)[pi]|blu[ ._-]?ray|web[ ._-]?(?:rip|dl)|dvd[ ._-]?rip|[xh]26[45]|hevc)\b/i', $movie[3].' '.$video[3])) {
            return new self('Matching film and video', $isMovie ? $category : ($resolution?->category(true) ?? Category::MOVIE_OTHER));
        }

        return new self('Insufficient video evidence');
    }

    private static function key(string $text): string
    {
        return trim((string) preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($text)));
    }

    private static function sameEpisode(string $name, string $stem): bool
    {
        return preg_match(self::EPISODE, $name, $a) && preg_match(self::EPISODE, $stem, $b)
            && (int) ($a[2].$a[3]) === (int) ($b[2].$b[3]) && (int) $a[4] === (int) $b[4]
            && self::relatedTitles($a[1], $b[1]);
    }

    private static function relatedTitles(string $title, string $file): bool
    {
        $left = self::key($title);
        $right = self::key($file);

        return $left !== '' && $right !== ''
            && (str_starts_with($left.' ', $right.' ') || str_starts_with($right.' ', $left.' '));
    }
}
