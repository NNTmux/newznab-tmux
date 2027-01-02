<?php

declare(strict_types=1);

namespace App\Services\Categorization;

use App\Models\MovieInfo;
use App\Models\UsenetGroup;
use App\Services\Categorization\Pipes\AbstractCategorizationPipe;
use App\Services\Categorization\Pipes\CategorizationPassable;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\NameFixing\Extractors\ObfuscatedSubjectExtractor;
use App\Services\NameFixing\NzbSplitUnwrapper;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Pipeline-based categorization service using Laravel Pipeline.
 *
 * This service uses Laravel's Pipeline to orchestrate multiple categorizers
 * to determine the best category for a release. Each categorizer (pipe) is
 * responsible for a specific category domain and returns a result with a
 * confidence score.
 */
class CategorizationPipeline
{
    /**
     * @var Collection<AbstractCategorizationPipe>
     */
    protected Collection $pipes; // @phpstan-ignore missingType.generics

    protected bool $categorizeForeign;

    protected bool $catWebDL;

    protected NzbSplitUnwrapper $nzbSplitUnwrapper;

    protected ObfuscatedSubjectExtractor $obfuscatedSubjectExtractor;

    /**
     * @param  iterable<AbstractCategorizationPipe>  $pipes
     */
    public function __construct(
        iterable $pipes = [],
        ?NzbSplitUnwrapper $nzbSplitUnwrapper = null,
        ?ObfuscatedSubjectExtractor $obfuscatedSubjectExtractor = null
    ) {
        $this->pipes = collect($pipes)
            ->sortBy(fn (AbstractCategorizationPipe $p) => $p->getPriority());

        $this->categorizeForeign = (bool) app(ConfigurationProvider::class)->ingestion()->categorizeForeign;
        $this->catWebDL = (bool) app(ConfigurationProvider::class)->ingestion()->categorizeWebDl;
        $this->nzbSplitUnwrapper = $nzbSplitUnwrapper ?? new NzbSplitUnwrapper;
        $this->obfuscatedSubjectExtractor = $obfuscatedSubjectExtractor ?? new ObfuscatedSubjectExtractor;
    }

    /**
     * Register a categorizer pipe in the pipeline.
     */
    public function addCategorizer(AbstractCategorizationPipe $pipe): self
    {
        $this->pipes->push($pipe);
        $this->pipes = $this->pipes->sortBy(fn (AbstractCategorizationPipe $p) => $p->getPriority());

        return $this;
    }

    /**
     * Determine the category for a release using Laravel Pipeline.
     *
     * @param  int|string  $groupId  The usenet group ID
     * @param  string  $releaseName  The name of the release
     * @param  string|null  $poster  The poster name
     * @param  bool  $debug  Whether to include debug information
     * @param  string|null  $sourceName  The raw subject/`releases.name`; supplies the NZBSPLIT uploader tag
     *                                   when `$releaseName` is already the unwrapped title
     * @param  string|null  $contentFileName  A file inside the archive, used for its media/document type
     * @return array<string, mixed> The categorization result
     */
    public function categorize(
        int|string $groupId,
        string $releaseName,
        ?string $poster = '',
        bool $debug = false,
        ?string $sourceName = null,
        ?string $contentFileName = null,
        bool $knownAdult = false,
    ): array {
        return $this->evaluate($groupId, $releaseName, $poster, $debug, $sourceName, $contentFileName, knownAdult: $knownAdult)->toArray();
    }

    /** Keep the normalized context available for import decisions without enabling debug output. */
    public function evaluate(
        int|string $groupId,
        string $releaseName,
        ?string $poster = '',
        bool $debug = false,
        ?string $sourceName = null,
        ?string $contentFileName = null,
        ?string $groupName = null,
        bool $knownAdult = false,
    ): CategorizationPassable {
        $split = $this->nzbSplitUnwrapper->parse($releaseName);
        if ($split !== null) {
            $releaseName = $split->title;
        } elseif ($sourceName !== null && $sourceName !== '') {
            $split = $this->nzbSplitUnwrapper->parse($sourceName);
        }

        $contentExtension = $split?->extension;
        if ($contentFileName !== null && $contentFileName !== '') {
            $contentExtension = $this->nzbSplitUnwrapper->parse($contentFileName)->extension
                ?? (preg_match('/\.([A-Za-z0-9]{2,4})$/', $contentFileName, $extension) ? strtolower($extension[1]) : null)
                ?? $contentExtension;
        }

        // A quoted volume can be just an archive stem. Keep the explicit scene title before it.
        if (preg_match('~^(.+[._ -](?:PS[345]|NSW|XBSX|XSX|XSS|XBOX360|WIIU?|PSP|NDS)(?:-[a-z0-9]+)?)\s+(?:/\s+.+|-\s*)\[\d+/\d+\]\s*-\s*"[^"]+\.(?:r\d+|rar|par2)"~i', $releaseName, $scene)) {
            $releaseName = $scene[1];
        }

        // The extractor strips leading bracketed tags, including fansub groups.
        $animeGroupPrefix = ReleaseContext::startsWithAnimeGroup($releaseName);
        $aiTag = AdultContent::hasAiTag($releaseName);

        // Normalizing dots to spaces would erase the explicit OF. site prefix.
        if (! (new ReleaseContext($releaseName, $groupId))->hasOnlyFansMarker()) {
            $releaseName = $this->obfuscatedSubjectExtractor->extract($releaseName) ?? $releaseName;
        }

        $groupName ??= UsenetGroup::whereId($groupId)->value('name') ?? '';

        $context = new ReleaseContext(
            releaseName: $releaseName,
            groupId: $groupId,
            groupName: $groupName,
            poster: $poster ?? '',
            categorizeForeign: $this->categorizeForeign,
            catWebDL: $this->catWebDL,
            sourceTag: $split?->tag,
            contentExtension: $contentExtension,
            sourceName: $sourceName ?? '',
            animeGroupPrefix: $animeGroupPrefix,
            aiTag: $aiTag,
            knownAdult: $knownAdult,
        );

        $passable = new CategorizationPassable($context, $debug);

        /** @var CategorizationPassable $result */
        $result = app(Pipeline::class)
            ->send($passable)
            ->through($this->pipes->values()->all())
            ->thenReturn();

        if ($result->tiedMovie !== null && $this->isLocalHdtvMovie($context)) {
            $result->updateBestResult(new CategorizationResult(
                $result->tiedMovie->categoryId, 0.95, 'hdtv_local_movie',
            ), 'LocalMovie');
        }

        $this->logCategorization($result);

        return $result;
    }

    /** HDTV can be the capture source for a film. Only probe exact title/year ties. */
    private function isLocalHdtvMovie(ReleaseContext $context): bool
    {
        $name = $context->releaseName;
        if (! preg_match('/^(.+?)[ -]+((?:19|20)\d{2})[ -]+\d{3,4}[pi][ -]+HDTV\b/i', $name, $match)
            || $context->hasEpisodeToken() || $context->hasStandaloneSeasonToken() || $context->hasSportSourceTag()
            || preg_match('/\b(?:specials?|season|series|episode|ep\d*|docu|documentary|daily|sports?|news|broadcast|highlights)\b|\b\d{4}[ -]\d{2}[ -]\d{2}\b/i', $name)) {
            return false;
        }

        $titles = MovieInfo::query()->where('year', $match[2])->where('title', $match[1])
            ->where('type', 'Movie')->limit(2)->pluck('title');

        return $titles->count() === 1 && mb_strtolower($titles->first()) === mb_strtolower($match[1]);
    }

    protected function logCategorization(CategorizationPassable $result): void
    {
        if (! config('nntmux.categorization.log', false)) {
            return;
        }

        $payload = [
            'release_name' => $result->context->releaseName,
            'group_name' => $result->context->groupName,
            'category_id' => $result->bestResult->categoryId,
            'matched_by' => $result->bestResult->matchedBy,
            'confidence' => $result->bestResult->confidence,
            'locked_to_misc' => $result->lockedToMisc,
            'misc_analysis' => $result->miscAnalysis,
        ];

        if ($result->lockedToMisc || $result->bestResult->matchedBy === 'group_only_low_signal') {
            Log::info('categorization.decision', $payload);
        }

        Log::debug('categorization.trace', $payload + ['all_results' => $result->allResults]);
    }

    /**
     * Get all registered categorizers (pipes).
     *
     * @return Collection<AbstractCategorizationPipe>
     */
    public function getCategorizers(): Collection // @phpstan-ignore missingType.generics
    {
        return $this->pipes;
    }

    /**
     * Create a default pipeline with all standard categorizers.
     */
    public static function createDefault(): self
    {
        return new self([
            new Pipes\MiscPipe,
            new Pipes\GroupNamePipe,
            new Pipes\XxxPipe,
            new Pipes\PublicationPipe,
            new Pipes\TvPipe,
            new Pipes\MoviePipe,
            new Pipes\BookPipe,
            new Pipes\MusicPipe,
            new Pipes\PcPipe,
            new Pipes\ConsolePipe,
            new Pipes\MiscSafetyNetPipe,
        ]);
    }
}
