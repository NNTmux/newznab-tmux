<?php

declare(strict_types=1);

namespace App\Services\Categorization\Categorizers;

use App\Models\Category;
use App\Services\Categorization\AdultContent;
use App\Services\Categorization\CategorizationResult;
use App\Services\Categorization\ReleaseContext;

/**
 * Categorizer for Adult/XXX content.
 */
class XxxCategorizer extends AbstractCategorizer
{
    protected int $priority = 10; // High priority - should run early

    // Adult keywords
    protected const ADULT_KEYWORDS = 'Anal|Ass|BBW|BDSM|Blow|Boob|Casting|Couch|Cock|Compilation|Cum|Dick|Dildo|Facial|Fetish|Fuck|Gang|Hardcore|Homemade|Horny|Interracial|Lesbian|MILF|Masturbat|Nympho|Oral|Orgasm|Penetrat|Pornstar|POV|Pussy|Riding|Seduct|Sex|Shaved|Slut|Squirt|Suck|Swallow|Threesome|Tits|Titty|Toy|Virgin|Whore';

    // The extractor converts the dot before a domain suffix to a space.
    private const string GENERIC_VR_SITE = '/\b[A-Z][A-Za-z0-9]{2,}VR[. ](?:com|net|tv)\b/i';

    // JAV studios and sites
    protected const JAV_STUDIOS = '10musume|Caribbeancom(?:pr)?|Heyzo|Pacopacomama|1Pondo|Tokyo-?Hot|Gachinco|Kin8tengoku|HeyDouga|S-Cute|Muramura|JavHD|Mesubuta|Hitozuma[._ -]?Giri';

    // JAV label prefixes of LABEL-123 product codes, taken from codes posted to the adult groups.
    // Everyday words and names (START, LOVE, CLUB, LULU) and two-letter labels are left out;
    // JAV_CODE_AT_START covers those in adult groups.
    protected const JAV_LABELS = 'AARM|ABF|ABP|ABW|ACHJ|ACZD|ADN|AGAV|AGMX|AJVR|AKDL|ALDN|ALOG|AMBI|ANAV|ANKB|APAK|APGH|APKH|APNS|APRG|AQUCO|AQULA|ARSO|ATID|ATVR|ATYA|AUKG|AVOP|AVSA|AWAW|BACJ|BAGR|BASJ|BBAN|BBTU|BDA|BEAF|BIBIVR|BIJN|BLK|BLOR|BOBB|BOKD|CAWB|CAWD|CEAD|CEMD|CESD|CHERD|CHUC|CJOB|CJOD|CJVR|CNSTV|CRNX|CRVR|DANDYA|DASD|DASS|DAVK|DBNK|DDFF|DDOB|DEVR|DFE|DLDSS|DNJR|DOKS|DOPP|DRPT|DSAM|DSJH|DSOD|DSVR|DTKM|DVAJ|DVDES|DVDMS|DVEH|DVMM|DVRT|EBOD|EBVR|EBWH|EKDV|EMBZ|ENKI|EROFV|EYAN|FAYS|FCVR|FERA|FGAN|FJIN|FLAV|FNEW|FNS|FOCS|FPRE|FSBK|FSDSS|FSTU|FTHTD|FTKD|FTN|FUVR|FWAY|GAID|GAJK|GARA|GBSA|GEBB|GMEM|GOJI|GOJU|GSUMK|GVG|GVH|HAZU|HBAD|HDKA|HERY|HEZ|HIKR|HJMO|HMDNV|HMN|HNBR|HND|HNDS|HNHU|HNVR|HODV|HOKS|HOMA|HONB|HRSM|HSODA|HTHD|HTMA|HUBLK|HUNTA|HUNTB|HUNTC|HUNVR|HZGD|IBW|IDPC|IENE|IENF|IESP|INSTV|IPBZ|IPTD|IPVR|IPX|IPZ|IPZZ|JBD|JERA|JJBK|JJDA|JMTY|JRZE|JUC|JUFD|JUFE|JUKF|JUMS|JUQ|JUR|JURA|JUTA|JUVR|JUX|JUY|JUYU|JYMA|KAGP|KAVR|KAWD|KIWVR|KMHRS|KNMB|KSBJ|KTB|KTKL|KTRA|LZDM|MAAN|MADM|MADV|MARAA|MARR|MBRAA|MBRBN|MDBK|MDHR|MDTM|MDVHJ|MDVIJ|MDVR|MDYD|MEKO|MESS|MESU|MEYD|MFCS|MFYD|MGMQ|MGOLD|MIAA|MIAB|MIAD|MIAE|MIBB|MIDA|MIDD|MIDE|MIDV|MIFD|MIGD|MIHD|MIKR|MIMK|MIRD|MISM|MIZD|MKCK|MKMP|MKON|MMKZ|MMPB|MMRAA|MMUS|MNGS|MOGI|MOND|MOOC|MREC|MRHP|MRSS|MUCD|MUDR|MUFR|MUKA|MUKC|MUKD|MVSD|MXGS|MYBA|NACR|NACT|NAMH|NASK|NCYF|NEWM|NGHJ|NGOD|NHDTA|NHDTB|NHDTC|NHVR|NIMA|NITR|NKKD|NKKVR|NMSL|NPJB|NPJS|NSFS|NSODN|NSPS|NTRD|NTRH|NYKD|OAE|ODVHJ|OFES|OFJE|OFKU|OFSD|OFTR|OMHD|ONEX|ONEZ|ONSG|OTIN|PAKO|PFAS|PFES|PGD|PIYO|PKPD|PKPL|PKPR|PPPD|PPPE|PPVR|PRED|PRIN|PRST|PRWF|PXVR|QRDA|RBD|RBK|RCT|RCTD|REBD|RKI|RLMP|RMER|ROYD|RPIN|SABA|SAIT|SAVR|SBNS|SCOP|SCPX|SDAB|SDAM|SDDE|SDJS|SDMM|SDMT|SDMU|SDNM|SDSI|SGKI|SGSR|SHKD|SIRO|SIVR|SKMJ|SKTH|SMKD|SMOK|SMOM|SMRA|SNIS|SNOS|SOAN|SOAV|SODAH|SODS|SOE|SONE|SORA|SPRD|SQTE|SSIS|SSNI|SSPD|STARS|STSK|SUJI|SVBGR|SVCAO|SVFLA|SVMGM|SVVRT|SYKH|TAMO|TANF|TENN|TIKB|TIMD|TKFC|TMAVR|TNOZ|TOTK|TOTTE|TSDS|TYOD|UBUG|UMAN|UMSO|URE|URMT|URVRSP|USAG|USBA|VAGU|VDD|VEC|VEMA|VENU|VENX|VICD|VNDS|VRKM|VRPRD|WAAA|WANZ|WAVR|WTB|XMOM|XRLE|XVSR|YAKO|YMDD|YMDS|YMRK|YOCH|YUJ|ZUKO';

    // A known label opening the name with another separator: `MIDE.767`, `MIDE 767` (the pipeline turns
    // dots and underscores into spaces). A year is not a code number.
    protected const JAV_LABEL_AT_START = '/^(?:'.self::JAV_LABELS.')[ ._](?!(?:19|20)\d{2}(?:$|[ ._-]))\d{3,5}(?=$|[ ._-])/i';

    // Any product code opening the name: `CLUB.697`, `CLUB 697`, `CLUB-697`, `dasd00154`. A year is not a code number.
    protected const JAV_CODE_AT_START = '/^(?=[A-Z0-9]*[A-Z])(?:[A-Z0-9]{2,6}[ ._-](?!(?:19|20)\d{2}(?:$|[ ._-]))\d{3,5}|[A-Z]{2,6}00\d{3})(?=$|[ ._-])/i';

    // A full date marks a western site clip (`WUNF 203 - Emma Hix - 2016-12-03`)
    protected const SCENE_DATE = '/(?:19|20)\d{2}[ ._-]\d{2}[ ._-]\d{2}/';

    public function getName(): string
    {
        return 'XXX';
    }

    public function categorize(ReleaseContext $context): CategorizationResult
    {
        $name = str_replace('_', ' ', $context->releaseName);
        $javResult = $this->checkJav($context);

        $adultMatch = $javResult !== null || $context->hasConfirmedAdultContent() || $this->looksLikeXxx($name, $context);
        if (($context->aiTag || AdultContent::hasAiLabel($name, $context->sourceName))
            && AdultContent::supportsAiCategory($context, $adultMatch)) {
            return $this->matched(Category::XXX_AI, 0.95, 'xxx_ai');
        }

        if (! $adultMatch) {
            return $this->noMatch();
        }

        return $this->checkOnlyFans($context)
            ?? $javResult
            ?? $this->checkImageset($name)
            ?? $this->checkVR($name)
            ?? $this->checkDVD($name)
            ?? $this->checkPack($name)
            ?? $this->checkResolution($name, $context->poster)
            ?? $this->matched(Category::XXX_OTHER, 0.6, 'other');
    }

    private function looksLikeXxx(string $name, ReleaseContext $context): bool
    {
        $studio = preg_match('/\b(?:'.AdultContent::AMBIGUOUS_STUDIOS.')\b/i', $name);
        $clip = preg_match('/\b(?:'.self::ADULT_KEYWORDS.')\b/i', $name)
            && preg_match(AdultContent::CLIP_VIDEO, $name);
        // A date followed by two words is also common in broadcasts and sports fixtures.
        $datedSite = $context->isAdultGroup()
            && preg_match('/^[a-z]+[. -](?:19|20)?\d{2}[. -]\d{2}[. -]\d{2}[. -][a-z]+[. -][a-z]+[. -]/i', $name)
            && ! preg_match('/\b(?:S\d+E\d+|Episode|Season|HDTV|PDTV)\b/i', $name);

        $vrSite = preg_match(self::GENERIC_VR_SITE, $name)
            && (preg_match(AdultContent::VR_DEVICE, $name) || preg_match(AdultContent::VR_MARKER, $name));

        return ($studio || $clip || $datedSite || $vrSite)
            && ! AdultContent::hasMainstreamStructure($context);
    }

    protected function checkOnlyFans(ReleaseContext $context): ?CategorizationResult
    {
        if (! $context->hasOnlyFansMarker()) {
            return null;
        }

        $name = str_replace('_', ' ', $context->releaseName);

        // Skip photo packs unless there's a video hint
        if ((preg_match(AdultContent::IMAGE_SET, $name) || preg_match('/\b(?:photos?|images?|pics?|collection|pack)\b/i', $name))
            && ! preg_match(AdultContent::VIDEO_MARKERS, $name)
            && ! preg_match(AdultContent::COUNTED_PACK, $name)) {
            return null;
        }

        return $this->matched(Category::XXX_ONLYFANS, 0.95, 'onlyfans');
    }

    /** Called only after adult identity has been established independently of the headset. */
    protected function checkVR(string $name): ?CategorizationResult
    {
        if (preg_match('/\b(?:'.AdultContent::VR_SITES.')\b/i', $name)) {
            return $this->matched(Category::XXX_VR, 0.95, 'vr_site');
        }

        if (preg_match(self::GENERIC_VR_SITE, $name)) {
            return $this->matched(Category::XXX_VR, 0.9, 'vr_site_generic');
        }

        if (preg_match('/\b(?:XXX)?VR(?:180|360)\b/i', $name)) {
            return $this->matched(Category::XXX_VR, 0.9, 'vr_180_360');
        }

        if (preg_match(AdultContent::VR_DEVICE, $name)) {
            return $this->matched(Category::XXX_VR, 0.9, 'vr_device');
        }

        if (preg_match(AdultContent::VR_BRAND, $name) || preg_match(AdultContent::VR_MARKER, $name)) {
            return $this->matched(Category::XXX_VR, 0.9, 'vr');
        }

        return null;
    }

    /**
     * JAV needs positive identification: a JAV studio, an FC2-PPV id, a known label code, or an explicit JAV token.
     * In an adult group a product code opening the name is enough, whatever its label.
     */
    protected function checkJav(ReleaseContext $context): ?CategorizationResult
    {
        $name = str_replace('_', ' ', $context->releaseName);

        if (preg_match('/\b(?:'.self::JAV_STUDIOS.')\b/i', $name)) {
            return $this->matched(Category::XXX_JAV, 0.95, 'jav_studio');
        }

        if (preg_match('/\bFC2[._ -]?PPV[._ -]?\d{5,8}\b/i', $name)) {
            return $this->matched(Category::XXX_JAV, 0.95, 'jav_fc2');
        }

        if ($code = self::productCode($context)) {
            return $code;
        }

        if (preg_match('/\bJAV\b/i', $name)) {
            return $this->matched(Category::XXX_JAV, 0.9, 'jav');
        }

        return null;
    }

    /** Shared with the early hash check so its heuristics cannot hide a recognized product code. */
    public static function productCode(ReleaseContext $context): ?CategorizationResult
    {
        $name = str_replace('_', ' ', $context->releaseName);
        if (preg_match('/\b(?:'.self::JAV_LABELS.')-(?!(?:19|20)\d{2}\b)\d{3,5}\b/i', $name) || preg_match(self::JAV_LABEL_AT_START, $name)) {
            return new CategorizationResult(Category::XXX_JAV, 0.95, 'jav_code');
        }

        // Compact codes and short serials need both an adult group and a separate video height.
        if ($context->isAdultGroup() && ! preg_match(self::SCENE_DATE, $name)
            && (preg_match(self::JAV_CODE_AT_START, $name)
                || (preg_match('/^(?!(?:cam|vid|img|dsc|clip|video|part|vol|disc|file)(?:\d|[ .-]))[a-z]{3,5}(?:\d{3}|[ .-]\d{2})[ .-]\d{3,4}[pi]$/i', $name)
                    && AdultContent::videoCategory($name) !== null))) {
            return new CategorizationResult(Category::XXX_JAV, 0.9, 'jav_code_adult_group');
        }

        return null;
    }

    protected function checkImageset(string $name): ?CategorizationResult
    {
        if (preg_match(AdultContent::VIDEO_MARKERS, $name)) {
            return null;
        }

        if (preg_match(AdultContent::IMAGE_SET, $name)
            || (preg_match('/\b(?:Pics|Photos|Images)\b/i', $name) && AdultContent::videoCategory($name) === null)) {
            return $this->matched(Category::XXX_IMAGESET, 0.9, 'imageset');
        }

        return null;
    }

    /**
     * Full DVD images or structures. DVDRip is a re-encode, so it counts as SD video.
     */
    protected function checkDVD(string $name): ?CategorizationResult
    {
        if (preg_match('/\bDVD-?R(?:[._ -]|$)|\bDVD[59]\b|\bVIDEO[._ -]TS\b|\bDVD[._ -]?ISO\b|\bDVD\b.*\b(?:ISO|IMG|NTSC|PAL)\b|\bFull[._ -]DVD\b/i', $name)) {
            return $this->matched(Category::XXX_DVD, 0.85, 'dvd');
        }

        return null;
    }

    /**
     * Video collections.
     */
    protected function checkPack(string $name): ?CategorizationResult
    {
        if (preg_match('/[._ -]PACK(?:[._ -]|$)|\bMega[._ -]?Pack\b|\bSite[._ -]?Rip\b|^(?:Complete|Collection|Anthology)\b|\b\d+[._ -]?(?:clips|videos|scenes)\b/i', $name)) {
            return $this->matched(Category::XXX_PACK, 0.85, 'pack');
        }

        return null;
    }

    /**
     * Sort video by resolution: UHD at 2160p or above, HD from 720p, SD below that.
     * When several resolutions are present the highest one wins.
     */
    protected function checkResolution(string $name, string $poster): ?CategorizationResult
    {
        $category = AdultContent::videoCategory($name);
        if ($category !== null) {
            $reason = match ($category) {
                Category::XXX_UHD => 'uhd',
                Category::XXX_HD => 'hd',
                default => 'sd',
            };

            return $this->matched($category, 0.9, $reason);
        }

        // A bare HD token is weaker than an explicit resolution. Passion-HD is a studio name, not a resolution.
        if (preg_match('/\bHD\b/i', (string) preg_replace('/Passion[._ -]?HD/i', '', $name))) {
            return $this->matched(Category::XXX_HD, 0.8, 'hd_token');
        }

        if (preg_match('/\bSD\b/i', $name)) {
            return $this->matched(Category::XXX_SD, 0.9, 'sd');
        }

        if (preg_match('/\b(?:XviD|DivX|(?:DVD|BD|BR)Rip|WMV)\b|\.wmv$|SDX264XXX|XXX\.HR\.|iPT\sTeam|KLEENEX|SDPORN/i', $name) ||
            preg_match('/anon@y[.]com|@md-hobbys[.]com|oz@lot[.]com/i', $poster)) {
            return $this->matched(Category::XXX_SD, 0.85, 'sd_legacy');
        }

        return null;
    }
}
