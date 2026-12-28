<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Binaries\HeaderParser;
use App\Services\CollectionsCleaningService;
use App\Support\CollectionSubject;
use App\Support\SubjectFileCounter;
use Database\Seeders\CollectionRegexesTableSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CollectionAnalysisTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::connection()->getPdo()->createFunction('REGEXP',
            static fn (string $pattern, string $group): int => (int) preg_match('~'.$pattern.'~i', $group), 2);
        DB::statement('CREATE TABLE collection_regexes (id INTEGER PRIMARY KEY, group_regex TEXT, regex TEXT, status INT, ordinal INT, description TEXT)');
    }

    public function test_terminal_segment_and_valid_file_counter_are_independent(): void
    {
        $parts = HeaderParser::splitSubject('Upload (2/12) "Movie.part2.rar" yEnc (3/56)');
        $this->assertSame(['Upload (2/12) "Movie.part2.rar" yEnc', '3', '56'], array_slice($parts, 1));
        $this->assertSame(['filenumber' => 2, 'totalfiles' => 12], SubjectFileCounter::parse($parts[1]));
        $this->assertNull(HeaderParser::splitSubject('Upload (2/12) "Movie.part2.rar" yEnc'));
        $this->assertNull(HeaderParser::splitSubject(' Usenet Index Post (1/1)'));
        $this->assertSame('Upload yEnc', HeaderParser::splitSubject('Upload (1/2)')[1]);
        $this->assertSame('Upload yEnc', HeaderParser::splitSubject('Upload yEnc (1/2) trailing')[1]);
        foreach (['Books 2026-109', 'Title [89/36]', 'Title (1/0)', '"Title (1/2).mkv"'] as $s) {
            $this->assertNull(SubjectFileCounter::parse($s));
            $this->assertSame($s, SubjectFileCounter::strip($s));
        }
        $this->assertSame(['filenumber' => 0, 'totalfiles' => 12], SubjectFileCounter::parse('2026-109 [00/12] "set.nzb"'));
    }

    public function test_stems_preserve_digits_and_cross_post_identity(): void
    {
        $cleaner = new CollectionsCleaningService(false);
        $keys = [];
        foreach (['Set42.part01.rar', 'Set42.part02.rar', 'Set42.rar', 'Set42.r00', 'Set42.7z.001', 'Set42.zip.002', 'Set42.par2', 'Set42.vol00-01.par2', 'Set42.vol01+02.PAR2', 'Set42.mkv.001', 'Set42.mkv', 'Set42.jpg', 'Set42.nfo', 'Set42.mp4.mp4'] as $i => $file) {
            $match = $cleaner->collectionsCleaner('['.($i + 1).'/14] - "'.$file.'" yEnc', 'alt.binaries.'.($i % 2));
            $this->assertSame('Set42', $match['name'], $file);
            $keys[] = CollectionSubject::key($match, 14);
        }
        $this->assertCount(1, array_unique($keys));
        foreach (['Show.S01E01', 'Show.S01E02', 'ABC123', 'ABC789', 'Show.2026'] as $stem) {
            $this->assertSame($stem, $cleaner->collectionsCleaner('[1/3] "'.$stem.'.mkv" yEnc')['name']);
        }
        $this->assertNotSame(CollectionSubject::key(['id' => -50, 'name' => 'Set1'], 23), CollectionSubject::key(['id' => -50, 'name' => 'Set12'], 3));
        $this->assertSame('Set42', $cleaner->collectionsCleaner('[1/3] - "Set42.part01.rar""102400" yEnc')['name']);
        $this->assertSame('Movie', $cleaner->collectionsCleaner('"Movie.001" yEnc')['name']);
        foreach (['1', '2'] as $number) {
            $this->assertSame('Bundle', $cleaner->collectionsCleaner('[1/22] - "Bundle_'.$number.'.nfo" yEnc', 'alt.binaries.ebooks')['name']);
        }
        $this->assertNotSame($cleaner->collectionsCleaner('[1/3] - "randomName.a1x" yEnc')['name'], $cleaner->collectionsCleaner('[1/3] - "randomName.b2x" yEnc')['name']);
        $opaque = str_repeat('aB01', 16);
        $this->assertSame(['id' => CollectionSubject::OPAQUE, 'name' => $opaque], $cleaner->collectionsCleaner($opaque.' yEnc'));
    }

    public function test_stock_rule_updates_are_repeatable_and_preserve_customizations(): void
    {
        $migration = require database_path('migrations/2026_12_28_111743_improve_collection_regexes.php');
        foreach (CollectionRegexesTableSeeder::originalRules() as $rule) {
            if (in_array($rule['id'], [107, 111, 113, 590], true)) {
                DB::table('collection_regexes')->insert($rule);
            }
        }
        $custom = '/^(?P<match0>Custom)/';
        DB::table('collection_regexes')->where('id', 111)->update(['regex' => $custom]);
        DB::table('collection_regexes')->where('id', 107)->update(['status' => 0, 'ordinal' => 79]);
        $migration->up();
        $migration->up();
        $this->assertSame($custom, DB::table('collection_regexes')->where('id', 111)->value('regex'));
        $this->assertDatabaseHas('collection_regexes', ['id' => 107, 'status' => 0, 'ordinal' => 79]);
        $cleaner = new CollectionsCleaningService(false);
        foreach (['Show.S01E01.mp4', 'Show.S01E01.vol00-01.par2', 'Show.S01E01.vol00+01.par2'] as $file) {
            $this->assertSame(['id' => 113, 'name' => '/06] - "Show.S01E01'], $cleaner->collectionsCleaner('[01/06] - "'.$file.'" yEnc', 'alt.binaries.boneless'));
        }
        $migration->down();
        $this->assertStringContainsString('\+\d+', DB::table('collection_regexes')->where('id', 113)->value('regex'));
        $this->assertSame($custom, DB::table('collection_regexes')->where('id', 111)->value('regex'));
    }

    public function test_seeded_rules_preserve_audiobook_codes_and_ordinary_music(): void
    {
        (new CollectionRegexesTableSeeder)->run();
        $cleaner = new CollectionsCleaningService(false);
        foreach (['CodeAlpha', 'CodeBravo'] as $code) {
            foreach (['rar', '7z.001', 'vol00+01.par2'] as $suffix) {
                $this->assertSame(['id' => CollectionSubject::AUDIOBOOK, 'name' => $code], $cleaner->collectionsCleaner('abook.link - [01/12] - "'.$code.'.'.$suffix.'" yEnc', 'alt.binaries.mp3.abooks'));
            }
        }
        $this->assertSame('CodeAlpha', $cleaner->collectionsCleaner('abook.link - [00/12] - "CodeAlpha.nzb" - 12.5 KB yEnc', 'alt.binaries.mp3.abooks')['name']);
        $this->assertSame(590, $cleaner->collectionsCleaner('As requested Author Books - [025/356] - "Author - Track01.mp3" yEnc', 'alt.binaries.mp3.abooks')['id']);
        foreach (DB::table('collection_regexes')->pluck('regex') as $regex) {
            $this->assertNotFalse(preg_match($regex, ''));
        }
    }

    public function test_database_report_is_scoped_and_read_only(): void
    {
        DB::statement('CREATE TABLE collections (id INT, groups_id INT)');
        DB::statement('CREATE TABLE usenet_groups (id INT, name TEXT)');
        DB::statement('CREATE TABLE binaries (collections_id INT, name TEXT, totalparts INT, currentparts INT)');
        DB::statement("INSERT INTO usenet_groups VALUES (1,'alt.binaries.one'),(2,'alt.binaries.two')");
        DB::statement('INSERT INTO collections VALUES (1,1),(2,1),(3,2)');
        foreach ([1, 2, 3] as $id) {
            DB::table('binaries')->insert(['collections_id' => $id, 'name' => '[1/1] "Show.mkv" yEnc', 'totalparts' => 2, 'currentparts' => 2]);
        }
        $this->artisan('cbp:analyze-regexes', ['--group' => 'alt.binaries.one'])
            ->expectsOutputToContain('2 sources, 2 subjects, 100.0% complete')
            ->expectsOutputToContain('Possible collisions: 1')->assertSuccessful();
        $this->assertSame(3, DB::table('binaries')->count());
    }

    public function test_nzb_report_detects_splits_and_ignores_companion_images(): void
    {
        $dir = sys_get_temp_dir().'/regex-'.bin2hex(random_bytes(8));
        mkdir($dir);
        config(['nntmux_settings.path_to_nzbs' => $dir]);
        try {
            foreach (['First', 'Second'] as $i => $stem) {
                $xml = '<nzb>';
                foreach (['First.mkv', $stem.'.par2', 'thumb.jpg'] as $index => $file) {
                    $xml .= '<file subject="['.($index + 1).'/3] &quot;'.$file.'&quot; yEnc (1/1)"><groups><group>alt.binaries.one</group></groups><segments><segment number="1">example</segment></segments></file>';
                }
                file_put_contents("$dir/$i.nzb.gz", gzencode($xml.'</nzb>'));
            }
            $this->artisan('cbp:analyze-regexes', ['--replay-nzbs' => true, '--limit' => 2])
                ->expectsOutputToContain('2 sources, 6 subjects')->expectsOutputToContain('Possible splits: 1')->assertSuccessful();
        } finally {
            foreach (glob("$dir/*.nzb.gz") as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }
}
