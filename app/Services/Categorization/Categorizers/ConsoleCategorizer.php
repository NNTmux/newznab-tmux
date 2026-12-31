<?php

declare(strict_types=1);

namespace App\Services\Categorization\Categorizers;

use App\Models\Category;
use App\Services\Categorization\CategorizationResult;
use App\Services\Categorization\ConsolePlatform;
use App\Services\Categorization\ReleaseContent;
use App\Services\Categorization\ReleaseContext;

class ConsoleCategorizer extends AbstractCategorizer
{
    protected int $priority = 17;

    private const array GROUPS = [
        'alt.binaries.games.xbox' => Category::GAME_XBOX,
        'alt.binaries.games.xbox360' => Category::GAME_XBOX360,
        'alt.binaries.xbox360.gamez' => Category::GAME_XBOX360,
        'alt.binaries.games.wii' => Category::GAME_WII,
        'alt.binaries.wii' => Category::GAME_WII,
        'alt.binaries.wii.gamez' => Category::GAME_WII,
        'alt.binaries.games.nintendods' => Category::GAME_NDS,
        'alt.binaries.nintendo.ds' => Category::GAME_NDS,
        'alt.binaries.games.nintendo3ds' => Category::GAME_3DS,
        'alt.binaries.console.ps3' => Category::GAME_PS3,
        'alt.binaries.games.playstation3' => Category::GAME_PS3,
        'alt.binaries.sony.psp' => Category::GAME_PSP,
    ];

    public function getName(): string
    {
        return 'Console';
    }

    public function shouldSkip(ReleaseContext $context): bool
    {
        $name = str_replace('_', ' ', $context->releaseName);

        // "season2" can be part of a scene game title. Keep episode and video guards intact.
        if (preg_match('/\b(?:NSW|PS5|XBSX)-[a-z0-9]+$/i', $name)) {
            $name = preg_replace('/\bSeason\d+\b/i', '', $name) ?? $name;
        }

        if (preg_match('/\bWiiWare\b.+\bWii-[a-z0-9]+$/i', $name)) {
            $name = preg_replace('/\bEpisode[ .-]+\d+\b/i', '', $name) ?? $name;
        }

        return $context->hasAdultMarkers() || $context->hasSportSourceTag()
            || $context->hasBookSignals() || $context->hasStandaloneSeasonToken()
            || ($context->contentExtension !== null && ReleaseContent::isMediaOrDocument('file.'.$context->contentExtension))
            || ReleaseContent::hasMediaMarkers($name)
            || preg_match('/\b(?:Retromags|MKV|MP4|AVI|x64|x86|exe|msi|SteamRip|FitGirl|3DS[ .-]?Max|WEB[ .-](?:19|20)\d{2})\b/i', $name) === 1;
    }

    public function categorize(ReleaseContext $context): CategorizationResult
    {
        $name = str_replace(['.', '_'], ' ', $context->releaseName);
        $platform = ConsolePlatform::detect($name, $context->contentExtension);
        if ($platform !== null) {
            if (ConsolePlatform::conflictingSubject($context->sourceName)) {
                return $this->noMatch();
            }

            return $this->matched($platform->category, 0.97, 'console_platform');
        }

        // Never fall back to the wrong generation when platform tags disagree.
        if (preg_match('/\b(?:PS[45]|PPSA\d{4,6}|CUSA\d{5}|NSW|Switch|NSP|XCI|XBSX|XSX|XSS|Xbox[ -]?Series)\b/i', $name)) {
            return $this->noMatch();
        }

        $category = match (true) {
            (bool) preg_match('/\b(?:PS[ -]?3|PlayStation[ -]?3|B[CL][UEJAS]S\d{5})\b/i', $name) => Category::GAME_PS3,
            (bool) preg_match('/\b(?:PS[ -]?Vita|PlayStation Vita|PSV)\b/i', $name) => Category::GAME_PSVITA,
            (bool) preg_match('/\b(?:PSP|PlayStation Portable|PSX2PSP)\b/i', $name) => Category::GAME_PSP,
            (bool) preg_match('/\b(?:Xbox[ -]?One|XBONE|XB1)\b/i', $name) => Category::GAME_XBOXONE,
            (bool) preg_match('/\b(?:XBLA|Xbox Live Arcade)\b/i', $name) => Category::GAME_XBOX360DLC,
            (bool) preg_match('/\b(?:Xbox[ -]?360|X360)\b/i', $name) => preg_match('/\b(?:DLC|Add[ -]?On|Expansion|Arcade)\b/i', $name)
                ? Category::GAME_XBOX360DLC : Category::GAME_XBOX360,
            (bool) preg_match('/\bX-?Box\b/i', $name) => Category::GAME_XBOX,
            (bool) preg_match('/\bWii[ -]?U\b/i', $name) => Category::GAME_WIIU,
            (bool) preg_match('/\bWii[ -]?Ware\b/i', $name) => Category::GAME_WIIWARE,
            (bool) preg_match('/\bWii\b/i', $name) => preg_match('/\b(?:VC|Virtual Console|DLC|WAD)\b/i', $name)
                ? Category::GAME_WIIWARE : Category::GAME_WII,
            (bool) preg_match('/\b3DS\b/i', $name) => Category::GAME_3DS,
            (bool) preg_match('/\b(?:NDSi?|Nintendo DS)\b/i', $name) => Category::GAME_NDS,
            default => null,
        };
        if ($category !== null) {
            return $this->matched($category, 0.9, 'console_legacy');
        }

        $game = preg_match('/\b(?:ROMs?(?:et)?|Redump|No Intro|TOSEC|ISO|PAL|NTSC|WBFS|RVZ|CSO|UMD|JTAG|RGH|XGD[23]|eShop)\b/i', $name);
        if (preg_match('/\b(?:PS[12X]|PSOne|PlayStation (?:1|2|One)|SNES|NES|N64|Nintendo 64|Super Nintendo|Nintendo Entertainment System|Game ?Boy|GB[AC]|Dreamcast|GameCube|Neo ?Geo|PCEngine|TurboGrafx|Intellivision|Colecovision|MAME|3DO|SEGA (?:Genesis|CD|Saturn|32X|Master System))\b/i', $name)
            || ($game && preg_match('/\b(?:N?GC|SEGA|Saturn|Atari|(?<!\d )GB)\b/i', $name))) {
            return $this->matched(Category::GAME_OTHER, 0.8, 'retro_console');
        }

        $group = self::GROUPS[strtolower($context->groupName)] ?? null;
        $sceneArchive = match ($group) {
            Category::GAME_PS3 => preg_match('/^(?:duplex|dpx)-[a-z0-9]/i', $name),
            Category::GAME_XBOX360 => preg_match('/^(?:complex|cpx|imars)-[a-z0-9]/i', $name),
            Category::GAME_WII => preg_match('/^(?:wiierd|wiizard)-[a-z0-9]/i', $name),
            default => false,
        };
        if ($group !== null && ($game || $sceneArchive)) {
            return $this->matched($group, 0.65, 'console_group_with_game_evidence');
        }

        return $this->noMatch();
    }
}
