<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AudioData;
use App\Models\ReleaseFile;
use App\Models\ReleaseSubtitle;
use App\Models\VideoData;
use App\Support\ReleaseSearchIndexSync;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Mhor\MediaInfo\Container\MediaInfoContainer;

/**
 * Service for managing release media and archive metadata.
 */
class ReleaseExtraService
{
    /**
     * Raw posts and PAR2 listings share release_files with archive members.
     * A stored member CRC can identify an archive listing even when the subject
     * is obfuscated. For members without a CRC, look for a RAR volume instead.
     *
     * @return list<ReleaseFile>
     */
    public function getRarContents(int $id, string $subject): array
    {
        $files = ReleaseFile::query()->where('releases_id', $id)->orderBy('name')
            ->get(['name', 'size', 'crc32']);

        $hasRar = preg_match('/\.(?:rar|r\d{2,3})\b/i', $subject) === 1;
        $hasOtherArchive = preg_match('/\.(?:zipx?|7z)\b/i', $subject) === 1;
        $members = [];
        foreach ($files as $file) {
            $name = trim($file->name);
            if ($name === '' || ! ReleaseFile::isStorableName($file->name)
                || preg_match('/\.(?:part\d+|rev|par2|sfv|srs|nzb)$/i', $name)) {
                continue;
            }

            if (preg_match('/\.(?:rar|r\d{2,3})$/i', $name)) {
                $hasRar = true;
            } elseif (preg_match('/\.(?:zipx?|7z|z\d{2,3})(?:\.\d+)?$/i', $name)) {
                $hasOtherArchive = true;
            } elseif (! preg_match('/\.\d{3}$/', $name)) {
                $members[] = $file;
            }
        }

        if ($hasRar) {
            return $members;
        }

        return $hasOtherArchive ? [] : array_values(array_filter(
            $members,
            fn (ReleaseFile $file): bool => trim((string) $file->crc32) !== '',
        ));
    }

    /**
     * Get video data for a release.
     *
     * @param  int  $id  Release ID
     * @return Model|null
     */
    public function get(int $id)
    {
        // hopefully nothing will use this soon and it can be deleted
        return VideoData::query()->where('releases_id', $id)->first();
    }

    /**
     * Get video data as array.
     *
     * @param  int  $id  Release ID
     * @return array<string, mixed>
     */
    public function getVideo(int $id): false|array
    {
        $result = VideoData::query()->where('releases_id', $id)->first();

        if ($result !== null) {
            return $result->toArray();
        }

        return false;
    }

    /**
     * Get audio data for a release.
     *
     * @param  int  $id  Release ID
     * @return array<int, array<string, mixed>>|false
     */
    public function getAudio(int $id): false|array
    {
        $result = AudioData::query()->where('releases_id', $id)->orderBy('audioid')->get();

        if ($result !== null) {
            return $result->toArray();
        }

        return false;
    }

    /**
     * Get subtitles for a release.
     *
     * @param  int  $id  Release ID
     * @return Model|null
     */
    public function getSubs(int $id)
    {
        return ReleaseSubtitle::query()
            ->where('releases_id', $id)
            ->select([DB::raw("GROUP_CONCAT(subslanguage SEPARATOR ', ') AS subs")])
            ->orderBy('subsid')
            ->first();
    }

    /**
     * Get video data by release GUID.
     *
     * @param  string  $guid  Release GUID
     * @return Builder|Model|\Illuminate\Database\Query\Builder|null
     */
    public function getByGuid(string $guid) // @phpstan-ignore missingType.generics
    {
        return VideoData::query()
            ->where('r.guid', $guid)
            ->leftJoin('releases as r', 'r.id', '=', 'video_data.releases_id')
            ->first();
    }

    /**
     * Delete all extra data for a release.
     *
     * @param  int  $id  Release ID
     */
    public function delete(int $id): void
    {
        AudioData::query()->where('releases_id', $id)->delete();
        ReleaseSubtitle::query()->where('releases_id', $id)->delete();
        VideoData::query()->where('releases_id', $id)->delete();
    }

    /**
     * Add video, audio, and subtitle data from MediaInfo XML.
     *
     * @param  int  $releaseID  Release ID
     * @param  MediaInfoContainer  $arrXml  Parsed MediaInfo container
     * @param  bool  $reindex  False when the caller re-indexes the release itself (for example once per release)
     */
    public function addFromXml(int $releaseID, MediaInfoContainer $arrXml, bool $reindex = true): void
    {
        $containerFormat = '';
        $overallBitRate = '';
        $general = $arrXml->getGeneral();
        $audios = $arrXml->getAudios();
        $videos = $arrXml->getVideos();
        $subtitles = $arrXml->getSubtitles();

        if ($general !== null) {
            if ($general->get('format') !== null) {
                $containerFormat = $general->get('format')->getFullName();
            }

            $videoDuration = $videoFormat = $videoCodec = $videoWidth = $videoHeight = $videoAspect = $videoFrameRate = $videoLibrary = $videoBitRate = '';

            if (! empty($videos)) {
                foreach ($videos as $video) {
                    if ($video->get('duration') !== null) {
                        $videoDuration = $video->get('duration')->getMilliseconds();
                    }

                    if ($video->get('bit_rate') !== null) {
                        $overallBitRate = $video->get('bit_rate');
                    }

                    if ($video->get('format') !== null) {
                        $videoFormat = $video->get('format')->getFullName();
                    }

                    if ($video->get('codec_id') !== null) {
                        $videoCodec = $video->get('codec_id');
                    }

                    if ($video->get('width') !== null) {
                        $videoWidth = $video->get('width')->getAbsoluteValue();
                    }

                    if ($video->get('height') !== null) {
                        $videoHeight = $video->get('height')->getAbsoluteValue();
                    }

                    if ($video->get('display_aspect_ratio') !== null) {
                        $videoAspect = $video->get('display_aspect_ratio')->getTextValue();
                    }

                    if ($video->get('frame_rate') !== null) {
                        $videoFrameRate = $video->get('frame_rate')->getTextValue();
                    }

                    if ($video->get('encoded_library') !== null) {
                        $videoLibrary = $video->get('encoded_library');
                    }

                    if ($video->get('encoded_library_version') !== null) {
                        $videoLibrary .= $video->get('encoded_library_version');
                    }

                    if ($video->get('writing_library') !== null) {
                        $videoLibrary = $video->get('writing_library')->getFullName();
                    }

                    if ($video->get('nominal_bit_rate') !== null) {
                        $videoBitRate = $video->get('nominal_bit_rate')->getTextValue();
                    }

                    if (! empty($videoBitRate)) {
                        $overallBitRate = $videoBitRate;
                    }

                    $this->addVideo($releaseID, $containerFormat, $overallBitRate, $videoDuration, $videoFormat, $videoCodec, $videoWidth, $videoHeight, $videoAspect, $videoFrameRate, $videoLibrary);
                }
            }

            $audioID = 1;
            $audioFormat = $audioMode = $audioBitRateMode = $audioBitRate = $audioChannels = $audioSampleRate = $audioLibrary = $audioLanguage = $audioTitle = '';

            if (! empty($audios)) {
                foreach ($audios as $audio) {
                    if ($audio->get('id') !== null) {
                        $audioID = $audio->get('id')->getFullName();
                    }

                    if ($audio->get('format') !== null) {
                        $audioFormat = $audio->get('format')->getFullName();
                    }

                    if ($audio->get('format_settings_sbr') !== null) {
                        $audioMode = $audio->get('format_settings_sbr')->getFullName();
                    }

                    if ($audio->get('bit_rate_mode') !== null) {
                        $audioBitRateMode = $audio->get('bit_rate_mode')->getFullName();
                    }

                    if ($audio->get('bit_rate') !== null) {
                        $audioBitRate = $audio->get('bit_rate')->getTextValue();
                    }

                    if ($audio->get('channel_s') !== null) {
                        $audioChannels = $audio->get('channel_s')->getAbsoluteValue();
                    }

                    if ($audio->get('sampling_rate') !== null) {
                        $audioSampleRate = $audio->get('sampling_rate')->getTextValue();
                    }

                    if ($audio->get('encoded_library') !== null) {
                        $audioLibrary = $audio->get('encoded_library');
                    }

                    if ($audio->get('language') !== null) {
                        $audioLanguage = $audio->get('language');
                    }

                    if ($audio->get('title') !== null) {
                        $audioTitle = $audio->get('title');
                    }

                    $this->addAudio($releaseID, $audioID, $audioFormat, $audioMode, $audioBitRateMode, $audioBitRate, $audioChannels, $audioSampleRate, $audioLibrary, $audioLanguage, $audioTitle);
                }
            }

            if (! empty($subtitles)) {
                foreach ($subtitles as $subtitle) {
                    $subsID = 1;
                    $subsLanguage = 'Unknown';

                    if ($subtitle->get('id') !== null) {
                        $subsID = $subtitle->get('id')->getFullName();
                    }

                    if ($subtitle->get('language') !== null) {
                        $subsLanguage = $subtitle->get('language');
                    }

                    $this->addSubs($releaseID, $subsID, $subsLanguage);
                }
            }
        }

        if ($reindex) {
            ReleaseSearchIndexSync::forIds([$releaseID]);
        }
    }

    /**
     * Add video data for a release.
     */
    public function addVideo(
        int $releaseID,
        string $containerFormat,
        mixed $overallBitRate,
        mixed $videoDuration,
        string $videoFormat,
        mixed $videoCodec,
        mixed $videoWidth,
        mixed $videoHeight,
        string $videoAspect,
        string $videoFrameRate,
        mixed $videoLibrary
    ): void {
        // The primary key (releases_id) keeps the first video track; no lookup is needed first.
        DB::table('video_data')->insertOrIgnore([
            'releases_id' => $releaseID,
            'containerformat' => $containerFormat,
            'overallbitrate' => $overallBitRate,
            'videoduration' => is_numeric($videoDuration) ? realDuration($videoDuration) : $videoDuration,
            'videoformat' => $videoFormat,
            'videocodec' => $videoCodec,
            'videowidth' => $videoWidth,
            'videoheight' => $videoHeight,
            'videoaspect' => $videoAspect,
            'videoframerate' => $videoFrameRate,
            'videolibrary' => $videoLibrary,
        ]);
    }

    /**
     * Add audio data for a release.
     */
    private function addAudio(
        int $releaseID,
        mixed $audioID,
        mixed $audioFormat,
        mixed $audioMode,
        mixed $audioBitRateMode,
        mixed $audioBitRate,
        mixed $audioChannels,
        mixed $audioSampleRate,
        mixed $audioLibrary,
        mixed $audioLanguage,
        mixed $audioTitle
    ): void {
        // Unique on (releases_id, audioid): a track that is already stored is ignored.
        DB::table('audio_data')->insertOrIgnore([
            'releases_id' => $releaseID,
            'audioid' => $audioID,
            'audioformat' => \is_array($audioFormat) ? implode($audioFormat) : $audioFormat,
            'audiomode' => \is_array($audioMode) ? implode($audioMode) : $audioMode,
            'audiobitratemode' => \is_array($audioBitRateMode) ? implode($audioBitRateMode) : $audioBitRateMode,
            'audiobitrate' => \is_array($audioBitRate) ? implode($audioBitRate) : $audioBitRate,
            'audiochannels' => \is_array($audioChannels) ? implode($audioChannels) : $audioChannels,
            'audiosamplerate' => \is_array($audioSampleRate) ? implode($audioSampleRate) : $audioSampleRate,
            'audiolibrary' => \is_array($audioLibrary) ? implode($audioLibrary) : $audioLibrary,
            'audiolanguage' => ! empty($audioLanguage) ? $audioLanguage[1] : '',
            'audiotitle' => \is_array($audioTitle) ? implode($audioTitle) : $audioTitle,
        ]);
    }

    /**
     * Add subtitle data for a release.
     */
    private function addSubs(int $releaseID, mixed $subsID, mixed $subsLanguage): void
    {
        $subs = '';
        if (! empty($subsLanguage)) {
            if (! empty($subsLanguage[1])) {
                $subs = $subsLanguage[1];
            } elseif (! empty($subsLanguage[0])) {
                $subs = $subsLanguage[0];
            }
        }

        // Unique on (releases_id, subsid): a track that is already stored is ignored.
        DB::table('release_subtitles')->insertOrIgnore([
            'releases_id' => $releaseID,
            'subsid' => $subsID,
            'subslanguage' => $subs,
        ]);
    }
}
