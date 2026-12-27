<?php

declare(strict_types=1);

namespace App\Services\NameFixing;

enum NameFixSource: string
{
    case Nfo = 'nfo';
    case Files = 'files';
    case Srr = 'srr';
    case Crc = 'crc';
    case Uid = 'uid';
    case Hash = 'hash';
    case Par2 = 'par2';
    case Xxx = 'xxx';
    case MediaMovie = 'media_movie';

    public function column(): string
    {
        return match ($this) {
            self::Nfo => 'proc_nfo',
            self::Files, self::Xxx => 'proc_files',
            self::Srr => 'proc_srr',
            self::Crc => 'proc_crc32',
            self::Uid, self::MediaMovie => 'proc_uid',
            self::Hash => 'proc_hash16k',
            self::Par2 => 'proc_par2',
        };
    }

    public function pending(object $release): bool
    {
        return (int) $release->{$this->column()} === 0
            && ($this !== self::Nfo || (int) $release->nfostatus === 1);
    }

    public static function forType(string $type): ?self
    {
        return match ($type) {
            'NFO, ' => self::Nfo,
            'Filenames, ', 'PreDB file match, ', 'file matched source: ' => self::Files,
            'SRR, ' => self::Srr,
            'CRC32, ', 'CRC/OSO, ', 'CRC/Size, ' => self::Crc,
            'UID, ' => self::Uid,
            'Mediainfo, ' => self::MediaMovie,
            'PAR2 hash, ' => self::Hash,
            'PAR2, ' => self::Par2,
            default => null,
        };
    }
}
