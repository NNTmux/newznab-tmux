<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Binaries\CollectionCompletion;
use App\Services\Binaries\HeaderParser;
use App\Services\CollectionsCleaningService;
use App\Support\CollectionSubject;
use App\Support\SubjectFileCounter;
use Generator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use XMLReader;

#[Signature('cbp:analyze-regexes
    {--group= : Only analyze this newsgroup}
    {--limit=50000 : Maximum recent collections or local NZBs to examine}
    {--replay-nzbs : Read stored NZBs instead of collections and binaries}')]
#[Description('Replay collection matching without changing releases, collections or rules')]
final class AnalyzeCollectionRegexes extends Command
{
    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $group = (string) $this->option('group');
        $replay = (bool) $this->option('replay-nzbs');
        $path = (string) config('nntmux_settings.path_to_nzbs');
        if (! $limit || $limit < 1 || ($replay && ! is_dir($path))) {
            $this->error('Use a positive limit and an existing NZB directory for replay.');

            return self::INVALID;
        }
        $cleaner = new CollectionsCleaningService(sharedCache: false);
        $sources = $replay ? $this->nzbs($path, $group, $limit) : $this->collections($group, $limit);
        $counts = $hits = $seen = [];
        $splits = $duplicates = $complete = $total = $subjects = $elapsed = 0;
        foreach ($sources as $files) {
            $coverage = new CollectionCompletion;
            $declared = 0;
            $keys = [];
            $total++;
            foreach ($files as [$g, $subject, $expected, $received]) {
                $start = hrtime(true);
                $counter = SubjectFileCounter::parse($subject);
                $match = $cleaner->collectionsCleaner($subject, $g);
                $filesTotal = $counter['totalfiles'] ?? 0;
                $key = CollectionSubject::key($match, $filesTotal);
                $elapsed += hrtime(true) - $start;
                $subjects++;
                $id = $match['id'];
                $hits[$id] = ($hits[$id] ?? 0) + 1;
                $counts[$g] ??= [$g, $cleaner->applicableRuleCount($g), 0, 0, 0, 0, 0];
                $counts[$g][2]++;
                $fallback = in_array($id, [CollectionsCleaningService::REGEX_GENERIC_MATCH, CollectionsCleaningService::REGEX_MUSIC_MATCH], true);
                $column = $fallback ? ($counts[$g][1] === 0 ? 5 : 6) : ($id > 0 ? 3 : 4);
                $counts[$g][$column]++;
                $coverage->add($subject, $counter['filenumber'] ?? 0, $expected, $received);
                $declared = max($declared, $filesTotal);
                // Article proximity is unavailable for replay. Exclude separately named images.
                if (! preg_match('~\.(?:jpe?g|png|webp|gif)(?:"|\s|$)~i', $subject)) {
                    $keys[sha1($key)] = true;
                }
            }
            $complete += (int) $coverage->eligible($declared, 100);
            $splits += (int) (count($keys) > 1);
            foreach ($keys as $key => $_) {
                if (isset($seen[$key]) && $seen[$key] === 1) {
                    $duplicates++;
                }
                $seen[$key] = 1 + ($seen[$key] ?? 0);
            }
        }
        ksort($counts);
        arsort($hits);
        $this->table(['Group', 'Rules', 'Subjects', 'DB hits', 'Structured', 'Fallback (no rules)', 'Fallback (miss)'], array_values($counts));
        $this->table(['Rule ID', 'Subjects'], array_map(null, array_keys($hits), array_values($hits)));
        $this->line(sprintf('%d sources, %d subjects, %.1f%% complete at 100%% coverage, %.0f subjects/s matching',
            $total, $subjects, 100 * $complete / max(1, $total), $subjects * 1e9 / max(1, $elapsed)));
        if ($replay) {
            $this->line('Replay uses subjects with segment counters and the first matching group per file.');
        }
        $this->line("Possible splits: {$splits} sources with multiple keys. Possible collisions: {$duplicates} keys shared across sources (excluding images).");

        return self::SUCCESS;
    }

    /** @return Generator<int,list<array{string,string,int,int}>> */
    private function collections(string $group, int $limit): Generator
    {
        $recent = DB::table('collections as c')->join('usenet_groups as g', 'g.id', '=', 'c.groups_id')
            ->select(['c.id', 'g.name as group_name'])->orderByDesc('c.id')->limit($limit);
        if ($group !== '') {
            $recent->where('g.name', $group);
        }
        $rows = DB::query()->fromSub($recent, 'recent')->join('binaries as b', 'b.collections_id', '=', 'recent.id')
            ->orderByDesc('recent.id')->select(['recent.*', 'b.name', 'b.totalparts', 'b.currentparts'])->cursor();
        $files = [];
        $previous = null;
        foreach ($rows as $row) {
            if ($previous !== $row->id && $files !== []) {
                yield $files;
                $files = [];
            }
            $previous = $row->id;
            $files[] = [$row->group_name, $row->name, (int) $row->totalparts, (int) $row->currentparts];
        }
        if ($files !== []) {
            yield $files;
        }
    }

    /** @return Generator<int,list<array{string,string,int,int}>> */
    private function nzbs(string $path, string $group, int $limit): Generator
    {
        $paths = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($paths as $file) {
            if ($file->isLink() || ! $file->isFile() || ! preg_match('/\.nzb(?:\.gz)?$/iD', $file->getFilename())) {
                continue;
            }
            $xml = new XMLReader;
            $name = $file->getPathname();
            if (! $xml->open(str_ends_with(strtolower($name), '.gz') ? 'compress.zlib://'.$name : $name, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                continue;
            }
            $files = [];
            $subject = null;
            $g = '';
            $parts = 0;
            while ($xml->read()) {
                if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'file') {
                    $subject = $xml->getAttribute('subject');
                    $g = '';
                    $parts = 0;
                } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'group' && $g === '') {
                    $candidate = trim($xml->readString());
                    if ($group === '' || $candidate === $group) {
                        $g = $candidate;
                    }
                } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'segment') {
                    $parts++;
                } elseif ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'file' && $g !== '' && $subject !== null) {
                    $match = HeaderParser::splitSubject($subject);
                    if ($match !== null) {
                        $files[] = [$g, $match[1], (int) $match[3], $parts];
                    }
                }
            }
            $xml->close();
            if ($files !== []) {
                yield $files;
            }
            if (--$limit === 0) {
                break;
            }
        }
    }
}
