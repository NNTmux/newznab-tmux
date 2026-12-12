<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\NfoService;
use App\Services\NNTP\NNTPService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Storing an NFO found by additional processing ({@see NfoService::addAlternateNfo()}).
 */
final class AlternateNfoStorageTest extends TestCase
{
    private const int RELEASE_ID = 5;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('releases', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('guid');
            $table->integer('nfostatus')->default(-1);
        });
        Schema::create('release_nfos', function (Blueprint $table): void {
            $table->unsignedInteger('releases_id')->primary();
            $table->binary('nfo')->nullable();
        });
        DB::table('releases')->insert(['id' => self::RELEASE_ID, 'guid' => 'abc123']);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('release_nfos');
        Schema::dropIfExists('releases');

        parent::tearDown();
    }

    #[Test]
    public function an_accepted_nfo_is_stored_and_the_release_is_marked_as_having_one(): void
    {
        $nfo = 'Release notes for the first NFO';

        $stored = $this->serviceAcceptingEveryNfo()->addAlternateNfo($nfo, $this->release(), $this->createStub(NNTPService::class));

        $this->assertTrue($stored);
        $this->assertSame(NfoService::NFO_FOUND, (int) DB::table('releases')->where('id', self::RELEASE_ID)->value('nfostatus'));
        $this->assertSame($nfo, $this->storedNfo());
    }

    #[Test]
    public function a_second_nfo_for_the_same_release_does_not_replace_the_stored_one(): void
    {
        $service = $this->serviceAcceptingEveryNfo();
        $first = 'Release notes for the first NFO';
        $second = 'Different notes from a second file';
        $service->addAlternateNfo($first, $this->release(), $this->createStub(NNTPService::class));

        $stored = $service->addAlternateNfo($second, $this->release(), $this->createStub(NNTPService::class));

        $this->assertTrue($stored);
        $this->assertSame(1, DB::table('release_nfos')->count());
        $this->assertSame($first, $this->storedNfo());
    }

    /**
     * NFO detection inspects the content with external tools; it is not what these tests are about.
     */
    private function serviceAcceptingEveryNfo(): NfoService
    {
        return new class extends NfoService
        {
            public function isNFO(bool|string &$possibleNFO, string $guid): bool
            {
                return true;
            }
        };
    }

    /**
     * A release whose completion is already known, so storing the NFO does not go on to parse the NZB.
     */
    private function release(): object
    {
        return (object) ['id' => self::RELEASE_ID, 'guid' => 'abc123', 'completion' => 100, 'groups_id' => 1];
    }

    private function storedNfo(): string
    {
        $compressed = (string) DB::table('release_nfos')->where('releases_id', self::RELEASE_ID)->value('nfo');

        return (string) gzuncompress(substr($compressed, 4));
    }
}
