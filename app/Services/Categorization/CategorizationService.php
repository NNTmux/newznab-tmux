<?php

declare(strict_types=1);

namespace App\Services\Categorization;

use App\Enums\VideoResolution;
use App\Models\Category;
use App\Services\Categorization\Pipes\AbstractCategorizationPipe;
use Blacklight\Categorize;
use Illuminate\Support\Facades\Log;

/**
 * Categorization service using Laravel Pipeline.
 *
 * This class is a drop-in replacement for the legacy Blacklight\Categorize
 * with additional features like confidence scoring and debug information.
 */
class CategorizationService
{
    protected CategorizationPipeline $pipeline;

    public function __construct(?CategorizationPipeline $pipeline = null)
    {
        $this->pipeline = $pipeline ?? CategorizationPipeline::createDefault();
    }

    /**
     * Determine category for a release.
     *
     * @param  int|string  $groupId  The usenet group ID
     * @param  string  $releaseName  The name of the release
     * @param  string|null  $poster  The poster name
     * @param  bool  $debug  Whether to include debug information
     * @param  string|null  $sourceName  The raw subject/`releases.name` (NZBSPLIT uploader tag source)
     * @param  string|null  $contentFileName  A file inside the archive, used for its media/document type
     * @return array<string, mixed> The categorization result with category ID and optional debug info
     */
    public function determineCategory(
        int|string $groupId,
        string $releaseName = '',
        ?string $poster = '',
        bool $debug = false,
        ?string $sourceName = null,
        ?string $contentFileName = null,
        bool $knownAdult = false,
    ): array {
        return $this->pipeline->categorize($groupId, $releaseName, $poster, $debug, $sourceName, $contentFileName, $knownAdult);
    }

    /** Only explicit contradictions can displace a valid NZB category. */
    public function determineImportedCategory(?int $supplied, int|string $groupId, string $name, ?string $poster, string $subject): int
    {
        if ($supplied !== null && $supplied >= Category::XXX_ROOT && $supplied <= Category::XXX_OTHER) {
            if ($supplied === Category::XXX_AI || ! AdultContent::hasAiLabel($name, $subject)) {
                return $supplied;
            }

            $result = $this->pipeline->evaluate($groupId, $name, $poster, sourceName: $subject, knownAdult: true);

            return $result->bestResult->categoryId === Category::XXX_AI ? Category::XXX_AI : $supplied;
        }

        $misc = in_array($supplied, [Category::OTHER_MISC, Category::OTHER_HASHED], true);
        if ($supplied !== null && ! $misc && ! SecondaryCategories::eligible($supplied)) {
            return $supplied;
        }

        $result = $this->pipeline->evaluate($groupId, $name, $poster, sourceName: $subject);
        $detected = $result->bestResult->categoryId;
        if ($supplied === null) {
            return $detected;
        }

        $context = $result->context;
        $resolution = VideoResolution::detect($context->releaseName);
        $movie = in_array($supplied, SecondaryCategories::MOVIES, true);
        $chosen = $supplied;
        if ($misc && $resolution !== VideoResolution::Ambiguous && $this->hasImportEvidence($result->bestResult, $context)) {
            $chosen = $detected;
        } elseif ($movie && $detected === Category::TV_ANIME && $context->hasAnimeEpisode()) {
            $chosen = $detected;
        } elseif ($movie && $context->hasEpisodeToken() && in_array($detected, Category::TV_GROUP, true)) {
            $chosen = $detected;
        } elseif (VideoResolution::fromCategory($supplied) !== null) {
            $chosen = $resolution?->category($movie) ?? $supplied;
        }

        if (config('nntmux.categorization.log') && ($supplied !== $detected || $chosen !== $supplied || $resolution === VideoResolution::Ambiguous)) {
            Log::info('categorization.nzb_category_conflict', [
                'release_name' => $context->releaseName,
                'supplied' => $supplied,
                'detected' => $detected,
                'chosen' => $chosen,
                'matched_by' => $result->bestResult->matchedBy,
                'ambiguous_resolution' => $resolution === VideoResolution::Ambiguous,
            ]);
        }

        return $chosen;
    }

    /** A group, poster or quality hint alone cannot identify an imported release. */
    private function hasImportEvidence(CategorizationResult $result, ReleaseContext $context): bool
    {
        if ($result->confidence < 0.8 || str_ends_with($result->matchedBy, '_poster')
            || in_array($result->categoryId, [Category::OTHER_MISC, Category::OTHER_HASHED], true)) {
            return false;
        }

        if (in_array($result->categoryId, Category::TV_GROUP, true)) {
            return $context->hasEpisodeToken() || $context->hasStandaloneSeasonToken() || $context->hasSportSourceTag();
        }
        if (in_array($result->categoryId, Category::MOVIES_GROUP, true)) {
            return $context->matchesPattern('/\b(?:19|20)\d{2}\b/') && ReleaseContent::hasMediaMarkers($context->releaseName);
        }

        return true;
    }

    /**
     * Batch categorize multiple releases.
     *
     * @param  array<string, mixed>  $releases  Array of ['group_id' => x, 'name' => y, 'poster' => z]
     * @return array<string, mixed> Array of categorization results
     */
    public function batchCategorize(array $releases): array
    {
        $results = [];

        foreach ($releases as $release) {
            $groupId = $release['group_id'] ?? $release['groupId'] ?? 0;
            $name = $release['name'] ?? $release['releaseName'] ?? '';
            $poster = $release['poster'] ?? '';

            $results[] = [
                'release' => $release,
                'result' => $this->determineCategory($groupId, $name, $poster),
            ];
        }

        return $results;
    }

    /**
     * Get the underlying pipeline.
     *
     * @return list<array<string, mixed>>
     */
    public function getPipeline(): CategorizationPipeline
    {
        return $this->pipeline;
    }

    /**
     * Add a custom categorizer pipe to the pipeline.
     */
    public function addCategorizer(AbstractCategorizationPipe $pipe): self
    {
        $this->pipeline->addCategorizer($pipe);

        return $this;
    }

    /**
     * Compare pipeline categorization against the legacy Blacklight\Categorize class.
     *
     * Returns an array with 'pipeline', 'legacy', and 'match' keys so callers
     * can verify the new pipeline produces the same results as the old categorizer.
     *
     * @param  int|string  $groupId  The usenet group ID
     * @param  string  $releaseName  The name of the release
     * @return array{pipeline: array{category_id: int, category_name: string}, legacy: array{category_id: int, category_name: string}, match: bool}
     */
    public function compare(int|string $groupId, string $releaseName): array
    {
        // Run the new pipeline categorization
        $pipelineResult = $this->determineCategory($groupId, $releaseName);
        $pipelineCategoryId = $pipelineResult['categories_id'];
        $pipelineCategory = Category::find($pipelineCategoryId);
        $pipelineCategoryName = $pipelineCategory ? $pipelineCategory->title : 'Unknown';

        // Attempt legacy categorization if the class still exists
        $legacyCategoryId = Category::OTHER_MISC;
        $legacyCategoryName = 'Unknown';

        if (class_exists(Categorize::class)) {
            try {
                $legacy = new Categorize;
                /** @var int $legacyCategoryId */
                $legacyCategoryId = (int) $legacy->determineCategory($groupId, $releaseName);
                $legacyCategory = Category::find($legacyCategoryId);
                $legacyCategoryName = $legacyCategory ? $legacyCategory->title : 'Unknown';
            } catch (\Throwable) {
                $legacyCategoryName = 'Legacy error';
            }
        } else {
            $legacyCategoryName = 'Legacy unavailable';
        }

        return [
            'pipeline' => [
                'category_id' => $pipelineCategoryId,
                'category_name' => $pipelineCategoryName,
            ],
            'legacy' => [
                'category_id' => $legacyCategoryId,
                'category_name' => $legacyCategoryName,
            ],
            'match' => $pipelineCategoryId === $legacyCategoryId,
        ];
    }

    /**
     * Get statistics about categorizer usage.
     *
     * @return array<string, mixed>
     */
    public function getCategorizerStats(): array
    {
        $categorizers = $this->pipeline->getCategorizers();

        return $categorizers->map(function ($categorizer) {
            return [
                'name' => $categorizer->getName(),
                'priority' => $categorizer->getPriority(),
                'class' => get_class($categorizer),
            ];
        })->toArray();
    }
}
