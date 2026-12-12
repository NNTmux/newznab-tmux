<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Predb;
use App\Models\UsenetGroup;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The name lookups additional processing runs per release: plain rows, only the columns that are read.
 */
final class AdditionalProcessingLookupQueryTest extends TestCase
{
    private const array TABLES = ['predb', 'categories', 'root_categories', 'usenet_groups'];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('predb', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title');
            $table->string('source')->default('');
        });
        Schema::create('root_categories', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title');
        });
        Schema::create('categories', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title');
            $table->unsignedInteger('root_categories_id')->nullable();
        });
        Schema::create('usenet_groups', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
        });
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    #[Test]
    public function a_predb_title_lookup_returns_only_the_id_and_title(): void
    {
        DB::table('predb')->insert(['id' => 7, 'title' => 'Some.Show.S01.1080p.WEB-GRP', 'source' => 'srrdb']);

        $row = Predb::findByTitle('Some.Show.S01.1080p.WEB-GRP');

        $this->assertNotNull($row);
        $this->assertNotInstanceOf(Predb::class, $row);
        $this->assertSame(['id' => 7, 'title' => 'Some.Show.S01.1080p.WEB-GRP'], (array) $row);
    }

    #[Test]
    public function a_predb_title_lookup_returns_null_for_an_unknown_title(): void
    {
        $this->assertNull(Predb::findByTitle('Not.In.PreDB-GRP'));
    }

    #[Test]
    public function a_category_name_is_read_with_its_parent_in_one_query(): void
    {
        DB::table('root_categories')->insert(['id' => 2000, 'title' => 'Movies']);
        DB::table('categories')->insert(['id' => 2040, 'title' => 'HD', 'root_categories_id' => 2000]);
        DB::enableQueryLog();

        $name = Category::getNameByID(2040);

        $this->assertSame('Movies -> HD', $name);
        $this->assertCount(1, DB::getQueryLog());
    }

    #[Test]
    public function an_unknown_category_has_an_empty_name(): void
    {
        $this->assertSame('', Category::getNameByID(9999));
    }

    #[Test]
    public function a_group_name_is_read_by_id_and_is_empty_for_an_unknown_group(): void
    {
        DB::table('usenet_groups')->insert(['id' => 3, 'name' => 'alt.binaries.example']);

        $this->assertSame('alt.binaries.example', UsenetGroup::getNameByID(3));
        $this->assertSame('', UsenetGroup::getNameByID(4));
    }
}
