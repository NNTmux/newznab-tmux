<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Data\Api\CategoryData;
use App\Models\Category;
use App\Models\Genre;
use App\Models\RootCategory;
use App\Models\UsenetGroup;
use App\Services\Api\V2\ApiV2Contract;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\RegistrationStatusService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

final readonly class ApiCapabilitiesService
{
    public function __construct(
        private RegistrationStatusService $registrationStatus,
        private ApiQueryParameters $queryParameters,
    ) {}

    /** @return array<string, mixed> */
    public function v1(bool $includeCatalogs): array
    {
        $server = Cache::remember('api_v1_server_metadata', 600, static function (): array {
            $site = app(ConfigurationProvider::class)->site();
            $url = url('/');

            return [
                'title' => config('app.name'),
                'strapline' => $site->strapline,
                'email' => config('mail.from.address'),
                'meta' => $site->metaKeywords,
                'url' => $url,
                'image' => $url.'/assets/images/tmux_logo.png',
            ];
        });

        if (! $includeCatalogs) {
            return ['server' => $server];
        }

        $data = [
            'server' => $server,
            'limits' => $this->limits(),
            'searching' => [
                'search' => ['available' => 'yes', 'supportedParams' => 'q,group,minsize,maxsize,maxage,cat,limit,offset,attrs,extended,del,sort'],
                'tv-search' => ['available' => 'yes', 'supportedParams' => 'q,vid,tvdbid,traktid,rid,tvmazeid,imdbid,tmdbid,season,ep,cat,minsize,maxsize,maxage,limit,offset,attrs,extended,del,sort'],
                'movie-search' => ['available' => 'yes', 'supportedParams' => 'q,imdbid,tmdbid,traktid,genre,cat,minsize,maxsize,maxage,limit,offset,attrs,extended,del,sort'],
                'audio-search' => ['available' => 'yes', 'supportedParams' => 'q,cat,minsize,maxsize,maxage,group,limit,offset,attrs,extended,del,sort'],
                'book-search' => ['available' => 'yes', 'supportedParams' => 'q,title,author,cat,minsize,maxsize,maxage,group,limit,offset,attrs,extended,del,sort'],
                'anime-search' => ['available' => 'yes', 'supportedParams' => 'q,anidbid,anilistid,cat,minsize,maxsize,maxage,limit,offset,attrs,extended,del,sort'],
            ],
        ];
        $status = $this->registrationStatus();
        $data['registration'] = $this->registration($status);
        $catalogs = Cache::remember('api_v1_caps_catalogs', 600, fn (): array => [
            'categories' => Category::getForMenu(),
            'groups' => $this->groups(),
            'genres' => $this->genres(),
        ]);
        $data['categories'] = $catalogs['categories'];
        $data['groups'] = $catalogs['groups'];
        $data['genres'] = $catalogs['genres'];

        return $data;
    }

    /** @return array<string, mixed> */
    public function v2(): array
    {
        $data = Cache::remember('api_v2_capabilities_json_v4', 600, function (): array {
            return [
                'server' => [
                    'title' => config('app.name'),
                    'strapline' => app(ConfigurationProvider::class)->site()->strapline,
                    'email' => config('mail.from.address'),
                    'url' => url('/'),
                ],
                'categories' => Category::getForApi()
                    ->map(static fn (RootCategory $category): array => CategoryData::fromCategory($category)->toArray())
                    ->values()->all(),
                'groups' => $this->groups('lastUpdate'),
                'genres' => $this->genres('categoryId'),
            ];
        });

        $data['api'] = [
            'name' => 'NNTmux', 'version' => '2', 'format' => 'json',
            'authentication' => ['bearer', 'api_token'], 'pagination' => ['offset', 'cursor'],
            'features' => ['httpQuery' => true, 'structuredMetadata' => true, 'extendedMetadata' => true, 'usageInformation' => true],
        ];
        foreach (ApiV2Contract::endpoints() as $route => $endpoint) {
            $name = match ($route) {
                'getnzb' => 'getNzb',
                'nzbadd' => 'nzbAdd',
                default => $route,
            };
            $data['endpoints'][$name] = $endpoint;
        }
        foreach (ApiV2Contract::SEARCHES as $name => [$key, $ids]) {
            $data['searching'][$key] = ['available' => 'yes', 'supportedParams' => implode(',', [...$ids, ...$data['endpoints'][$name]['filters']])];
        }

        $data = ['server' => $data['server'], 'limits' => $this->limits()] + $data;
        $status = $this->registrationStatus();
        $data['registration'] = $this->registration($status);

        return $data;
    }

    /**
     * Read outside the capabilities cache so changed limits are advertised immediately.
     *
     * @return array{max: int, default: int}
     */
    private function limits(): array
    {
        return ['max' => $this->queryParameters->maxLimit(), 'default' => $this->queryParameters->defaultLimit()];
    }

    /** @return list<array<string, mixed>> */
    private function groups(string $lastUpdateKey = 'lastupdate'): array
    {
        if (! Schema::hasTable('usenet_groups')) {
            return [];
        }

        return UsenetGroup::query()->where('active', 1)->orderBy('name')
            ->get(['name', 'description', 'last_updated'])
            ->map(static fn (UsenetGroup $group): array => [
                'name' => $group->name,
                'description' => (string) ($group->description ?? ''),
                $lastUpdateKey => $group->last_updated ? Carbon::parse($group->last_updated)->toRfc2822String() : '',
            ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function genres(string $categoryKey = 'categoryid'): array
    {
        if (! Schema::hasTable('genres')) {
            return [];
        }

        return Genre::query()->enabled()->orderBy('title')->get(['id', 'title', 'type'])
            ->map(static fn (Genre $genre): array => [
                'id' => $genre->id,
                'name' => $genre->title,
                $categoryKey => (int) ($genre->type ?? 0),
            ])->values()->all();
    }

    /** @param array{available: bool, is_open: bool} $status
     * @return array{available: string, open: string}
     */
    private function registration(array $status): array
    {
        return [
            'available' => $status['available'] ? 'yes' : 'no',
            'open' => $status['is_open'] ? 'yes' : 'no',
        ];
    }

    /** @return array{available: bool, is_open: bool} */
    private function registrationStatus(): array
    {
        return Cache::remember('api_registration_status', 15, function (): array {
            $status = $this->registrationStatus->resolve();

            return [
                'available' => $status['available'],
                'is_open' => $status['is_open'],
            ];
        });
    }
}
