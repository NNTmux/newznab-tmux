<?php

declare(strict_types=1);

namespace App\Services\NameFixing\Patterns;

use App\Services\Categorization\ConsolePlatform;
use App\Services\Categorization\ReleaseContent;

/**
 * Regex patterns for Game release name matching.
 *
 * Supports modern platforms and scene groups.
 */
final class GamePatterns
{
    // ========================================================================
    // MODERN CONSOLE PATTERNS
    // ========================================================================

    /**
     * Modern console releases (PS5, Xbox Series, Switch).
     * Example: Game.Name.NSW-GROUP or Game.Name.PS5-GROUP
     */
    public const MODERN_CONSOLE = '/\w[\-\w.\',;& ]+(NSW|PS[345P]|PSV|XBSX|XSX|XBOX[._ -]?SERIES[._ -]?[XS]|XBOX[._ -]?ONE|XBOX360?|WiiU?|Switch)[._ -](INTERNAL|PROPER|READNFO|READ[._ -]?NFO|MULTI\d{1,2})?[._ -]?[\-\w.\',;& ]+\-[A-Za-z0-9]+$/i';

    /**
     * Region-based game releases.
     * Example: Game.Name.EUR.PS5-GROUP
     */
    public const REGION_CONSOLE = '/\w[\-\w.\',;& ]+(ASIA|DLC|EUR|GOTY|JPN|KOR|MULTI\d{1}|NTSCU?|PAL|RF|Region[._ -]?Free|USA|XBLA)[._ -](DLC[._ -]Complete|FRENCH|GERMAN|MULTI\d{1}|PROPER|PSN|READ[._ -]?NFO|UMD)?[._ -]?(GC|NDS|NGC|PS[345P]|PSP|PSV|Switch|NSW|Wii(U)?|XBOX(360|ONE|SERIES)?|XBSX)[\-\w.\',;& ]+\w/i';

    /**
     * Console with scene group.
     * Example: Game.Name.PS5-CODEX
     */
    public const CONSOLE_SCENE_GROUP = '/\w[\-\w.\',;& ]+(GC|NDS|NGC|PS[345P]|Switch|NSW|Wii(U)?|XBOX(360|ONE|SERIES)?|XBSX)[._ -](CODEX|DUPLEX|PLAZA|SKIDROW|RELOADED|CPY|EMPRESS|RAZOR1911|HOODLUM|DARKSiDERS|FLT|TiNYiSO|ANOMALY|iNSOMNi|OneUp|STRANGE|SWAG|SKY|SUXXORS)[\-\w.\',;& ]+\w/i';

    // ========================================================================
    // PC GAME PATTERNS
    // ========================================================================

    public const string PC_GROUPS = '0x0007|ALiAS|ANOMALY|BACKLASH|BAT|BLASTCiTY|CHRONOS|CODEX|CONSPIRACY|CPY|CROSSFiRE|DARKSiDERS|DELiGHT|DEViANCE|DINOByTES|DOGE|DODI|DVN|ELAMIGOS|EMPRESS|ENiGMA|FANiSO|FAS(?:DOX|iSO)|FCKDRM|FITGIRL|FLT|FLTDOX|GGS|GOG(?:-?GAMES)?|GOLDBERG|HATRED|HI2U|HOODLUM|I[ ._]KnoW|iNLAWS|JAGUAR|KACZKRULL|KAOS|KaOsKrew|LAZARUS|LiGHTFORCE|MEPHISTO|OUTLAWS|PARADOX|PHOENIX|PLAZA|POSTMORTEM|PROPHET|PROVOKED|RADIUM|RAZOR(?:1911|DOX)|RELOADED|REVOLUTiON|RUNE|SAFARi|SCRUBS|SiLENTGATE|SiMPLEX|SKIDROW|SPLiNTERCELL|STEAMPUNKS|SUXXORS|TENOKE|TiNYiSO|UNLEASHED|VENGEANCE|ViTALiTY|VENOM|VACE|ZEKE|XATAB|ALI213|3DMGAME';

    public const string PC_SUFFIX = '/-(?:'.self::PC_GROUPS.')$/i';

    private const string PC_KEYWORDS = '/(?:\bPC[ ._-]?GAMES?\b|\[PC\]|\(PC\)|\b(?:Steam[ ._-]?(?:Rip|Unlocked)|Retail[ ._-]*PC|DRM[ ._-]?Free|GOG[ ._-]?(?:Games|Galaxy|Classic)|FitGirl[ ._-]?Repack|DODI[ ._-]?Repack)\b)/i';

    public const string PC_SCENE_GROUP = '/^[\pL\pN][\w.\x27,&+(): -]*-(?:'.self::PC_GROUPS.')$/iu';

    public static function sceneTitle(string $text): ?string
    {
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $candidate = trim($line, " \t|\"[]");
            if (mb_strlen($candidate) <= 255 && preg_match(self::PC_SCENE_GROUP, $candidate) && self::isPcGame($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public static function isConsole(string $name): bool
    {
        return (bool) preg_match('/\b(?:PS[2345P]|PlayStation|PSV(?:ita)?|Xbox\s?(?:Series|One|360|SX|SS)?|XBSX|WiiU?|3DS|NDS|GameCube|NGC|CUSA\d{5}|PPSA\d{4,6}|XCI|NSP|PKG)\b/i', str_replace('_', ' ', $name))
            || ConsolePlatform::detect($name) !== null;
    }

    public static function isPcGame(string $name): bool
    {
        if (! preg_match(self::PC_SUFFIX, $name) && ! preg_match(self::PC_KEYWORDS, $name)) {
            return false;
        }

        return ! self::isConsole($name) && ! preg_match('/\bMac[ ._-]?OS[ ._-]?X?\b/i', $name)
            && ! ReleaseContent::hasMediaMarkers($name) && ReleaseContent::publication($name) === null;
    }

    /**
     * Modern platforms.
     */
    public const PLATFORMS = [
        'NSW' => 'Nintendo Switch',
        'PS5' => 'PlayStation 5',
        'PS4' => 'PlayStation 4',
        'PS3' => 'PlayStation 3',
        'PSP' => 'PlayStation Portable',
        'PSV' => 'PlayStation Vita',
        'XBSX' => 'Xbox Series X/S',
        'XSX' => 'Xbox Series X',
        'XBOX ONE' => 'Xbox One',
        'XBOX360' => 'Xbox 360',
        'Switch' => 'Nintendo Switch',
        'WiiU' => 'Wii U',
        'Wii' => 'Wii',
        'NDS' => 'Nintendo DS',
        '3DS' => 'Nintendo 3DS',
        'PC' => 'PC',
        'MAC' => 'macOS',
        'LINUX' => 'Linux',
    ];

    // ========================================================================
    // PATTERN COLLECTIONS
    // ========================================================================

    /**
     * Get all patterns in priority order.
     *
     * @return array<string, mixed>
     */
    public static function getAllPatterns(): array
    {
        return [...self::getConsolePatterns(), ...self::getPCPatterns()];
    }

    /**
     * Get console patterns only.
     *
     * @return array<string, mixed>
     */
    public static function getConsolePatterns(): array
    {
        return [
            'MODERN_CONSOLE' => self::MODERN_CONSOLE,
            'REGION_CONSOLE' => self::REGION_CONSOLE,
            'CONSOLE_SCENE_GROUP' => self::CONSOLE_SCENE_GROUP,
        ];
    }

    /**
     * Get PC game patterns only.
     *
     * @return array<string, mixed>
     */
    public static function getPCPatterns(): array
    {
        return [
            'PC_SCENE_GROUP' => self::PC_SCENE_GROUP,
        ];
    }
}
