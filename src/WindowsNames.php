<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * When two names may be the same Windows account. Active Directory compares them without case, accents, kana type or width
 * (MS-ADTS), and leaves out the characters its tables do not have: "álice", "ａlice" or "ali" + a soft hyphen + "ce" sign in as
 * alice. Before, each was another MuDeskClient user: one disabled here (or with hours, or a second step) came back in as a
 * new user by adding an accent, and each way of writing a name had its own five tries.
 *
 * alike() gives the same for all the ways to write a name that Windows takes as one, and null for a name with a character
 * outside the alphabets below, whose equals are not known here (such a name is not made a user). The tables come from Windows'
 * own comparison (LCMapStringEx with those flags, every character below against the others). A few letters it tells apart
 * are alike here (ŋ and n), and the accounts of a computer of its own (no domain) are told apart by their accents: so two names
 * alike are never taken as the same user, only kept from being two.
 */
final class WindowsNames
{
    /** Upper case and its lower case, one by one (ASCII apart). */
    private const UPPER = [
        'ÀÁÂÃÄÅÆÇÈÉÊËÌÍÎÏÐÑÒÓÔÕÖØÙÚÛÜÝÞĀĂĄĆĈĊČĎĐĒĔĖĘĚĜĞĠĢĤĦĨĪĬĮĲĴĶĹĻĽĿŁŃŅŇŊŌŎŐŒŔŖŘŚŜŞŠŢŤŦ' =>
        'àáâãäåæçèéêëìíîïðñòóôõöøùúûüýþāăąćĉċčďđēĕėęěĝğġģĥħĩīĭįĳĵķĺļľŀłńņňŋōŏőœŕŗřśŝşšţťŧ',
        'ŨŪŬŮŰŲŴŶŸŹŻŽƠƯȘȚẠẢẤẦẨẪẬẮẰẲẴẶẸẺẼẾỀỂỄỆỈỊỌỎỐỒỔỖỘỚỜỞỠỢỤỦỨỪỬỮỰỲỴỶỸΆΈΉΊΌΎΏΑΒΓΔΕΖΗΘΙΚΛΜ' =>
        'ũūŭůűųŵŷÿźżžơưșțạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹάέήίόύώαβγδεζηθικλμ',
        'ΝΞΟΠΡΣΤΥΦΧΨΩΪΫЀЁЂЃЄЅІЇЈЉЊЋЌЍЎЏАБВГДЕЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯҐҊҌҎҒҔҖҘҚҜҞҠҢҤҦҨҪҬ' =>
        'νξοπρστυφχψωϊϋѐёђѓєѕіїјљњћќѝўџабвгдежзийклмнопрстуфхцчшщъыьэюяґҋҍҏғҕҗҙқҝҟҡңҥҧҩҫҭ',
        'ҮҰҲҴҶҸҺҼҾӀӁӃӅӇӉӋӍӐӒӔӖӘӚӜӞӠӢӤӦӨӪӬӮӰӲӴӶӸƏԱԲԳԴԵԶԷԸԹԺԻԼԽԾԿՀՁՂՃՄՅՆՇՈՉՊՋՌՍՎՏՐՑՒՓՔՕՖ' =>
        'үұҳҵҷҹһҽҿӏӂӄӆӈӊӌӎӑӓӕӗәӛӝӟӡӣӥӧөӫӭӯӱӳӵӷӹəաբգդեզէըթժիլխծկհձղճմյնշոչպջռսվտրցւփքօֆ',
    ];

    /** The letter (or letters) each one is taken as. */
    private const SAME = [
        'a' => 'ÀÁÂÃÄÅàáâãäåĀāĂăĄąẠạẢảẤấẦầẨẩẪẫẬậẮắẰằẲẳẴẵẶặ',
        'ae' => 'Ææ',
        'c' => 'ÇçĆćĈĉĊċČč',
        'd' => 'ÐðĎďĐđ',
        'e' => 'ÈÉÊËèéêëĒēĔĕĖėĘęĚěẸẹẺẻẼẽẾếỀềỂểỄễỆệƏə',
        'g' => 'ĜĝĞğĠġĢģ',
        'h' => 'ĤĥĦħ',
        'i' => 'ÌÍÎÏìíîïĨĩĪīĬĭĮįİıỈỉỊị',
        'ij' => 'Ĳĳ',
        'j' => 'Ĵĵ',
        'k' => 'Ķķĸ',
        'l' => 'ĹĺĻļĽľĿŀŁł',
        'n' => 'ÑñŃńŅņŇňŊŋ',
        'o' => 'ÒÓÔÕÖØòóôõöøŌōŎŏŐőƠơỌọỎỏỐốỒồỔổỖỗỘộỚớỜờỞởỠỡỢợ',
        'oe' => 'Œœ',
        'r' => 'ŔŕŖŗŘř',
        's' => 'ŚśŜŝŞşŠšſȘș',
        'ss' => 'ß',
        't' => 'ŢţŤťŦŧȚț',
        'th' => 'Þþ',
        'u' => 'ÙÚÛÜùúûüŨũŪūŬŭŮůŰűŲųƯưỤụỦủỨứỪừỬửỮữỰự',
        'w' => 'Ŵŵ',
        'y' => 'ÝýÿŶŷŸỲỳỴỵỶỷỸỹ',
        'z' => 'ŹźŻżŽž',
        'α' => 'ΆΑά',
        'β' => 'Β',
        'γ' => 'Γ',
        'δ' => 'Δ',
        'ε' => 'ΈΕέ',
        'ζ' => 'Ζ',
        'η' => 'ΉΗή',
        'θ' => 'Θ',
        'ι' => 'ΊΐΙΪίϊ',
        'κ' => 'Κ',
        'λ' => 'Λ',
        'μ' => 'Μ',
        'ν' => 'Ν',
        'ξ' => 'Ξ',
        'ο' => 'ΌΟό',
        'π' => 'Π',
        'ρ' => 'Ρ',
        'σ' => 'Σς',
        'τ' => 'Τ',
        'υ' => 'ΎΥΫΰϋύ',
        'φ' => 'Φ',
        'χ' => 'Χ',
        'ψ' => 'Ψ',
        'ω' => 'ΏΩώ',
        'а' => 'АӐӑӒӓ',
        'б' => 'Б',
        'в' => 'В',
        'г' => 'ЃГѓҐґҒғ',
        'д' => 'Д',
        'е' => 'ЀЁЕѐёӖӗ',
        'ж' => 'ЖӁӂӜӝ',
        'з' => 'ЗҘҙӞӟ',
        'и' => 'ЍИЙйѝӢӣӤӥ',
        'к' => 'ЌКќҜҝҞҟҠҡӃӄ',
        'л' => 'Л',
        'м' => 'М',
        'н' => 'Н',
        'о' => 'ОӦӧ',
        'п' => 'ПҦҧ',
        'р' => 'Р',
        'с' => 'СҪҫ',
        'т' => 'Т',
        'у' => 'ЎУўӮӯӰӱӲӳ',
        'ф' => 'Ф',
        'х' => 'Х',
        'ц' => 'ЦҴҵ',
        'ч' => 'ЧҶҷҸҹӴӵ',
        'ш' => 'Ш',
        'щ' => 'Щ',
        'ъ' => 'Ъ',
        'ы' => 'ЫӸӹ',
        'ь' => 'Ь',
        'э' => 'ЭӬӭ',
        'ю' => 'Ю',
        'я' => 'Я',
        'ђ' => 'Ђ',
        'є' => 'Є',
        'ѕ' => 'Ѕ',
        'і' => 'ІЇї',
        'ј' => 'Ј',
        'љ' => 'Љ',
        'њ' => 'Њ',
        'ћ' => 'Ћ',
        'џ' => 'Џ',
        'ҋ' => 'Ҋ',
        'ҍ' => 'Ҍ',
        'ҏ' => 'Ҏ',
        'ҕ' => 'Ҕ',
        'җ' => 'Җ',
        'қ' => 'Қ',
        'ң' => 'Ң',
        'ҥ' => 'Ҥ',
        'ҩ' => 'ҨӨөӪӫ',
        'ҭ' => 'Ҭ',
        'ү' => 'Ү',
        'ұ' => 'Ұ',
        'ҳ' => 'Ҳ',
        'һ' => 'Һ',
        'ҽ' => 'Ҽ',
        'ҿ' => 'Ҿ',
        'ӆ' => 'Ӆ',
        'ӈ' => 'Ӈ',
        'ӊ' => 'Ӊ',
        'ӌ' => 'Ӌ',
        'ӎ' => 'Ӎ',
        'ӏ' => 'Ӏ',
        'ӕ' => 'Ӕ',
        'ә' => 'ӘӚӛ',
        'ӡ' => 'Ӡ',
        'ӷ' => 'Ӷ',
        'ա' => 'Ա',
        'բ' => 'Բ',
        'գ' => 'Գ',
        'դ' => 'Դ',
        'ե' => 'Ե',
        'զ' => 'Զ',
        'է' => 'Է',
        'ը' => 'Ը',
        'թ' => 'Թ',
        'ժ' => 'Ժ',
        'ի' => 'Ի',
        'լ' => 'Լ',
        'խ' => 'Խ',
        'ծ' => 'Ծ',
        'կ' => 'Կ',
        'հ' => 'Հ',
        'ձ' => 'Ձ',
        'ղ' => 'Ղ',
        'ճ' => 'Ճ',
        'մ' => 'Մ',
        'յ' => 'Յ',
        'ն' => 'Ն',
        'շ' => 'Շ',
        'ո' => 'Ո',
        'չ' => 'Չ',
        'պ' => 'Պ',
        'ջ' => 'Ջ',
        'ռ' => 'Ռ',
        'ս' => 'Ս',
        'վ' => 'Վ',
        'տ' => 'Տ',
        'ր' => 'Ր',
        'ց' => 'Ց',
        'ւ' => 'Ւ',
        'փ' => 'Փ',
        'ք' => 'Ք',
        'օ' => 'Օ',
        'ֆ' => 'Ֆ',
        'כ' => 'ך',
        'מ' => 'ם',
        'נ' => 'ן',
        'פ' => 'ף',
        'צ' => 'ץ',
        'ا' => 'آأإ',
        'ه' => 'ة',
        'و' => 'ؤ',
        'ي' => 'ئىی',
        'あ' => 'ぁァア',
        'い' => 'ぃィイ',
        'う' => 'ぅゔゥウヴ',
        'え' => 'ぇェエ',
        'お' => 'ぉォオ',
        'か' => 'がゕカガヵ',
        'き' => 'ぎキギ',
        'く' => 'ぐクグ',
        'け' => 'げゖケゲヶ',
        'こ' => 'ごコゴ',
        'さ' => 'ざサザ',
        'し' => 'じシジ',
        'す' => 'ずスズ',
        'せ' => 'ぜセゼ',
        'そ' => 'ぞソゾ',
        'た' => 'だタダ',
        'ち' => 'ぢチヂ',
        'つ' => 'っづッツヅ',
        'て' => 'でテデ',
        'と' => 'どトド',
        'な' => 'ナ',
        'に' => 'ニ',
        'ぬ' => 'ヌ',
        'ね' => 'ネ',
        'の' => 'ノ',
        'は' => 'ばぱハバパ',
        'ひ' => 'びぴヒビピ',
        'ふ' => 'ぶぷフブプ',
        'へ' => 'べぺヘベペ',
        'ほ' => 'ぼぽホボポ',
        'ま' => 'マ',
        'み' => 'ミ',
        'む' => 'ム',
        'め' => 'メ',
        'も' => 'モ',
        'や' => 'ゃャヤ',
        'ゆ' => 'ゅュユ',
        'よ' => 'ょョヨ',
        'ら' => 'ラ',
        'り' => 'リ',
        'る' => 'ル',
        'れ' => 'レ',
        'ろ' => 'ロ',
        'わ' => 'ゎヮワ',
        'ゐ' => 'ヰ',
        'ゑ' => 'ヱ',
        'を' => 'ヲ',
        'ん' => 'ン',
    ];

    /** The vowel the long vowel mark stands for after each letter (Windows takes "カー" as "かあ"). */
    private const LONG = ['あ' => 'あかさたなはまやらわ', 'い' => 'いきしちにひみりゐ', 'う' => 'うくすつぬふむゆる', 'え' => 'えけせてねへめれゑ',
        'お' => 'おこそとのほもよろを', 'ん' => 'ん'];

    /**
     * The letters known here, as alike() leaves them: Latin, Greek, Cyrillic, Armenian, Hebrew, Arabic and Persian, Georgian,
     * Hangul, kana and the ideographs (and their repetition mark, only after one).
     */
    private const KNOWN = '/^(?:[a-z0-9._@\-\x{3B1}-\x{3C9}\x{430}-\x{45F}\x{48B}-\x{4F9}\x{561}-\x{586}\x{5D0}-\x{5EA}\x{621}-\x{63A}\x{641}-\x{64A}\x{67E}\x{686}\x{698}'
        . '\x{6A4}\x{6A9}\x{6AF}\x{10D0}-\x{10F0}\x{3041}-\x{3093}\x{AC00}-\x{D7A3}]|[\x{3400}-\x{4DB5}\x{4E00}-\x{9FA5}]\x{3005}?)+$/Du';

    /** $name in lower case, also its letters that are not ASCII (as Windows reads a name, in a domain or not). */
    public static function lower(string $name): string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (self::UPPER as $up => $low) {
                $map += array_combine(self::letters($up), self::letters($low));
            }
        }
        return strtr(self::ascii($name), $map);
    }

    /** What every way to write $name that Windows may take as the same gives; null: not known (see above). */
    public static function alike(string $name): ?string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (self::SAME as $as => $all) {
                $map += array_fill_keys(self::letters($all), (string)$as);
            }
        }
        $name = strtr(self::ascii($name), $map);
        foreach (str_contains($name, 'ー') ? self::LONG : [] as $vowel => $after) {
            $name = (string)preg_replace_callback("/([$after])(ー+)/u", static fn(array $m): string => $m[1] . str_replace('ー', $vowel, $m[2]), $name);
        }
        return preg_match(self::KNOWN, $name) ? $name : null;
    }

    /** The user of $users whose name is $name but for its case; else null. */
    public static function exact(array $users, string $name): ?array
    {
        $name = self::lower($name);
        foreach ($users as $u) {
            if (self::lower((string)$u['username']) === $name) {
                return $u;
            }
        }
        return null;
    }

    /** A user of $users whose name Windows may take as $name (itself too); null when there is none. */
    public static function taken(array $users, string $name): ?array
    {
        $alike = self::alike($name);
        foreach ($alike === null ? [] : $users as $u) {
            if (self::alike((string)$u['username']) === $alike) {
                return $u;
            }
        }
        return null;
    }

    /** (strtolower() follows the locale before PHP 8.2, and some change bytes of UTF-8) */
    private static function ascii(string $s): string
    {
        return strtr($s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    private static function letters(string $s): array
    {
        return preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
