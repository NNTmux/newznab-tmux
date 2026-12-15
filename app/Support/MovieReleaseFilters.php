<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;

final readonly class MovieReleaseFilters
{
    public const array RESOLUTIONS = ['720p' => '720p', '1080p' => '1080p', '2160p' => '2160p / 4K'];

    public const array SOURCES = ['bluray' => 'Blu-ray', 'web-dl' => 'WEB-DL', 'webrip' => 'WEBRip'];

    public const array SORTS = ['posted_desc' => 'Newest first', 'posted_asc' => 'Oldest first', 'size_desc' => 'Largest first', 'size_asc' => 'Smallest first'];

    private const array ALIASES = [
        '720p' => ['720p'],
        '1080p' => ['1080p'],
        '2160p' => ['2160p', '4k'],
        'bluray' => ['bluray', 'blu-ray', 'bdrip', 'brrip'],
        'web-dl' => ['web-dl', 'webdl', 'web.dl', 'web dl'],
        'webrip' => ['webrip', 'web-rip', 'web.rip', 'web rip'],
    ];

    private function __construct(
        public string $resolution,
        public string $source,
        public string $q,
        public string $sort,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $value = static fn (string $key): string => is_string($request->input($key)) ? trim($request->input($key)) : '';

        $resolution = $value('resolution');
        $source = $value('source');
        $sort = $value('sort');

        return new self(
            isset(self::RESOLUTIONS[$resolution]) ? $resolution : '',
            isset(self::SOURCES[$source]) ? $source : '',
            mb_substr($value('q'), 0, 255),
            isset(self::SORTS[$sort]) ? $sort : 'posted_desc',
        );
    }

    public function apply(Builder $query): void
    {
        foreach ([$this->resolution, $this->source] as $filter) {
            if ($filter !== '') {
                $query->where(function (Builder $group) use ($filter): void {
                    foreach (self::ALIASES[$filter] as $alias) {
                        $group->orWhereRaw('LOWER(r.searchname) LIKE ?', ['%'.$alias.'%']);
                    }
                });
            }
        }

        if ($this->q !== '') {
            $term = strtr(mb_strtolower($this->q), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("LOWER(r.searchname) LIKE ? ESCAPE '!'", ['%'.$term.'%']);
        }

        [$field, $direction] = explode('_', $this->sort);
        $query->orderBy($field === 'size' ? 'r.size' : 'r.postdate', $direction)->orderByDesc('r.id');
    }

    public static function quality(string $name): string
    {
        $labels = [];
        foreach ([self::RESOLUTIONS, self::SOURCES] as $options) {
            foreach ($options as $key => $label) {
                foreach (self::ALIASES[$key] as $alias) {
                    if (stripos($name, $alias) !== false) {
                        $labels[] = $key === '2160p' ? '2160p' : $label;
                        break 2;
                    }
                }
            }
        }

        return implode(' ', $labels);
    }
}
