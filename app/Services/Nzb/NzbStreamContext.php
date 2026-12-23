<?php

declare(strict_types=1);

namespace App\Services\Nzb;

use App\Services\Binaries\CollectionCompletion;

/**
 * What the NZB writer needs while streaming a release's binaries into the temporary file.
 */
final class NzbStreamContext
{
    /** @var array<int, CollectionCompletion> */
    private array $coverage = [];

    public int $bytes = 0;

    public int $files = 0;

    /**
     * @param  array<int, object>  $collections  Collection rows keyed by id
     * @param  array<int, list<string>>  $groupsByCollection
     * @param  list<int>  $collectionIds
     */
    public function __construct(
        public readonly array $collections,
        public readonly array $groupsByCollection,
        public readonly array $collectionIds,
        public readonly string $path,
        public readonly string $tempPath,
    ) {}

    public function recordFile(object $binary, int $segments): void
    {
        $this->files++;
        $coverage = $this->coverage[(int) $binary->collections_id] ??= new CollectionCompletion;
        $coverage->add((string) $binary->name, (int) $binary->filenumber, (int) $binary->totalparts, $segments);
    }

    public function completion(int $threshold): ?float
    {
        $expected = $received = 0;
        foreach ($this->collections as $id => $collection) {
            $coverage = $this->coverage[$id] ?? null;
            if ($coverage === null || ! $coverage->eligible((int) $collection->totalfiles, $threshold, (string) $collection->subject)) {
                return null;
            }
            $expected += $coverage->expected;
            $received += $coverage->received;
        }

        return $expected > 0 ? 100 * $received / $expected : null;
    }
}
