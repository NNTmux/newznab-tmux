<?php

declare(strict_types=1);

namespace App\Services\Categorization;

use App\Models\Category;

/** Platform tags shared by the pipeline, stored release review and metadata parser. */
final readonly class ConsolePlatform
{
    public const array MODERN = [
        Category::GAME_SWITCH => 'Nintendo Switch',
        Category::GAME_XBOX_SERIES => 'Xbox Series X/S',
        Category::GAME_PS5 => 'PlayStation 5',
    ];

    private const string TAG = '~\b(?:
        (?<ps5>PS5|PlayStation[ -]?5|PPSA\d{4,6})
        |(?<ps4>PS4|PlayStation[ -]?4|CUSA\d{5})
        |(?<switch>Nintendo[ -]?Switch|NSP|XCI)
        |(?<series>Xbox[ -]?Series[ -]?[XS](?:[|/][XS])?|XBSX)
        |(?<short>NSW|XSX|XSS|Switch)
    )\b~ix';

    public function __construct(public int $category, public string $title) {}

    /** An unrelated track or guide can share its basename with a scene release. */
    public static function conflictingSubject(string $subject): bool
    {
        if ($subject === '') {
            return false;
        }
        $name = str_replace('_', ' ', $subject);

        return preg_match('/\b(?:flac|mp3|m4b|epub|pdf|cbz|mkv|mp4|avi|S\d+E\d+|WEB[ .-]?(?:DL|RIP)|Blu[ .-]?Ray|(?:720|1080|2160)p)\b/i', $name) === 1
            || ReleaseContent::publication($name) !== null;
    }

    /** Ambiguous abbreviations need a scene suffix or independent package evidence. */
    public static function detect(string $name, ?string $extension = null): ?self
    {
        $name = str_replace(['.', '_'], ' ', $name);
        $switchPackage = in_array(strtolower($extension ?? ''), ['xci', 'nsp'], true);
        $category = $switchPackage ? Category::GAME_SWITCH : null;
        $end = strlen($name);
        preg_match_all(self::TAG, $name, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tags as $tag) {
            [$token, $offset] = $tag[0];
            $id = match (true) {
                $tag['ps5'][1] >= 0 => Category::GAME_PS5,
                $tag['ps4'][1] >= 0 => Category::GAME_PS4,
                $tag['switch'][1] >= 0 => Category::GAME_SWITCH,
                $tag['series'][1] >= 0 => Category::GAME_XBOX_SERIES,
                default => in_array(strtoupper($token), ['NSW', 'SWITCH'], true)
                    ? Category::GAME_SWITCH : Category::GAME_XBOX_SERIES,
            };
            if (isset($tag['short'])) {
                $suffix = substr($name, $offset + strlen($token));
                $scene = preg_match('~^-[a-z0-9]{2,20}(?:$| / | \[| (?:part\d+ |r\d{2}|rar\b))~i', $suffix);
                if (preg_match('/^-(?:TENOKE|RUNE|GOG|FitGirl|SKIDROW|ElAmigos)$/i', $suffix)) {
                    continue;
                }
                if (! $scene && ! ($id === Category::GAME_SWITCH && ($switchPackage || preg_match('/\b(?:XCI|NSP)\b/i', $name)))) {
                    continue;
                }
            }
            if ($category !== null && $category !== $id) {
                return null;
            }
            $category = $id;
            $end = min($offset, $end);
        }
        if ($category === null || preg_match('/\b(?:PS3|Xbox[ -]?(?:One|360)|WiiU?|3DS|NDS|PSP|PSVita)\b/i', $name)) {
            return null;
        }

        $title = trim(substr($name, 0, $end), " \t-[]()");
        $title = preg_replace('/\s+(?:update|incl(?:uding)? DLC|DLC|v\d+(?: \d+)*|MULTI\d+|USA|EUR|JPN|PAL|NTSC)\b.*$/i', '', $title) ?? $title;

        return new self($category, trim($title));
    }
}
