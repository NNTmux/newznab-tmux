<?php

declare(strict_types=1);

namespace App\Services\Categorization;

use App\Models\Category;
use App\Services\NameFixing\Data\NzbSplitSubject;

/** Evidence shared by the XXX pipe and the other categorizers' skip checks. */
final class AdultContent
{
    private const string STUDIOS = 'Brazzers|NaughtyAmerica|RealityKings|Bangbros|BangBros18|TeenFidelity|PornPros|SexArt|WowGirls|BlackedRaw|Tushy'
        .'|TushyRaw|Bellesa|Defloration|MetArt|MetArtX|TheLifeErotic|VivThomas|JoyMii|Nubiles|NubileFilms|Anilos'
        .'|FamilyStrokes|X-Art|Twistys|WetAndPuffy|WowPorn|MomsTeachSex|Mofos|BangBus|Passion-HD|EvilAngel|DorcelClub'
        .'|CherryPimps|PureTaboo|Lady[._ -]?Lyne|TeamSkeet|GirlsWay|SweetSinner|NewSensations|Digital[._ -]?Playground|HardX|Shoplyfter(?:Mylf)?'
        .'|JulesJordan|ManuelFerrara|LesbianX|AllAnal|DarkX|Elegant[._ -]?Angel|ZeroTolerance|PornFidelity'
        .'|Kelly[._ -]?Madison|DDF[._ -]?Network|21Sextury|21Naturals|SexMex|SpankBang|PornWorld|LegalPorno|AnalVids'
        .'|GonzoXXX|RoccoSiffredi|Fake[._ -]?Hub|FakeAgent|FakeTaxi|FakeHostel|PublicAgent|StrandedTeens|Property[._ -]?Sex'
        .'|Dane[._ -]?Jones|Lets[._ -]?Doe[._ -]?It|Office[._ -]?Obsession|SexyHub|Massage[._ -]?Rooms|Fitness[._ -]?Rooms'
        .'|Female[._ -]?Agent|MissaX|All[._ -]?Girl[._ -]?Massage|Fantasy[._ -]?Massage|Nurumassage|Soapymassage'
        .'|Reality[._ -]?Junkies|Perv[._ -]?Mom|Bad[._ -]?Milfs|Milf[._ -]?Body|Step[._ -]?Siblings|Sis[._ -]?Loves[._ -]?Me'
        .'|Brother[._ -]??Crush|Dad[._ -]?Crush|Mom[._ -]?Knows[._ -]?Best|Bratty[._ -]?Sis|My[._ -]?Family[._ -]?Pies'
        .'|Nubiles[._ -]?Porn|Step[._ -]?Fantasy|Caught[._ -]?Fapping|She[._ -]?Will[._ -]?Cheat'
        .'|Dirty[._ -]?Wives[._ -]?Club|Big[._ -]?Tits[._ -]?Round[._ -]?Asses|Ass[._ -]?Parade|Monsters[._ -]?Of[._ -]?Cock'
        .'|Brown[._ -]?Bunnies|Teens[._ -]?Love[._ -]?Huge[._ -]?Cocks|Ass[._ -]?Masterpiece|Bang[._ -]?Casting|Holed|Tiny4K'
        .'|Lubed|POVD|Exotic4K|CastingCouch[._ -]?X|Casting[._ -]?Couch|Creampie[._ -]?Angels|Digital[._ -]?Desire|Femjoy'
        .'|Hegre|Joymii|Met[._ -]?Art|MPL[._ -]?Studios|Rylsky[._ -]?Art|Showy[._ -]?Beauty|Stunning18|Photodromm'
        .'|Watch4Beauty|Wow[._ -]?Girls|Yonitale|DivineBitches|Device[._ -]?Bondage|Hogtied|Wired[._ -]?Pussy'
        .'|Fucking[._ -]?Machines|Ultimate[._ -]?Surrender|Everything[._ -]?Butt|Public[._ -]?Disgrace'
        .'|Sex[._ -]?And[._ -]?Submission|The[._ -]?Training[._ -]?Of[._ -]?O|Bound[._ -]?Gang[._ -]?Bangs'
        .'|Electro[._ -]?Sluts|Whipped[._ -]?Ass|TS[._ -]?Seduction|TS[._ -]?Pussy[._ -]?Hunters|Men[._ -]?In[._ -]?Pain'
        .'|Foot[._ -]?Worship|Water[._ -]?Bondage|Sadistic[._ -]?Rope|Infernal[._ -]?Restraints|Sexually[._ -]?Broken'
        .'|Hard[._ -]?Tied|Real[._ -]?Time[._ -]?Bondage|Strict[._ -]?Restraint|Mommys[._ -]?Boy|AllOver30|MyFirst|10musume'
        .'|Caribbeancom|Heyzo|Pacopacomama|1Pondo|TokyoHot|Mommy[._ -]?Blows[._ -]?Best|Milfs[._ -]?Like[._ -]?It[._ -]?Big'
        .'|Mommy[._ -]?Got[._ -]?Boobs|My[._ -]?Friends[._ -]?Hot[._ -]?Mom|Seduced[._ -]?By[._ -]?A[._ -]?Cougar'
        .'|Hot[._ -]?Mom[._ -]?Next[._ -]?Door|Jacquie[._ -]?Et[._ -]?Michel(?:[._ -]?(?:TV|Elite))?';

    public const string AMBIGUOUS_STUDIOS = 'Bang|Babes|Deeper|Vixen|Blacked|Kink|Score|Private|Wicked|Colette|ArchAngel|Hustler|Penthouse|Family[._ -]?Therapy|Playboy';

    public const string VR_SITES = 'SexBabesVR|LittleCapriceVR|VRoomed|VRMagic|TonightsGirlfriend|NaughtyAmericaVR|BaDoinkVR|WankzVR|VRBangers'
        .'|StripzVR|RealJamVR|TmwVRnet|MilfVR|KinkVR|CzechVR(?:Fetish)?|HoloGirlsVR|WetVR|XSinsVR|VRCosplayX|BIBIVR|SLR'
        .'|SexLikeReal|CutiesVR|18VR|PornCornVR|DarkRoomVR|JackAndJillVR|PasstroughVR|JUVR|KIWVR|KAVR|NKKVR|VRSPy|BadoinkVR'
        .'|SinsVR|FuckPassVR|CRVR|CatalinaCruzVR|StockingsVR|VirtualRealPorn|VRHush|VRConk|SwallowBay';

    public const string VR_DEVICE = '/\b(?:GearVR|Oculus|Quest[123]|PSVR|Vive|Pimax)\b/i';

    public const string VR_MARKER = '/\b(?:XXX)?VR(?:180|360)?\b/i';

    // A site suffix is useful once adult content is established. Random strings can also end in "vr".
    public const string VR_BRAND = '/\b(?:[a-z0-9]{3,}VR|VRLatina|VRPlayful|VRAllure|VRGirlz|VRedging|VRmassaged|VRMansion|VRHotwife|CzechVRCasting|POVROriginals|SLROriginals)\b/i';

    public const string COUNTED_PACK = '/\b(?:[2-9]|\d{2,})[ ._-]videos[ ._-]pack\b/i';

    public const string CLIP_VIDEO = '/\b(?:720p|1080p|2160p|4k|mp4|mkv|avi|wmv)\b/i';

    public const string VIDEO_MARKERS = '/\b(?:mp4|mkv|wmv|avi|mov|webm|m4v|[hx][ ._-]?26[45]|hevc|xvid|divx)\b/i';

    private const string DATED_SITES = 'Bellesa[ ._-]?House|Brazzers[ ._-]?Exxtra|Lesbea|Frolic[ ._-]?Me|Straplez|Backroom[ ._-]?Casting[ ._-]?Couch'
        .'|Czech[ ._-]?Sex[ ._-]?Casting|Gloryhole[ ._-]?Swallow|Exploited[ ._-]?College[ ._-]?Girls'
        .'|Net[ ._-]?Video[ ._-]?Girls|Milf[ ._-]?In[ ._-]?My[ ._-]?Bed|Mom[ ._-]?Wants[ ._-]?To[ ._-]?Breed';

    private const string DATE = '(?:19|20)\d{2}[ ._-](?:0[1-9]|1[0-2])[ ._-](?:0[1-9]|[12]\d|3[01])';

    public const string IMAGE_SET = '/\b(?:(?:image|picture|photo)[ ._-]?sets?|ABPEA|JPE?Gs?|wallpapers?)\b/i';

    private const string AI_TAG = '(?:\[\s*AI\s*\]|\(\s*AI\s*\))';

    /** Bare Ai is also a performer's name. Match generation labels, not subtitles or upscaling. */
    public static function hasAiLabel(string $name, string $subject = ''): bool
    {
        return ($subject !== '' && self::hasAiTag($subject))
            || (stripos($name, 'ai') !== false && preg_match('/'.self::AI_TAG
                .'|(?<![\pL\pN])AI(?:[ ._-]*(?:Generated|Porn)|[ ._-]+Futa)(?![\pL\pN])'
                .'|^\s*AI[ ._-]+Drama(?![\pL\pN])/iu', $name) === 1);
    }

    /** The title extractor can discard a leading tag before the XXX pipe runs. */
    public static function hasAiTag(string $subject): bool
    {
        return preg_match('/^\s*'.self::AI_TAG.'/i', $subject) === 1;
    }

    public static function supportsAiCategory(ReleaseContext $context, bool $adultMatch): bool
    {
        if (self::hasNonVideoEvidence($context) || $context->hasSportSourceTag()) {
            return false;
        }

        if ($adultMatch || $context->knownAdult) {
            return true;
        }

        // Most labelled clips have only an adult group and a video height as supporting evidence.
        return $context->isAdultGroup() && ! $context->hasEpisodeToken() && ! self::hasMainstreamStructure($context)
            && (self::videoCategory($context->releaseName) !== null
                || preg_match(self::VIDEO_MARKERS, $context->releaseName)
                || preg_match('/\b(?:photos?|pictures?|images?|pics?)\b/i', $context->releaseName));
    }

    public static function hasExplicitMarker(string $name): bool
    {
        $name = str_replace('_', ' ', $name);

        return preg_match('/\b(?:XXX(?:VR(?:180|360)?)?|'.self::STUDIOS.'|'.self::VR_SITES.')\b/i', $name) === 1
            || (preg_match('/\b(?:Creampie|Bukkake)\b/i', $name) && preg_match(self::CLIP_VIDEO, $name));
    }

    /** A word like "Private" or "Toy" also occurs in ordinary film and episode titles. */
    public static function hasMainstreamStructure(ReleaseContext $context): bool
    {
        $name = str_replace('_', ' ', $context->releaseName);
        if (self::hasNonVideoEvidence($context) || $context->hasSportSourceTag()) {
            return true;
        }

        $season = preg_match('/\bS\d{1,3}(?:[ .-]?E\d{1,4})?\b/i', $name);
        if (! $season && ! preg_match('/\b(?:19|20)\d{2}\b/', $name)) {
            return false;
        }

        // Dated fixtures and studio clips share a date followed by several names.
        if (preg_match('/\b(?:19|20)?\d{2}[ .-]\d{2}[ .-]\d{2}\b/', $name)) {
            return preg_match('/^([a-z0-9]+)[ .-]/i', $name, $prefix) === 1
                && NzbSplitSubject::isSportTag($prefix[1]);
        }

        $source = preg_match('/\b(?:Blu[ .-]?Ray(?:Rip)?|[BH][DR]Rip|WEB(?:[ .-]?(?:DL|Rip|HD))?|HDTV|DVDRip|Remux)\b/i', $name);
        $quality = self::videoCategory($name) !== null || preg_match('/\bm(?:720|1080)p\b/i', $name);
        if ($season) {
            return $source || $quality;
        }

        // REPACK / PROPER are also common on studio clips. Require source or encoding evidence.
        return $quality && ($source || preg_match('/\b(?:[hx][ .-]?26[45]|AVC|HEVC|DTS|E?AC3)\b/i', $name));
    }

    private static function hasNonVideoEvidence(ReleaseContext $context): bool
    {
        return $context->hasBookSignals()
            || preg_match('/\b(?:mp3|m4b|x64|x86|msi|exe|msixbundle|NSP|XCI|PS[345]|Xbox|TENOKE|SKIDROW|FitGirl|SteamRip)\b/i', $context->releaseName)
            || (preg_match('/\b(?:flac|single[ ._-]web)\b/i', $context->releaseName)
                && ! preg_match('/\b(?:\d{3,4}[pi]|Blu[ ._-]?Ray|Remux|[hx][ ._-]?26[45])\b/i', $context->releaseName));
    }

    /** Group membership alone cannot overrule a real TV, music or software release. */
    public static function hasGroupEvidence(ReleaseContext $context): bool
    {
        if (! $context->isAdultGroup() || $context->hasSportSourceTag() || $context->hasDocumentContent()) {
            return false;
        }

        $name = str_replace('_', ' ', $context->releaseName);
        // A counted video pack can also have a year, WEB-DL or "Video Magazine" in its title.
        if (preg_match(self::COUNTED_PACK, $name)
            && self::videoCategory($name) !== null
            && ! preg_match('/\b(?:PDF|EPUB|MP3|FLAC|installer|x64|S\d+E\d+)\b/i', $name)) {
            return true;
        }

        if (self::hasNonVideoEvidence($context)) {
            return false;
        }

        if (preg_match('/[ .]-[ .].+[ .]-[ .]'.self::DATE.'$/', $name)
            && ! preg_match('/\b(?:HDTV|Blu[ .-]?Ray|WEB[ .-]?(?:DL|Rip))\b/i', $name)) {
            return true;
        }

        if (preg_match(self::IMAGE_SET, $name) && ! preg_match(self::VIDEO_MARKERS, $name)) {
            return true;
        }

        if (self::videoCategory($name) === null) {
            return false;
        }

        if (preg_match('/^(?:'.self::DATED_SITES.')\b/i', $name) && preg_match('/\b'.self::DATE.'\b/', $name)) {
            return true;
        }

        if (preg_match('/\b(?:Gangbang|Creampie|Bukkake|Cumshot)\b/i', $name)
            || preg_match('/^(?:Jacks[ .-]POV|FapHouse|Private[ .-]Fetish)\b/i', $name)) {
            return true;
        }

        $specialized = preg_match(self::VR_MARKER, $name)
            || preg_match(self::VR_DEVICE, $name)
            || preg_match(self::VR_BRAND, $name)
            || preg_match('/\b(?:mega[ .-]?pack|pack[ .-](?:vol|#)\d+)\b/i', $name);

        return $specialized && ! self::hasMainstreamStructure($context);
    }

    /** Only refine releases already identified as adult. A resolution never establishes that identity. */
    public static function videoCategory(string $name): ?int
    {
        $name = str_replace('_', ' ', $name);
        $height = 0;
        if (preg_match_all('/(?<![a-z0-9])(?:\d{3,5}x)?([1-9]\d{2,3})[pi](?:24|25|30|50|60)?(?![a-z0-9])/i', $name, $matches)) {
            foreach ($matches[1] as $pixels) {
                $value = (int) $pixels;
                if ($value >= 240 && $value <= 8640) {
                    $height = max($height, $value);
                }
            }
        }

        return match (true) {
            $height >= 2160,
            (bool) preg_match('/\b(?:4K|8K|UHD|Ultra[._ -]?HD)\b/i', $name),
            $height === 0 && preg_match('/\b[5-7]K\b/i', $name) => Category::XXX_UHD,
            $height >= 720, (bool) preg_match('/\b(?:FullHD|FHD)\b/i', $name) => Category::XXX_HD,
            $height > 0 => Category::XXX_SD,
            default => null,
        };
    }
}
