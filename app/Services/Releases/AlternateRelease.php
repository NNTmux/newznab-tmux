<?php

declare(strict_types=1);

namespace App\Services\Releases;

use App\Models\Category;
use App\Services\Categorization\SecondaryCategories;
use App\Services\MovieService;
use App\Services\TvProcessing\Providers\LocalDbProvider;
use stdClass;

/** Local identity and quality signals used only for automatic NZB replacement. */
final readonly class AlternateRelease
{
    public string $name;

    public string $title;

    public string $reference;

    public string $imdb;

    private string $resolution;

    private string $edition;

    private string $language;

    private string $source;

    private string $codec;

    private string $hdr;

    private string $audio;

    private bool $corrected;

    public function __construct(public stdClass $row)
    {
        $raw = mb_strtolower(trim($row->searchname));
        $this->name = trim((string) preg_replace('/[._\s-]+/u', ' ', $raw));
        $this->imdb = $this->isMovie() && preg_match('/^(?:tt)?(\d{5,9})$/i', (string) $row->imdbid, $id) && (int) $id[1] > 0
            ? (string) (int) $id[1] : '';

        [$this->title, $this->reference] = match (true) {
            $this->isMovie() => MovieService::comparableReleaseTitleAndYear($raw),
            $this->isTv() => $this->tvIdentity($raw),
            default => ['', ''],
        };

        $tags = strtr($this->name, [
            'web dl' => 'webdl', 'web rip' => 'webrip', 'blu ray' => 'bluray',
            'h 265' => 'h265', 'h 264' => 'h264', 'dolby vision' => 'dv',
            'director\'s cut' => 'directors cut', 'deutsch' => 'german',
        ]);
        $this->resolution = match (true) {
            (bool) preg_match('/\b(\d{3,4}[pi])\b/', $tags, $match) => $match[1],
            (bool) preg_match('/\b(4k|uhd)\b/', $tags),
            in_array((int) $row->categories_id, [Category::MOVIE_UHD, Category::TV_UHD], true) => '2160p',
            default => '',
        };
        if ((int) $row->categories_id === Category::MOVIE_3D) {
            $tags .= ' 3d';
        }
        $this->edition = self::tags($tags, 'extended|directors cut|theatrical|unrated|uncut|remastered|final cut|3d|extras|making of');
        $this->language = self::tags($tags, 'english|german|french|spanish|italian|dutch|japanese|korean|chinese|russian|hindi|multi|dual|dubbed|subbed');
        $this->source = self::tags($tags, 'webdl|webrip|bluray|bdrip|remux|hdtv|dvd(?:rip)?|cam|ts');
        $this->codec = match (true) {
            (bool) preg_match('/\b(?:[xh]265|hevc)\b/', $tags) => 'hevc',
            (bool) preg_match('/\b(?:[xh]264|avc)\b/', $tags) => 'avc',
            default => self::tags($tags, 'av1|xvid|divx'),
        };
        $this->hdr = self::tags($tags, 'hdr(?:10)?|dv|sdr');
        $this->audio = self::tags($tags, 'aac|ddp?|eac3|ac3|atmos|truehd|dts|flac', '(?=\d|\b)');
        $this->corrected = (bool) preg_match('/\b(?:proper|repack|rerip)\d*\b/', $tags);
    }

    private static function tags(string $name, string $pattern, string $end = '\b'): string
    {
        preg_match_all('/\b(?:'.$pattern.')'.$end.'/', $name, $matches);
        sort($matches[0]);

        return implode(' ', array_unique($matches[0]));
    }

    public function isMovie(): bool
    {
        return in_array((int) $this->row->categories_id, Category::MOVIES_GROUP, true);
    }

    public function isTv(): bool
    {
        return in_array((int) $this->row->categories_id, Category::TV_GROUP, true);
    }

    /** @return list<int> */
    public function categories(): array
    {
        $category = (int) $this->row->categories_id;

        return match (true) {
            in_array($category, SecondaryCategories::MOVIES, true) => SecondaryCategories::MOVIES,
            in_array($category, SecondaryCategories::TV, true) => SecondaryCategories::TV,
            default => [$category],
        };
    }

    /**
     * The metadata parser collapses episode ranges to their first episode.
     * Keep the complete marker here, including pack/disc and part numbers.
     *
     * @return array{string, string}
     */
    private function tvIdentity(string $raw): array
    {
        $name = (string) preg_replace('/^(?:\[[^]]+\]\s*)+/', '', str_replace(['.', '_'], ' ', $raw));
        $marker = 's\d{1,4}(?:[ -]?e\d{1,4}[abr]?(?:(?:[ -]?e|-)\d{1,4})*|[ -]?d\d+)?'
            .'|\d{1,3}x\d{1,3}|season \d{1,3}|(?:19|20)\d{2}[ -]\d{2}[ -]\d{2}';
        if ((int) $this->row->categories_id === Category::TV_ANIME) {
            $marker .= '|(?:- *|ep?(?:isode)? *)\d{1,4}(?:v\d+)?';
        }
        if (! preg_match('/^(.+?)[ -]+('.$marker.')\b(.*)$/u', $name, $hit)) {
            return ['', ''];
        }

        $parser = new LocalDbProvider;
        $title = $parser->comparableTitle($parser->cleanName(trim($hit[1], ' -')));
        $reference = str_replace(['season ', ' '], ['s', ''], $hit[2]);
        if (preg_match('/^s(\d+)-?e(\d+)-e?(\d+)$/', $reference, $range)) {
            // Only adjacent endpoints are equivalent to a two-episode list.
            $separator = (int) $range[3] === (int) $range[2] + 1 ? 'e' : '-';
            $reference = 's'.$range[1].'e'.$range[2].$separator.$range[3];
        } else {
            $reference = (string) preg_replace('/^(s\d+)-e/', '$1e', $reference);
        }
        if (preg_match('/^(\d+)x(\d+)$/', $reference, $parts)) {
            $reference = 's'.$parts[1].'e'.$parts[2];
        } elseif (preg_match('/^(?:-|e(?:p(?:isode)?)?)(\d+)(?:v\d+)?$/', $reference, $parts)) {
            $reference = 'ep'.$parts[1];
        } elseif (preg_match('/^\d{8}$/', $reference)) {
            $reference = substr($reference, 0, 4).'-'.substr($reference, 4, 2).'-'.substr($reference, 6);
        }

        // Do not turn a season range, split pack or second episode marker into a single episode.
        if (preg_match('/^\s*-\s*(?:s?\d+\b|e\d+)|\b(?:s\d+(?:e\d+)?|e\d+|episode|part|pt|dis[ck]|vol(?:ume)?)\s*\d*\b/', $hit[3])) {
            return ['', ''];
        }

        // Keep conventional zero padding so the search terms also match indexed S01E02 names.
        $reference = preg_replace_callback('/([sed-]|ep)(\d+)/', static fn (array $m): string => sprintf('%s%02d', $m[1], (int) $m[2]), $reference);

        return [$title, (string) $reference];
    }

    /** @return list<int|float|string>|null Higher values win, null means incompatible. */
    public function rank(AlternateRelease $candidate): ?array
    {
        $failed = $this->row;
        $other = $candidate->row;
        if ($this->edition !== $candidate->edition || ($this->resolution !== '' && $this->resolution !== $candidate->resolution)) {
            return null;
        }

        $sameName = $this->name !== '' && $this->name === $candidate->name;
        $confirmed = false;
        if ($this->isMovie()) {
            if ($this->imdb !== '' && $candidate->imdb !== '') {
                if ($this->imdb !== $candidate->imdb) {
                    return null;
                }
                $confirmed = true;
            }
            if ($this->reference !== '' && $candidate->reference !== '' && $this->reference !== $candidate->reference) {
                return null;
            }
            if (! $confirmed && ($this->title === '' || $this->reference === '' || $this->title !== $candidate->title || $this->reference !== $candidate->reference)) {
                return null;
            }
        } elseif ($this->isTv()) {
            foreach (['videos_id', 'tv_episodes_id', 'anidbid'] as $key) {
                if ($failed->$key > 0 && $other->$key > 0 && $failed->$key !== $other->$key) {
                    return null;
                }
            }
            $confirmed = ($failed->tv_episodes_id > 0 && $failed->tv_episodes_id === $other->tv_episodes_id)
                || ($failed->videos_id > 0 && $failed->videos_id === $other->videos_id)
                || ($failed->anidbid > 0 && $failed->anidbid === $other->anidbid);
            if ($this->reference !== $candidate->reference || ($this->reference === '' && ! $sameName)) {
                return null;
            }
            if (! $confirmed && ! $sameName && ($this->title === '' || $this->title !== $candidate->title)) {
                return null;
            }
        } else {
            $confirmed = $failed->predb_id > 0 && $failed->predb_id === $other->predb_id;
            if (! $confirmed && ! $sameName) {
                return null;
            }
        }

        return [
            -(int) $other->reports,
            (int) $confirmed,
            (int) ($this->language === $candidate->language),
            (int) ($this->source === $candidate->source),
            (int) ($this->codec === $candidate->codec) + (int) ($this->hdr === $candidate->hdr) + (int) ($this->audio === $candidate->audio),
            (int) $candidate->corrected,
            // Imports can have no measurement. Prefer verified complete, then unknown, then known gaps.
            (int) ($other->completion >= 100 || $other->completion <= 0),
            (float) $other->completion,
            -abs($failed->size - $other->size),
            (string) $other->postdate,
            (int) $other->id,
        ];
    }
}
