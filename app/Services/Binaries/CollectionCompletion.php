<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Enums\CollectionFileCheckStatus;
use App\Support\SubjectFileCounter;
use Illuminate\Support\Facades\DB;

/**
 * Coverage of one collection. A file counter describes whole files, while the
 * yEnc suffix describes segments within one file. Neither can replace the other.
 */
final class CollectionCompletion
{
    public private(set) int $expected = 0;

    public private(set) int $received = 0;

    private int $files = 0;

    private bool $invalid = false;

    /** @var array<int, true> */
    private array $numbered = [];

    /** @var array<string, array<int, true>> */
    private array $volumes = [];

    public function add(string $name, int $number, int $expected, int $received): void
    {
        if ($expected < 1 || $received < 1 || $received > $expected) {
            $this->invalid = true;
        }
        $this->expected += $expected;
        $this->received += $received;

        if ($number === 0 && preg_match('~\.nzb(?:\.gz)?(?=["\s]|$)~i', $name)
            && (SubjectFileCounter::parse($name)['filenumber'] ?? null) === 0) {
            return;
        }

        $this->files++;
        if ($number > 0) {
            $this->numbered[$number] = true;
        }

        // Keep independent archives separate and ignore parity files such as .rar.par2.
        if (preg_match('~(?:^|")([^"]*?)\.(part|r|7z\.|zip\.)(\d+)(\.rar)?(?="|\s+yEnc\b|$)~i', $name, $match)) {
            $type = strtolower($match[2]);
            if (($type === 'part') !== isset($match[4]) || ($type === 'r' && strlen($match[3]) < 2)) {
                return;
            }
            $stem = str_contains($name, '"') ? $match[1] : SubjectFileCounter::strip($match[1]);
            $this->volumes[strtolower(trim($stem)).'.'.$type][(int) $match[3]] = true;
        }
    }

    public function eligible(int $declaredFiles, int $threshold, string $subject = ''): bool
    {
        // Split sets have no parity data to recover missing segments.
        if ($threshold < 100 && str_contains($subject, '__NZBSPLIT__') && config('nntmux.nzbsplit_require_complete_sets', true)) {
            $threshold = 100;
        }
        if ($this->invalid || $this->files === 0 || $this->received * 100 < $threshold * $this->expected) {
            return false;
        }
        if ($this->files < $declaredFiles) {
            return false;
        }
        if ($this->numbered !== []) {
            for ($file = 1; $file <= $declaredFiles; $file++) {
                if (! isset($this->numbered[$file])) {
                    return false;
                }
            }
        }

        foreach ($this->volumes as $volumes) {
            $numbers = array_keys($volumes);
            if (max($numbers) - min($numbers) + 1 > count($numbers)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate only candidates promoted in this transaction. Held rows leave
     * the reconciliation queue until a header chunk adds more parts.
     *
     * @param  list<int>  $ids
     */
    public static function holdIncomplete(array $ids, CollectionFileCheckStatus $status, int $threshold): void
    {
        $rows = DB::table('collections as c')
            ->leftJoin('binaries as b', 'b.collections_id', '=', 'c.id')
            ->whereIn('c.id', $ids)->where('c.filecheck', $status->value)
            ->select(['c.id', 'c.totalfiles', 'b.name', 'b.filenumber', 'b.totalparts', 'b.currentparts'])
            ->when($threshold < 100, static fn ($query) => $query->addSelect('c.subject'))
            ->orderBy('c.id')->cursor();

        $held = [];
        $previous = null;
        $declared = 0;
        $subject = '';
        $coverage = new self;
        foreach ($rows as $row) {
            if ($previous !== (int) $row->id) {
                if ($previous !== null && ! $coverage->eligible($declared, $threshold, $subject)) {
                    $held[] = $previous;
                }
                $previous = (int) $row->id;
                $declared = (int) $row->totalfiles;
                $subject = (string) ($row->subject ?? '');
                $coverage = new self;
            }
            $coverage->add((string) $row->name, (int) $row->filenumber, (int) $row->totalparts, (int) $row->currentparts);
        }
        if ($previous !== null && ! $coverage->eligible($declared, $threshold, $subject)) {
            $held[] = $previous;
        }
        if ($held !== []) {
            DB::table('collections')->whereIn('id', $held)->where('filecheck', $status->value)
                ->update(['filecheck' => CollectionFileCheckStatus::PendingCompletion->value]);
        }
    }
}
