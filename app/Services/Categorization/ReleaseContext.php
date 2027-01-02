<?php

declare(strict_types=1);

namespace App\Services\Categorization;

use App\Services\NameFixing\Data\NzbSplitSubject;

/**
 * Value object containing release information for categorization.
 */
class ReleaseContext
{
    public const string WEB_SOURCE = '/(?<![a-z0-9])WEB[._ -]?(?:DL|RIP)(?![a-z0-9])/i';

    private const string STANDALONE_SEASON_TOKEN_REGEX = '/(?:^|[._ -])S\d{1,3}(?:tmS\d{1,3})?(?=$|[._ -])/i';

    private const string ANIME_GROUPS = 'URANiME|ANiHLS|HaiKU|ANiURL|SkyAnime|(?:Erai|New)-raws|LostYears|Vodes|SubsPlease|Judas|Ember|YuiSubs|ASW|Tsundere-Raws|Anime-Raws|2jzgte|shiteater|Kekkan|SSA|MoyaiSubs|QCE|Nyanpasu|UCCUSS|NS|DKB|MTBB|NanDesuKa|smol|Cleo|ToshY|Kawaiika-Raws|Beatrice-Raws|Reaktor|FLE|Commie|HorribleSubs|Doki|FFF|UTW|Coalgirls|CoalGuys|Mezashite|Vivid|Kaylith|Underwater|gg|Chihiro|Hatsuyuki|Mazui|WhyNot|Migoto|Doutei|GJM|Asenshi|Inka-Subs|Akatsuki';

    private const string ADULT_GROUP_REGEX = '/^alt\.binaries\.(?:(?:multimedia\.)?erotica(?!.*anime)|.*xxx)/i';

    private const string BOOK_SIGNAL_REGEX = '/\b(?:MAGAZINE|e-?Books?|EPUB|MOBI|AZW3?|PDF|Comics?|CB[RZ]|Audiobooks?)\b/i';

    private ?bool $confirmedAdult = null;

    private ?bool $adultMarkers = null;

    /**
     * @param  string|null  $sourceTag  Uploader tag of an NZBSPLIT subject (`MLB`, `Fifa`, ...)
     * @param  string|null  $contentExtension  Extension of the file inside the archive, when known
     */
    public function __construct(
        public readonly string $releaseName,
        public readonly int|string $groupId,
        public readonly string $groupName = '',
        public readonly string $poster = '',
        public readonly bool $categorizeForeign = true,
        public readonly bool $catWebDL = true,
        public readonly ?string $sourceTag = null,
        public readonly ?string $contentExtension = null,
        public readonly string $sourceName = '',
        public readonly bool $animeGroupPrefix = false,
        public readonly bool $aiTag = false,
        public readonly bool $knownAdult = false,
    ) {}

    public function hasSportSourceTag(): bool
    {
        return NzbSplitSubject::isSportTag($this->sourceTag);
    }

    /**
     * The archive holds a document (PDF, ebook, comic) rather than video.
     */
    public function hasDocumentContent(): bool
    {
        return NzbSplitSubject::isDocumentExtension($this->contentExtension);
    }

    /**
     * Book and magazine markers that must win over a sport hint (`World.Soccer.June.2026.MAGAZINE`).
     */
    public function hasBookSignals(): bool
    {
        return $this->hasDocumentContent() || preg_match(self::BOOK_SIGNAL_REGEX, $this->releaseName) === 1;
    }

    /**
     * Get the release name in lowercase for case-insensitive matching.
     */
    public function getLowerReleaseName(): string
    {
        return strtolower($this->releaseName);
    }

    /**
     * Check if the release name matches a pattern.
     */
    public function matchesPattern(string $pattern): bool
    {
        return (bool) preg_match($pattern, $this->releaseName);
    }

    /**
     * Check if the release name contains a substring (case-insensitive).
     */
    public function containsString(string $needle): bool
    {
        return stripos($this->releaseName, $needle) !== false;
    }

    /**
     * Check if the group name matches a pattern.
     */
    public function groupMatchesPattern(string $pattern): bool
    {
        return (bool) preg_match($pattern, $this->groupName);
    }

    /**
     * Check whether the release name contains a delimiter-bounded season-pack token.
     */
    public function hasStandaloneSeasonToken(): bool
    {
        return preg_match(self::STANDALONE_SEASON_TOKEN_REGEX, $this->releaseName) === 1;
    }

    /**
     * Posted to an erotica or xxx group. The anime erotica groups carry hentai, not filmed releases.
     */
    public function isAdultGroup(): bool
    {
        return preg_match(self::ADULT_GROUP_REGEX, $this->groupName) === 1;
    }

    /** Explicit episode numbers are stronger evidence than a group or an imported movie label. */
    public function hasEpisodeToken(): bool
    {
        return $this->matchesPattern('/(?<![a-z0-9])(?:S\d{1,3}[._ -]?EP?[._ -]?\d{1,4}(?:[EX]\d{1,4})*|\d{1,2}x\d{2,3})(?![a-z0-9])/i');
    }

    public static function startsWithAnimeGroup(string $name): bool
    {
        return preg_match('/^\s*\[(?:'.self::ANIME_GROUPS.')\]/i', $name) === 1;
    }

    public function hasAnimeGroupTag(): bool
    {
        return $this->matchesPattern('/(?:^|[.\-_ \[])(?:'.self::ANIME_GROUPS.')(?:[.\-_ \]]|$)/i');
    }

    /** A bare number can be a sequel. Require a fansub prefix or the complete tag sequence. */
    public function hasAnimeEpisode(): bool
    {
        if ($this->animeGroupPrefix && $this->hasEpisodeToken()) {
            return true;
        }

        if (! preg_match('/[._ ]-[._ ](?!(?:19|20)\d{2}\b)\d{2,4}(?:v\d+)?(?=[._ (\[]|$)[._ ]*(.*)$/i', $this->releaseName, $matches)) {
            return false;
        }

        // "Film - 02 (2026)" can be a numbered film even with a known uploader.
        $suffix = $matches[1];
        if (preg_match('/^[\[(]?(?:19|20)\d{2}\b/', $suffix)) {
            return false;
        }

        // Without the group, require the tags directly after the optional region.
        return $this->animeGroupPrefix
            || preg_match('/^(?:\([a-z]{2,3}\)[._ ]*)?\[(?:480|576|720|1080|2160)p\b[^\]]*\]\s*\[MultiSub\]\s*\[[a-f0-9]{8}\]/i', $suffix) === 1;
    }

    public function hasOnlyFansMarker(): bool
    {
        return preg_match('/\bOnly[-_ ]?Fans\b/i', $this->releaseName) === 1
            || (preg_match('/^OF\./i', $this->releaseName) && ! AdultContent::hasMainstreamStructure($this));
    }

    public function hasConfirmedAdultContent(): bool
    {
        return $this->confirmedAdult ??= $this->hasOnlyFansMarker()
            || AdultContent::hasExplicitMarker($this->releaseName)
            || AdultContent::hasGroupEvidence($this);
    }

    /** Other pipes also skip weaker adult cues unless the title has independent media evidence. */
    public function hasAdultMarkers(): bool
    {
        return $this->adultMarkers ??= $this->hasConfirmedAdultContent()
            || preg_match('/\b(?:Porn|Creampie|JAV|Hentai)\b/i', $this->releaseName)
            || ($this->hasAmbiguousAdultMarker() && ! AdultContent::hasMainstreamStructure($this));
    }

    private function hasAmbiguousAdultMarker(): bool
    {
        return preg_match('/\b(?:Anal|Vixen|Blacked|Kink|Deeper)\b/i', $this->releaseName)
            || (preg_match('/\b(?:Fuck|Fucked|Fucking|Cock|Dick|Pussy|Cum|Cumshot|Blowjob|Handjob|MILF|Teen|Lesbian|Threesome|Gangbang|Hardcore|Interracial)\b/i', $this->releaseName)
                && preg_match('/\b(?:720p|1080p|2160p|4k|mp4)\b/i', $this->releaseName));
    }
}
