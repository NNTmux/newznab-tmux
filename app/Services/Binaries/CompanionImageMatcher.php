<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Services\CollectionsCleaningService;
use App\Support\SubjectFileCounter;

/**
 * Finds the upload a separately named image belongs to.
 *
 * Collections are keyed by the cleaned subject, so an image that is posted as one file of an
 * upload under a name of its own (`[5/6] - "00-thumbnail.jpg"` next to
 * `[6/6] - "Some.Release.mp4"`) lands in a collection of its own and never reaches the
 * release's NZB. The image carries nothing that names its upload: the poster can differ per
 * file. What it shares with the other files is the file total and the place in the group,
 * because an upload's articles are posted next to each other.
 *
 * For every such image this picks the nearest article of a file that is not an image, has the
 * same file total and was posted around the same time. Files are posted in file order, so an
 * article on the side of the image where its file number does not belong (a later upload's
 * first file after this upload's last image) counts as further away. An image that already
 * shares its collection name with a file in reach is left alone.
 */
final class CompanionImageMatcher
{
    /** Header key holding the header whose collection an image joins. */
    public const string COLLECTION_SOURCE = 'collection_source';

    private const string IMAGE_FILE = '/\.(?:jpe?g|png|webp|gif)(?:"|\s|$)/i';

    /** Articles further away than this in the group belong to another upload. */
    private const int MAX_ARTICLE_DISTANCE = 250;

    /** Neighbouring articles of one upload are posted within seconds; anything later is unrelated. */
    private const int MAX_SECONDS_APART = 600;

    /** Added to the distance of an article that lies on the wrong side of the image. */
    private const int WRONG_SIDE_PENALTY = 100;

    /** @var array<string, string> Collection names by subject, for one call of {@see self::match()} */
    private array $names = [];

    public function __construct(private readonly CollectionsCleaningService $cleaning) {}

    /**
     * @param  array<int, array<string, mixed>>  $headers  Parsed headers of one group, with 'matches' populated
     * @return array<int, int> Key of an image header => key of the header whose collection it joins
     */
    public function match(array $headers, string $groupName): array
    {
        $images = [];
        foreach ($headers as $key => $header) {
            if (preg_match(self::IMAGE_FILE, (string) ($header['matches'][1] ?? '')) !== 1) {
                continue;
            }
            $file = $this->describe($header);
            if ($file !== null) {
                $images[$key] = $file;
            }
        }
        if ($images === []) {
            return [];
        }

        $siblingsByTotal = $this->siblingsByTotal($headers, array_column($images, 'total', 'total'));
        $this->names = [];
        $matches = [];
        foreach ($images as $key => $image) {
            $sibling = $this->nearestSibling($image, $siblingsByTotal[$image['total']] ?? [], $groupName);
            if ($sibling !== null) {
                $matches[$key] = $sibling;
            }
        }
        $this->names = [];

        return $matches;
    }

    /**
     * Files that are not images, per file total, ordered by article number.
     *
     * @param  array<int, array<string, mixed>>  $headers
     * @param  array<int, int>  $totals  File totals the images have
     * @return array<int, list<array{key: int, number: int, time: int, file: int, total: int, subject: string}>>
     */
    private function siblingsByTotal(array $headers, array $totals): array
    {
        $siblings = [];
        foreach ($headers as $key => $header) {
            if (preg_match(self::IMAGE_FILE, (string) ($header['matches'][1] ?? '')) === 1) {
                continue;
            }
            $file = $this->describe($header);
            if ($file !== null && isset($totals[$file['total']])) {
                $siblings[$file['total']][] = ['key' => $key] + $file;
            }
        }
        foreach ($siblings as &$list) {
            usort($list, static fn (array $a, array $b): int => $a['number'] <=> $b['number']);
        }

        return $siblings;
    }

    /**
     * @param  array<string, mixed>  $header
     * @return array{number: int, time: int, file: int, total: int, subject: string}|null Null without a file counter or article number
     */
    private function describe(array $header): ?array
    {
        $subject = (string) ($header['matches'][1] ?? '');
        $counter = SubjectFileCounter::parse($subject);
        $number = $header['Number'] ?? null;
        if ($counter === null || $counter['totalfiles'] < 2 || $counter['filenumber'] < 1 || ! is_numeric($number)) {
            return null;
        }

        $date = $header['Date'] ?? null;

        return [
            'number' => (int) $number,
            'time' => is_numeric($date) ? (int) $date : (int) strtotime((string) $date),
            'file' => $counter['filenumber'],
            'total' => $counter['totalfiles'],
            'subject' => $subject,
        ];
    }

    /**
     * @param  array{number: int, time: int, file: int, total: int, subject: string}  $image
     * @param  list<array{key: int, number: int, time: int, file: int, total: int, subject: string}>  $siblings  Ordered by article number
     * @return int|null Header key of the sibling, or null when the image stays where its name puts it
     */
    private function nearestSibling(array $image, array $siblings, string $groupName): ?int
    {
        $best = null;
        $bestScore = PHP_INT_MAX;
        for ($i = $this->firstInReach($siblings, $image['number'] - self::MAX_ARTICLE_DISTANCE), $count = \count($siblings); $i < $count; $i++) {
            $sibling = $siblings[$i];
            if ($sibling['number'] - $image['number'] > self::MAX_ARTICLE_DISTANCE) {
                break;
            }
            if ($sibling['time'] > 0 && $image['time'] > 0 && abs($sibling['time'] - $image['time']) > self::MAX_SECONDS_APART) {
                continue;
            }
            if ($this->name($sibling['subject'], $groupName) === $this->name($image['subject'], $groupName)) {
                return null;
            }
            // Another upload's file with the image's own number: that upload is complete without it.
            if ($sibling['file'] === $image['file']) {
                continue;
            }

            $before = $sibling['number'] < $image['number'];
            $score = abs($sibling['number'] - $image['number'])
                + (($sibling['file'] < $image['file']) === $before ? 0 : self::WRONG_SIDE_PENALTY);
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $sibling['key'];
            }
        }

        return $best;
    }

    /**
     * Position of the first sibling whose article number is at least $number.
     *
     * @param  list<array{key: int, number: int, time: int, file: int, total: int, subject: string}>  $siblings
     */
    private function firstInReach(array $siblings, int $number): int
    {
        $low = 0;
        $high = \count($siblings);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($siblings[$middle]['number'] < $number) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    private function name(string $subject, string $groupName): string
    {
        return $this->names[$subject] ??= (string) $this->cleaning->collectionsCleaner($subject, $groupName)['name'];
    }
}
