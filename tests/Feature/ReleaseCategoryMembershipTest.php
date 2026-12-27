<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Facades\Search;
use App\Models\Category;
use App\Models\Release;
use App\Services\Api\V2\ReleaseMetadata;
use App\Services\Categorization\SecondaryCategories;
use App\Services\Releases\ReleaseCategoryFilter;
use App\Services\Releases\ReleaseQueryConditions;
use App\Services\Search\Drivers\ElasticSearchDriver;
use App\Services\Search\Drivers\ManticoreSearchDriver;
use App\Support\ReleaseSearchIndexDocument;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Manticoresearch\Client;
use Manticoresearch\Search as IndexSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

final class ReleaseCategoryMembershipTest extends TestCase
{
    public static function overlaps(): iterable
    {
        yield '3D movie' => [2050, 'Film.2025.3D.1080p.BluRay.x265', true, [2040, 2060]];
        yield 'UHD wins' => [2045, 'Film 2160p 3D Blu-Ray x265', true, [2050, 2060]];
        yield 'codec primary' => [2090, 'Film_1080p_3D_BluRay_x265', true, [2040, 2050]];
        yield 'movie in HD' => [2040, 'Film.1080p.BluRay.x265', true, [2060, 2090]];
        yield 'TV' => [5045, 'Show.S01E01.2160p.WEB-DL.x265', true, [5010, 5090]];
        yield 'web disabled' => [5045, 'Show.S01E01.2160p.WEB-DL.x265', false, [5090]];
        yield 'web only disabled' => [5040, 'Show.S01E01.1080p.WEB-DL', false, []];
        yield 'no 3D or BluRay in TV' => [5040, 'Show.S01E01.3D.1080p.BluRay', true, []];
        yield 'mixed resolution' => [2050, 'Film.3D.1080p.2160p', true, [2045]];
        yield 'one signal' => [5040, 'Show.S01E01.1080p.x264', true, []];
        yield 'ambiguous tokens' => [2040, 'Film.3Days.1080p.x265test', true, []];
        yield 'SD disc' => [2070, 'Film.480p.DVD9', true, [2030]];
        foreach ([2010, 5020, 5060, 5070, 5080, 2999, 5999, 3010, 6040] as $primary) {
            yield "exclusive {$primary}" => [$primary, 'Show.1080p.WEB-DL.x265', true, []];
        }
    }

    #[DataProvider('overlaps')]
    public function test_only_explicit_overlaps_get_extra_categories(int $primary, string $name, bool $web, array $expected): void
    {
        self::assertSame($expected, SecondaryCategories::resolve($primary, $name, $web));
    }

    public function test_memberships_follow_changes_and_deletion_without_backfilling_old_releases(): void
    {
        Schema::enableForeignKeyConstraints();
        Schema::create('root_categories', static function (Blueprint $table): void {
            $table->increments('id');
        });
        Schema::create('releases', static function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('categories_id');
            $table->string('searchname');
            $table->integer('grabs')->default(0);
        });
        $values = ['categories_id' => Category::MOVIE_HD, 'searchname' => 'Film.1080p.3D.BluRay'];
        $old = DB::table('releases')->insertGetId($values);
        $this->createReleaseCategoriesTable();
        Search::shouldReceive('updateRelease')->andReturnNull();
        $historical = Release::findOrFail($old);
        $historical->grabs = 1;
        $historical->save();
        $this->assertDatabaseCount('release_categories', 0);

        $release = Release::query()->forceCreate($values);
        $this->assertDatabaseCount('release_categories', 2);
        $query = new ReleaseQueryConditions;
        $query->addCategories([2050, 2060], []);
        $rows = DB::table('releases as r')->select('r.id')->selectRaw(SecondaryCategories::PROJECTION)
            ->whereRaw($query->predicate())->get();
        self::assertSame([$release->id], $rows->pluck('id')->all());
        self::assertEqualsCanonicalizing([2050, 2060], SecondaryCategories::ids($rows->first()->secondary_category_ids));
        $query = new ReleaseQueryConditions;
        $query->addCategories([2040, 2060], [2050]);
        self::assertSame([$old], DB::table('releases as r')->whereRaw($query->predicate())->pluck('id')->all());
        self::assertFalse(ReleaseCategoryFilter::needsSecondary(Category::MOVIES_GROUP));

        $release->searchname = 'Film.1080p.x265';
        $release->save();
        $this->assertDatabaseCount('release_categories', 1);
        $this->assertDatabaseHas('release_categories', ['releases_id' => $release->id, 'categories_id' => 2090]);
        SecondaryCategories::update(Release::query()->whereKey($release->id), ['categories_id' => Category::MOVIE_FOREIGN]);
        $this->assertDatabaseCount('release_categories', 0);
        SecondaryCategories::update(Release::query()->whereKey($release->id), ['categories_id' => Category::MOVIE_HD]);
        $this->assertDatabaseCount('release_categories', 1);
        DB::table('releases')->where('id', $release->id)->delete();
        $this->assertDatabaseCount('release_categories', 0);
    }

    public function test_links_to_each_assigned_category_render_with_the_same_parent(): void
    {
        $this->blade('<x-release-category-link category-name="Movies > HD" secondary-ids="2050,2060" :secondary-labels="$labels" />',
            ['labels' => [2050 => '3D', 2060 => 'BluRay']])
            ->assertSeeTextInOrder(['Movies > HD', 'Movies > 3D', 'Movies > BluRay'])
            ->assertSee('/browse/Movies/HD')
            ->assertSee('/browse/Movies/3D')
            ->assertSee('/browse/Movies/BluRay');
    }

    public function test_index_projection_preserves_only_stored_memberships_and_v2_returns_all_ids(): void
    {
        Schema::create('categories', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
        });
        DB::table('categories')->insert([['id' => 2040, 'title' => 'HD'], ['id' => 2050, 'title' => '3D']]);
        $row = ['id' => 5, 'searchname' => 'Film.1080p.3D.BluRay', 'categories_id' => 2040];
        self::assertSame([], ReleaseSearchIndexDocument::normalize($row)['secondary_category_ids']);
        $document = ReleaseSearchIndexDocument::normalize($row + ['secondary_category_ids' => '2050,2060']);
        $api = ReleaseSearchIndexDocument::toApiRow(ReleaseSearchIndexDocument::normalizeForBulk($document));
        $metadata = (new ReleaseMetadata([$api], ''))->fields($api, '');
        self::assertSame(2040, $metadata['categories']['id']);
        self::assertSame([2040, 2050, 2060], $metadata['categoryIds']);
        self::assertSame(['HD', '3D', null], array_column($metadata['categories']['subcategories'], 'name'));
    }

    public function test_drivers_require_a_category_match_and_veto_excluded_memberships(): void
    {
        $criteria = ['category_ids' => [2040, 2060], 'excluded_category_ids' => [2050]];
        $driver = (new ReflectionClass(ManticoreSearchDriver::class))->newInstanceWithoutConstructor();
        $search = new IndexSearch(new Client);
        (new ReflectionMethod($driver, 'applyManticoreReleaseIndexFilters'))->invoke($driver, $search, $criteria);
        $filter = $search->compile()['query']['bool'];
        self::assertSame([['in' => ['categories_id' => [2040, 2060]]], ['in' => ['secondary_category_ids' => [2040, 2060]]]], $filter['must'][0]['bool']['should']);
        self::assertContains(['in' => ['secondary_category_ids' => [2050]]], $filter['must_not']);
        self::assertContains(['in' => ['categories_id' => [2050]]], $filter['must_not']);

        $elastic = (new ReflectionClass(ElasticSearchDriver::class))->newInstanceWithoutConstructor();
        $filters = (new ReflectionMethod($elastic, 'buildElasticsearchReleaseFilters'))->invoke($elastic, $criteria);
        self::assertSame(1, $filters[0]['bool']['minimum_should_match']);
        self::assertSame([2040, 2060], $filters[0]['bool']['should'][1]['terms']['secondary_category_ids']);
        self::assertSame([2050], $filters[1]['bool']['must_not'][0]['bool']['should'][1]['terms']['secondary_category_ids']);
    }
}
