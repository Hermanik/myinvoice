<?php

declare(strict_types=1);

namespace MyInvoice\Service\Databox;

/**
 * Data boxes of the Czech tax offices, keyed by the EPO "c_ufo" code that the application already stores
 * (supplier.financial_office_code, the c_ufo attribute of every archived EPO XML).
 *
 * Sources (verified 2026-11-03):
 *  - c_ufo -> office: the official EPO codebook "ufo" (Territorial financial bodies),
 *    https://adisspr.mfcr.cz/mepo/pub/api/ciselniky/soubor/ufo (columns c_ufo|nazu_ufo|...|k_ufo_vema), description at
 *    https://mojedane.gov.cz/pmd/dokumentace/ciselniky/ukazka/ufo
 *  - office -> data box ID: the contact page of the Financni sprava (field "ID datove schranky" of each office),
 *    https://financnisprava.gov.cz/cs/kontakty  (e.g. https://financnisprava.gov.cz/cs/financni-sprava/kontakty/4000-specializovany-financni-urad);
 *    the office number ("Cislo uradu", k_ufo_vema) is the key of that page. The Specializovany financni urad also
 *    publishes it in its information duty https://financnisprava.gov.cz/assets/PAW/Document/BoardFiles/252627_10624954_20250923145746.pdf
 *  - The application files to the box of the office (urad). Its territorial workplaces (uzemni pracoviste) are part of
 *    the office and keep boxes of their own, which they send their decisions and calls from. The 77 workplaces closed
 *    on 2023-07-01 lost their boxes, https://financnisprava.gov.cz/cs/financni-sprava/novinky/novinky-2023/datove-schranky-zrusenych-fu;
 *    the remaining ones are listed on the page of their office, e.g.
 *    https://financnisprava.gov.cz/cs/financni-sprava/financni-sprava-cr/organizacni-struktura/organy-financni-spravy/financni-urady/3200-financni-urad-pro-moravskoslezsky-kraj
 *    -> https://financnisprava.gov.cz/cs/financni-sprava/financni-sprava-cr/organizacni-struktura/organy-financni-spravy/uzemni-pracoviste/3216-uzemni-pracoviste-v-opave
 *    (98 workplaces, verified 2026-12-14).
 *
 * Every ID passes the official Luhn mod 32 check ({@see DataboxId::isValid()}); a unit test guards that.
 * Refreshing: read the "ID datove schranky" of the office or workplace on the pages above and update the tables.
 */
final class TaxOfficeCodebook
{
    /** @var array<string, array{name:string, box_id:string, office_number:string}> */
    private const OFFICES = [
        '451' => ['name' => 'Finanční úřad pro hlavní město Prahu', 'box_id' => '7nyn2d9', 'office_number' => '2000'],
        '452' => ['name' => 'Finanční úřad pro Středočeský kraj', 'box_id' => '6sxny3p', 'office_number' => '2100'],
        '453' => ['name' => 'Finanční úřad pro Jihočeský kraj', 'box_id' => 'scdnz6b', 'office_number' => '2200'],
        '454' => ['name' => 'Finanční úřad pro Plzeňský kraj', 'box_id' => 'gf9n2e3', 'office_number' => '2300'],
        '455' => ['name' => 'Finanční úřad pro Karlovarský kraj', 'box_id' => 'q9in2ev', 'office_number' => '2400'],
        '456' => ['name' => 'Finanční úřad pro Ústecký kraj', 'box_id' => 'qjfn2bj', 'office_number' => '2500'],
        '457' => ['name' => 'Finanční úřad pro Liberecký kraj', 'box_id' => 'zcqn2bf', 'office_number' => '2600'],
        '458' => ['name' => 'Finanční úřad pro Královéhradecký kraj', 'box_id' => 'fj8ny4i', 'office_number' => '2700'],
        '459' => ['name' => 'Finanční úřad pro Pardubický kraj', 'box_id' => '95zn2bb', 'office_number' => '2800'],
        '460' => ['name' => 'Finanční úřad pro Kraj Vysočina', 'box_id' => 'tqjn2cy', 'office_number' => '2900'],
        '461' => ['name' => 'Finanční úřad pro Jihomoravský kraj', 'box_id' => 'qdhny4c', 'office_number' => '3000'],
        '462' => ['name' => 'Finanční úřad pro Olomoucký kraj', 'box_id' => '25nnz67', 'office_number' => '3100'],
        '463' => ['name' => 'Finanční úřad pro Moravskoslezský kraj', 'box_id' => '4hun2cu', 'office_number' => '3200'],
        '464' => ['name' => 'Finanční úřad pro Zlínský kraj', 'box_id' => 'n69nz5y', 'office_number' => '3300'],
        '13' => ['name' => 'Specializovaný finanční úřad', 'box_id' => '7cs8cge', 'office_number' => '4000'],
    ];

    /** Bodies of the tax administration that are not a filing target but send mail (senders only). */
    private const OTHER_SENDERS = [
        '0' => ['name' => 'Generální finanční ředitelství', 'box_id' => 'p9iwj4f', 'office_number' => '7000'],
    ];

    /**
     * Territorial workplaces of the regional offices, keyed by their office number, whose first two digits are the
     * number of the office they belong to: [name, box ID]. They send mail from these boxes; a filing goes to the box
     * of the office.
     */
    private const TERRITORIAL_WORKPLACES = [
        '2001' => ['Územní pracoviště pro Prahu 1', '2p2n5ad'],
        '2002' => ['Územní pracoviště pro Prahu 2', 'qijn44u'],
        '2003' => ['Územní pracoviště pro Prahu 3', '945n44k'],
        '2004' => ['Územní pracoviště pro Prahu 4', 'ty2n5jf'],
        '2005' => ['Územní pracoviště pro Prahu 5', 'jkhn48p'],
        '2006' => ['Územní pracoviště pro Prahu 6', 'qk4n645'],
        '2007' => ['Územní pracoviště pro Prahu 7', 'hh8n4xs'],
        '2008' => ['Územní pracoviště pro Prahu 8', 'bhbn5b5'],
        '2009' => ['Územní pracoviště pro Prahu 9', 'z4gn679'],
        '2010' => ['Územní pracoviště pro Prahu 10', 'jvun5nv'],
        '2011' => ['Územní pracoviště pro Prahu - Jižní Město', 'zbun44q'],
        '2012' => ['Územní pracoviště v Praze - Modřanech', 'sbhn4xk'],
        '2101' => ['Územní pracoviště Praha – východ', '4sbn5j9'],
        '2102' => ['Územní pracoviště Praha – západ', '24sn4xg'],
        '2103' => ['Územní pracoviště v Benešově', 'djkn5k4'],
        '2104' => ['Územní pracoviště v Berouně', 'bv3n4ya'],
        '2110' => ['Územní pracoviště v Kladně', 'w56n5ku'],
        '2111' => ['Územní pracoviště v Kolíně', 'un5n5ns'],
        '2113' => ['Územní pracoviště v Kutné Hoře', 'iwen45c'],
        '2114' => ['Územní pracoviště v Mělníce', 'k92n5uh'],
        '2115' => ['Územní pracoviště v Mladé Boleslavi', 'tppn459'],
        '2118' => ['Územní pracoviště v Nymburku', 'c6un5xx'],
        '2120' => ['Územní pracoviště v Příbrami', 'v3bn5ub'],
        '2121' => ['Územní pracoviště v Rakovníku', '6ukn5u7'],
        '2122' => ['Územní pracoviště v Říčanech', 'fmvn5v2'],
        '2201' => ['Územní pracoviště v Českých Budějovicích', 'mx5n5xt'],
        '2203' => ['Územní pracoviště v Českém Krumlově', 'n2yn5pa'],
        '2205' => ['Územní pracoviště v Jindřichově Hradci', 'vc8n5r4'],
        '2208' => ['Územní pracoviště v Písku', 'wren5xn'],
        '2209' => ['Územní pracoviště v Prachaticích', '56hn5rw'],
        '2211' => ['Územní pracoviště ve Strakonicích', '8min5pz'],
        '2212' => ['Územní pracoviště v Táboře', 'j67n543'],
        '2301' => ['Územní pracoviště v Plzni', 'hetn5qt'],
        '2302' => ['Územní pracoviště Plzeň - sever', 'r74n5qp'],
        '2303' => ['Územní pracoviště Plzeň - jih', 'yicn5se'],
        '2305' => ['Územní pracoviště v Domažlicích', '2zdn5qh'],
        '2308' => ['Územní pracoviště v Klatovech', '43nn5zf'],
        '2312' => ['Územní pracoviště v Rokycanech', 'ei2n55k'],
        '2313' => ['Územní pracoviště v Tachově', '3gnn7dw'],
        '2401' => ['Územní pracoviště v Karlových Varech', 'sv7n5ty'],
        '2403' => ['Územní pracoviště v Chebu', 'b3zn57h'],
        '2407' => ['Územní pracoviště v Sokolově', 'i4cn6cj'],
        '2501' => ['Územní pracoviště v Ústí nad Labem', 'gbyn5yc'],
        '2503' => ['Územní pracoviště v Děčíně', 'q49n5y8'],
        '2504' => ['Územní pracoviště v Chomutově', 'tvmn6cf'],
        '2507' => ['Územní pracoviště v Litoměřicích', 'vnjn578'],
        '2509' => ['Územní pracoviště v Lounech', '6fun574'],
        '2510' => ['Územní pracoviště v Mostě', '8wvn556'],
        '2514' => ['Územní pracoviště v Teplicích', 'df7n6d6'],
        '2601' => ['Územní pracoviště v Liberci', 'shfn56t'],
        '2602' => ['Územní pracoviště v České Lípě', 'ay6n6f3'],
        '2604' => ['Územní pracoviště v Jablonci nad Nisou', 'mjdn6an'],
        '2607' => ['Územní pracoviště v Semilech', 'nm8n526'],
        '2701' => ['Územní pracoviště v Hradci Králové', 'wxcn66u'],
        '2707' => ['Územní pracoviště v Jičíně', 'fw8n6b8'],
        '2709' => ['Územní pracoviště v Náchodě', '78sn52u'],
        '2712' => ['Územní pracoviště v Rychnově nad Kněžnou', '5czn6fn'],
        '2713' => ['Územní pracoviště v Trutnově', 'd6an6ge'],
        '2801' => ['Územní pracoviště v Pardubicích', 'gmbn6eh'],
        '2804' => ['Územní pracoviště v Chrudimi', '9kyn58h'],
        '2808' => ['Územní pracoviště ve Svitavách', 'aptn5zv'],
        '2809' => ['Územní pracoviště v Ústí nad Orlicí', '2vyn6hj'],
        '2811' => ['Územní pracoviště v Žamberku', 'bn9n6ie'],
        '2901' => ['Územní pracoviště v Jihlavě', 'nxjn6ga'],
        '2903' => ['Územní pracoviště v Havlíčkově Brodě', 'u9tn6i4'],
        '2910' => ['Územní pracoviště v Pelhřimově', '396n6p8'],
        '2912' => ['Územní pracoviště v Třebíči', '3j3n6kw'],
        '2913' => ['Územní pracoviště ve Velkém Meziříčí', 'yqan6zm'],
        '2914' => ['Územní pracoviště ve Žďáru nad Sázavou', 'zhsn6bx'],
        '3001' => ['Územní pracoviště Brno I', 'r4pn6hp'],
        '3002' => ['Územní pracoviště Brno II', 'cdcn6mn'],
        '3003' => ['Územní pracoviště Brno III', 'pmnn6jm'],
        '3004' => ['Územní pracoviště Brno IV', 'yexn6jh'],
        '3005' => ['Územní pracoviště Brno-venkov', 'k6mn6mi'],
        '3006' => ['Územní pracoviště v Blansku', 'zedn64x'],
        '3008' => ['Územní pracoviště v Břeclavi', '7qmn66r'],
        '3010' => ['Územní pracoviště v Hodoníně', 'aa3n6cr'],
        '3013' => ['Územní pracoviště v Kyjově', 'jdpn6sr'],
        '3019' => ['Územní pracoviště ve Vyškově', 'ybin7ch'],
        '3020' => ['Územní pracoviště ve Znojmě', 'ij7n7gi'],
        '3101' => ['Územní pracoviště v Olomouci', '2g8n6uf'],
        '3103' => ['Územní pracoviště v Jeseníku', 'hzhn6k5'],
        '3106' => ['Územní pracoviště v Prostějově', 'wmzn6qr'],
        '3107' => ['Územní pracoviště v Přerově', 'bahn6v7'],
        '3109' => ['Územní pracoviště v Šumperku', '6q7n6mb'],
        '3201' => ['Územní pracoviště Ostrava I', 'qbrn6nx'],
        '3202' => ['Územní pracoviště Ostrava II', 'sd2n6xv'],
        '3203' => ['Územní pracoviště Ostrava III', 'f8jn6rd'],
        '3205' => ['Územní pracoviště v Bruntále', 'drin6ta'],
        '3207' => ['Územní pracoviště ve Frýdku-Místku', 'qzun6r9'],
        '3212' => ['Územní pracoviště v Karviné', 'mfyn63q'],
        '3215' => ['Územní pracoviště v Novém Jičíně', 'zs5n6r5'],
        '3216' => ['Územní pracoviště v Opavě', 'uu3n6vx'],
        '3301' => ['Územní pracoviště ve Zlíně', '97nn64t'],
        '3304' => ['Územní pracoviště v Kroměříži', '62in63e'],
        '3309' => ['Územní pracoviště v Uherském Hradišti', '75dn6tu'],
        '3310' => ['Územní pracoviště ve Valašském Meziříčí', 'n8wn6wg'],
        '3312' => ['Územní pracoviště ve Vsetíně', '4jhn65c'],
    ];

    /** @return array{name:string, box_id:string, office_number:string}|null */
    public static function forUfo(?string $cUfo): ?array
    {
        $key = ltrim(trim((string) $cUfo), '0');
        return self::OFFICES[$key] ?? null;
    }

    /** True for any box ID that belongs to the tax administration (offices and their territorial workplaces, the GFR). */
    public static function isTaxOfficeBox(?string $dbId): bool
    {
        return self::nameForBox($dbId) !== null;
    }

    public static function nameForBox(?string $dbId): ?string
    {
        if ($dbId === null || $dbId === '') {
            return null;
        }
        $dbId = DataboxId::normalize($dbId);
        foreach (self::OFFICES + self::OTHER_SENDERS as $office) {
            if ($office['box_id'] === $dbId) {
                return $office['name'];
            }
        }
        foreach (self::TERRITORIAL_WORKPLACES as $number => [$name, $boxId]) {
            if ($boxId === $dbId) {
                return self::workplaceName($number, $name);
            }
        }
        return null;
    }

    /** @return array<int, array{name:string, box_id:string}> territorial workplaces by office number */
    public static function territorialWorkplaces(): array
    {
        $out = [];
        foreach (self::TERRITORIAL_WORKPLACES as $number => [$name, $boxId]) {
            $out[$number] = ['name' => self::workplaceName($number, $name), 'box_id' => $boxId];
        }
        return $out;
    }

    /** The way the box register names a workplace: "Územní pracoviště v Opavě (Finanční úřad pro Moravskoslezský kraj)". */
    private static function workplaceName(int $number, string $name): string
    {
        $office = array_column(self::OFFICES, 'name', 'office_number')[intdiv($number, 100) * 100];
        return "{$name} ({$office})";
    }

    /** @return array<string, array{name:string, box_id:string, office_number:string}> keyed by c_ufo */
    public static function all(): array
    {
        return self::OFFICES;
    }
}
