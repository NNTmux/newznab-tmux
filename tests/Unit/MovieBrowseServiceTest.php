<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\MovieBrowseService;
use App\Support\MovieReleaseFilters;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class MovieBrowseServiceTest extends TestCase
{
    public function test_valid_years_are_kept_as_exact_strings(): void
    {
        foreach (['2020', '1999', '1900', '2099'] as $year) {
            $request = Request::create('/Movies', 'GET', ['year' => $year]);
            $this->assertSame(['year' => $year], MovieBrowseService::catalogFilters($request));
        }
    }

    public function test_invalid_years_and_ratings_cannot_modify_the_selection(): void
    {
        foreach (['invalid', '1899', '2100', '20', '20200', ['2020']] as $invalid) {
            $request = Request::create('/Movies', 'GET', ['year' => $invalid, 'rating' => $invalid]);
            $this->assertSame([], MovieBrowseService::catalogFilters($request));
        }
    }

    public function test_filters_use_canonical_order_and_ignore_unknown_fields(): void
    {
        $request = Request::create('/Movies', 'GET', [
            'rating' => 7, 'page' => 5, 'actors' => [], 'title' => ' Film ', 'director' => 'Director',
        ]);
        $this->assertSame(['title' => 'Film', 'director' => 'Director', 'rating' => '7'], MovieBrowseService::catalogFilters($request));
    }

    public function test_unknown_release_options_fall_back_to_newest_first(): void
    {
        $request = Request::create('/movie/1234567', 'GET', ['source' => ['web-dl'], 'resolution' => 'any', 'sort' => 'random']);
        $filters = MovieReleaseFilters::fromRequest($request);
        $this->assertSame('', $filters->source);
        $this->assertSame('', $filters->resolution);
        $this->assertSame('posted_desc', $filters->sort);
    }
}
