<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\RssController;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class RssParameterParsingTest extends TestCase
{
    /**
     * @param  array<string, string>  $query
     */
    #[Test]
    #[DataProvider('itemCounts')]
    public function feed_item_count_comes_from_num_and_never_exceeds_one_hundred(array $query, int $expected): void
    {
        [, , , $itemCount] = $this->parse($query);

        $this->assertSame($expected, $itemCount);
    }

    /**
     * @return array<string, array{array<string, string>, int}>
     */
    public static function itemCounts(): array
    {
        return [
            'no number asked for' => [[], 100],
            'num' => [['num' => '50'], 50],
            'num above the maximum' => [['num' => '500'], 100],
            'limit is another name for num' => [['limit' => '25'], 25],
            'num wins over limit' => [['num' => '10', 'limit' => '60'], 10],
            'zero' => [['num' => '0'], 100],
            'negative' => [['num' => '-3'], 100],
            'not a number' => [['num' => 'abc'], 100],
        ];
    }

    #[Test]
    public function non_numeric_show_and_anidb_ids_are_ignored_instead_of_erroring(): void
    {
        [$show] = $this->parse(['show' => 'abc']);
        [, $anidb] = $this->parse(['anidb' => '1 OR 1=1']);
        [$numericShow] = $this->parse(['show' => '42']);

        $this->assertSame(-1, $show);
        $this->assertSame(-1, $anidb);
        $this->assertSame(42, $numericShow);
    }

    /**
     * @param  array<string, string>  $query
     * @return array<int, mixed>
     */
    private function parse(array $query): array
    {
        $controller = (new \ReflectionClass(RssController::class))->newInstanceWithoutConstructor();

        return (new \ReflectionMethod($controller, 'parseCommonRssParams'))->invoke($controller, Request::create('/rss/full-feed', 'GET', $query));
    }
}
