<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Facades\Search;
use App\Models\MediaInfo as MediaInfoRecord;
use App\Services\ReleaseExtraService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mhor\MediaInfo\Attribute\Mode;
use Mhor\MediaInfo\Container\MediaInfoContainer;
use Mhor\MediaInfo\Type\Audio;
use Mhor\MediaInfo\Type\General;
use Mhor\MediaInfo\Type\Subtitle;
use Mhor\MediaInfo\Type\Video;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ReleaseExtraServiceTest extends TestCase
{
    #[Test]
    public function it_reindexes_the_release_once_after_media_info_persistence(): void
    {
        Search::shouldReceive('updateRelease')
            ->once()
            ->with(42);

        (new ReleaseExtraService)->addFromXml(42, new MediaInfoContainer);
    }

    #[Test]
    public function it_leaves_reindexing_to_a_caller_that_asks_for_it(): void
    {
        Search::shouldReceive('updateRelease')->never();

        (new ReleaseExtraService)->addFromXml(42, new MediaInfoContainer, reindex: false);
    }

    #[Test]
    public function it_stores_each_media_track_once_when_the_same_media_info_is_added_again(): void
    {
        $this->createTrackTables();
        Search::shouldReceive('updateRelease')->twice()->with(44);
        $service = new ReleaseExtraService;

        try {
            $service->addFromXml(44, $this->mediaInfoWithTracks('AVC'));
            $service->addFromXml(44, $this->mediaInfoWithTracks('HEVC'));

            $videoFormats = DB::table('video_data')->where('releases_id', 44)->pluck('videoformat')->all();
            $audioIds = DB::table('audio_data')->where('releases_id', 44)->pluck('audioid')->all();
            $subtitleLanguages = DB::table('release_subtitles')->where('releases_id', 44)->pluck('subslanguage')->all();
        } finally {
            $this->dropTrackTables();
        }

        $this->assertSame(['AVC'], $videoFormats, 'The first stored video track must be kept.');
        $this->assertSame(['2'], $audioIds);
        $this->assertSame(['English'], $subtitleLanguages);
    }

    #[Test]
    public function it_does_not_persist_invalid_media_unique_id_sentinels(): void
    {
        Schema::create('media_infos', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('releases_id');
            $table->string('movie_name')->nullable();
            $table->string('file_name')->nullable();
            $table->string('unique_id')->nullable();
            $table->timestamps();
        });

        $general = new General;
        $general->set('movie_name', 'Example Movie');
        $general->set('unique_id', '0x0');

        $mediaInfo = new MediaInfoContainer;
        $mediaInfo->setGeneral($general);

        try {
            MediaInfoRecord::addData(43, $mediaInfo);
            $record = MediaInfoRecord::query()->where('releases_id', 43)->firstOrFail();
        } finally {
            Schema::drop('media_infos');
        }

        $this->assertSame('Example Movie', $record->movie_name);
        $this->assertNull($record->unique_id);
    }

    private function mediaInfoWithTracks(string $videoFormat): MediaInfoContainer
    {
        $general = new General;
        $general->set('format', new Mode('Matroska', 'Matroska'));

        $video = new Video;
        $video->set('format', new Mode($videoFormat, $videoFormat));

        $audio = new Audio;
        $audio->set('id', new Mode('2', '2'));
        $audio->set('format', new Mode('AAC', 'AAC'));

        $subtitle = new Subtitle;
        $subtitle->set('id', new Mode('3', '3'));
        $subtitle->set('language', ['en', 'English']);

        $mediaInfo = new MediaInfoContainer;
        $mediaInfo->setGeneral($general);
        $mediaInfo->add($video);
        $mediaInfo->add($audio);
        $mediaInfo->add($subtitle);

        return $mediaInfo;
    }

    /**
     * The same keys as the real tables: they are what rejects a track that is already stored.
     */
    private function createTrackTables(): void
    {
        Schema::create('video_data', function (Blueprint $table): void {
            $table->unsignedInteger('releases_id')->primary();
            foreach (['containerformat', 'overallbitrate', 'videoduration', 'videoformat', 'videocodec', 'videowidth', 'videoheight', 'videoaspect', 'videoframerate', 'videolibrary'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::create('audio_data', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('releases_id');
            $table->string('audioid');
            foreach (['audioformat', 'audiomode', 'audiobitratemode', 'audiobitrate', 'audiochannels', 'audiosamplerate', 'audiolibrary', 'audiolanguage', 'audiotitle'] as $column) {
                $table->string($column)->nullable();
            }
            $table->unique(['releases_id', 'audioid']);
        });
        Schema::create('release_subtitles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('releases_id');
            $table->string('subsid');
            $table->string('subslanguage');
            $table->unique(['releases_id', 'subsid']);
        });
    }

    private function dropTrackTables(): void
    {
        foreach (['video_data', 'audio_data', 'release_subtitles'] as $table) {
            Schema::dropIfExists($table);
        }
    }
}
