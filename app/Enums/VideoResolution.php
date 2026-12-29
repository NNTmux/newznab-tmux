<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Category;

enum VideoResolution
{
    case SD;
    case HD;
    case UHD;
    case Ambiguous;

    /** Numeric output sizes take precedence over source labels such as UHD BluRay. */
    public static function detect(string $name): ?self
    {
        if (! preg_match_all('/(?<![a-z0-9])(360p|480p|540p|576p|720p|1080[pi]|2160p)(?:24|25|30|50|60)?(?![a-z0-9])/i', $name, $matches)) {
            return null;
        }

        $resolution = null;
        foreach ($matches[1] as $token) {
            $next = match ((int) $token) {
                2160 => self::UHD,
                1080, 720 => self::HD,
                default => self::SD,
            };
            if ($resolution !== null && $resolution !== $next) {
                return self::Ambiguous;
            }
            $resolution = $next;
        }

        return $resolution;
    }

    public static function fromCategory(int $category): ?self
    {
        return match ($category) {
            Category::MOVIE_SD, Category::TV_SD => self::SD,
            Category::MOVIE_HD, Category::TV_HD => self::HD,
            Category::MOVIE_UHD, Category::TV_UHD => self::UHD,
            default => null,
        };
    }

    public function category(bool $movie): ?int
    {
        return match ($this) {
            self::SD => $movie ? Category::MOVIE_SD : Category::TV_SD,
            self::HD => $movie ? Category::MOVIE_HD : Category::TV_HD,
            self::UHD => $movie ? Category::MOVIE_UHD : Category::TV_UHD,
            self::Ambiguous => null,
        };
    }
}
