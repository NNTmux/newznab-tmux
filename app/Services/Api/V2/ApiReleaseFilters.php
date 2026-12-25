<?php

declare(strict_types=1);

namespace App\Services\Api\V2;

use App\Enums\SecondarySearchIndex;
use App\Facades\Search;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class ApiReleaseFilters
{
    /** @param array<string,string> $metadata */
    public function __construct(
        public int $minAge,
        public int $maxSize,
        public array $metadata,
    ) {}

    public static function fromRequest(Request $request, string $endpoint): self
    {
        $fields = match ($endpoint) {
            'audio' => ['artist', 'album', 'year'],
            'books' => ['author', 'title'],
            'movies' => ['year'],
            default => [],
        };
        $metadata = [];
        foreach ($fields as $field) {
            if ($request->filled($field)) {
                $metadata[$field] = (string) $request->input($field);
            }
        }

        return new self((int) $request->input('minage'), (int) $request->input('maxsize'), $metadata);
    }

    /** @return array<string,int> */
    public function indexCriteria(): array
    {
        return ['max_size' => $this->maxSize, 'max_date' => $this->minAge > 0 ? max(1, now()->subSeconds($this->minAge * 86400)->timestamp) : 0];
    }

    /** Additional constraints for the existing SQL paths, which alias releases as r. */
    public function sql(int $maxAge): string
    {
        $sql = $this->maxSize > 0 ? ' AND r.size <= '.$this->maxSize : '';
        if ($this->minAge > 0) {
            $sql .= " AND r.postdate <= '".now()->subSeconds($this->minAge * 86400)->toDateTimeString()."'";
        }
        if ($maxAge > 0) {
            $sql .= " AND r.postdate >= '".now()->subSeconds($maxAge * 86400)->toDateTimeString()."'";
        }

        return $sql;
    }

    /** @return list<int> */
    public function metadataIds(SecondarySearchIndex $index, string $text): array
    {
        $music = $index === SecondarySearchIndex::Music;
        $query = DB::table($music ? 'musicinfo' : 'bookinfo')->select('id');
        foreach ($this->metadata as $key => $value) {
            $column = match ($key) {
                default => throw new \LogicException('Unsupported metadata filter'),
                'artist' => 'artist', 'author' => 'author', 'album','title' => 'title', 'year' => 'year',
            };
            if ($key === 'year') {
                $query->where($column, $value);
            } else {
                $query->whereRaw("$column LIKE ? ESCAPE '!'", [self::pattern($value)]);
            }
        }
        if ($text !== '') {
            $creator = $music ? 'artist' : 'author';
            foreach (preg_split('/\s+/u', $text, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $term) {
                $query->whereRaw("(title LIKE ? ESCAPE '!' OR $creator LIKE ? ESCAPE '!')", [self::pattern($term), self::pattern($term)]);
            }
        }

        // Use the text index for candidates, then verify each field against its own column.
        // Year-only queries and index misses can still use the local metadata tables.
        $terms = trim(implode(' ', [$text, $this->metadata['artist'] ?? $this->metadata['author'] ?? '', $this->metadata['album'] ?? $this->metadata['title'] ?? '']));
        if ($terms !== '' && Search::isAvailable()) {
            $candidates = Search::searchSecondary($index, $terms, 2000)['id'];
            if ($candidates !== []) {
                $query->whereIntegerInRaw('id', $candidates);
            }
        }

        return $query->orderByDesc('id')->limit(2000)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    private static function pattern(string $value): string
    {
        return '%'.strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }
}
