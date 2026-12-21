<?php
/*
 * The search boxes' search (App\Lib\SmartSearch): word order, English / French / Pidgin,
 * plurals, accents, one typo, best match first. Reads nothing from the database.
 * Run from anywhere: php tests/Search/smart_search_test.php
 */
putenv('CACHE_DRIVER=array');
putenv('CACHE_STORE=array');
$_ENV['CACHE_DRIVER'] = $_SERVER['CACHE_DRIVER'] = 'array';
$_ENV['CACHE_STORE'] = $_SERVER['CACHE_STORE'] = 'array';
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'array']);

use App\Lib\SmartSearch;

$pass = 0;
$fail = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . (!$ok && $detail !== null ? '  [' . json_encode($detail) . ']' : '') . "\n";
}

// What the shops hold (like production's Market and Food & Shops).
$titles = [
    "Men's sneakers, white and red", "Ladies' handbag, brown leather", 'Knotless braids at home', 'Phone screen repair, all brands',
    'Wax print fabric, 6 yards', 'Toghu shirt, hand embroidered', 'Books', 'Jollof rice', 'Rice, 5 kg', 'Poulet DG', 'Grilled chicken',
    'Bar soap', 'Vegetable oil, 1 L', 'Powdered milk, 400 g', 'Sugar, 1 kg', 'Bread, loaf', 'Baby diapers, pack', 'Instant coffee, 50 g',
    'Toilet paper, 4 rolls', 'Paracetamol 500 mg', 'Tomato paste, tin', 'Eru and fufu', 'Beans and puff-puff', 'Washing powder, 1 kg', 'Painkillers', 'Kaba dress, Ankara', 'Smart watch',
];
$texts = fn() => $titles;
$find = function (string $q) use ($titles, $texts): array {
    $s = SmartSearch::parse($q, 'test', $texts);
    return $s->rank($titles, fn($t) => [$t => 3])->values()->all();
};
$first = fn(string $q) => $find($q)[0] ?? null;

echo "-- words, plurals, accents\n";
check('"red sneakers" finds "white and red" sneakers (any order)', $first('red sneakers') === "Men's sneakers, white and red", $find('red sneakers'));
check('"phone repair" finds "Phone screen repair"', $first('phone repair') === 'Phone screen repair, all brands');
check('"repair phone" too', $first('repair phone') === 'Phone screen repair, all brands');
check('"hand bag" finds the handbag', $first('hand bag') === "Ladies' handbag, brown leather", $find('hand bag'));
check('"SNEAKER" (case, singular)', $first('SNEAKER') === "Men's sneakers, white and red");
check('"dresses" finds a dress', $first('dresses') === 'Kaba dress, Ankara', $find('dresses'));
check('"watches" finds a watch', $first('watches') === 'Smart watch', $find('watches'));
check('"robes" finds a dress', $first('robes') === 'Kaba dress, Ankara', $find('robes'));
check('"braid" finds braids', $first('braid') === 'Knotless braids at home');
check('"Poulet DG" with an accent typed ("poulèt")', $first('poulèt') === 'Poulet DG', $find('poulèt'));

echo "-- typos\n";
check('"sneekers"', $first('sneekers') === "Men's sneakers, white and red", $find('sneekers'));
check('"jolof" (word list)', $first('jolof') === 'Jollof rice', $find('jolof'));
check('"jollof rcie" (swap)', $first('jollof rcie') === 'Jollof rice', $find('jollof rcie'));
check('"chiken"', $first('chiken') === 'Grilled chicken', $find('chiken'));
check('"diapres"', $first('diapres') === 'Baby diapers, pack', $find('diapres'));
check('a 3-letter word is not "fixed" into something else ("bus" finds nothing)', $find('bus') === [], $find('bus'));

echo "-- French, Pidgin\n";
foreach (['savon' => 'Bar soap', 'huile' => 'Vegetable oil, 1 L', 'lait' => 'Powdered milk, 400 g', 'sucre' => 'Sugar, 1 kg',
             'pain' => 'Bread, loaf', 'café' => 'Instant coffee, 50 g', 'couches' => 'Baby diapers, pack', 'riz' => 'Rice, 5 kg',
             'chaussures' => "Men's sneakers, white and red", 'sac à main' => "Ladies' handbag, brown leather", 'pagne' => 'Wax print fabric, 6 yards',
             'tresses' => 'Knotless braids at home', 'réparation téléphone' => 'Phone screen repair, all brands', 'poulet braisé' => 'Grilled chicken',
             'nappies' => 'Baby diapers, pack', 'beignets' => 'Beans and puff-puff', 'lessive' => 'Washing powder, 1 kg'] as $q => $want) {
    check("\"$q\" finds \"$want\"", in_array($want, array_slice($find($q), 0, 2), true), $find($q));
}
check('"chaussures homme" finds the men\'s sneakers', $first('chaussures homme') === "Men's sneakers, white and red", $find('chaussures homme'));
check('"homme" is not fixed into "pomme"', !in_array('pomme', SmartSearch::parse('homme', 'test', $texts)->forms(), true), SmartSearch::parse('homme', 'test', $texts)->forms());
check('"sac femme" finds the ladies\' handbag', $first('sac femme') === "Ladies' handbag, brown leather", $find('sac femme'));
check('"riz" puts rice products first, not "Poulet DG"', in_array($first('riz'), ['Rice, 5 kg', 'Jollof rice'], true), $find('riz'));
check('"pain" ranks bread above "Painkillers"', $first('pain') === 'Bread, loaf', $find('pain'));

check('"huile" does not find toilet paper ("oil" inside "toilet")', !in_array('Toilet paper, 4 rolls', $find('huile'), true), $find('huile'));
check('"hair" finds the braids', in_array('Knotless braids at home', $find('hair'), true), $find('hair'));
$desc = SmartSearch::parse('bread', 'test', $texts);
check('a translation does not count in a description ("bread" vs "for pain")', $desc->match(['Paracetamol' => 3, 'for pain and fever' => 1])['found'] === 0);
check('but the word itself does ("pain" in a description)', SmartSearch::parse('pain')->match(['Paracetamol' => 3, 'for pain and fever' => 1])['found'] === 1);

check('exact: a shop called "... & Shoes" is not what "sneakers" means', SmartSearch::parse('sneakers', 'test', $texts)->match(["Mbah's Fabrics & Shoes" => 3], true)['found'] === 0);
check('exact: "mbah fabrics" is that shop', SmartSearch::parse('mbah fabrics')->match(["Mbah's Fabrics & Shoes" => 3], true)['found'] === 2);

echo "-- ranking and fallbacks\n";
$r = $find('rice');
check('"rice": both rice products, the whole word first', count($r) === 2, $r);
check('"jollof rice": Jollof rice before plain rice', $find('jollof rice')[0] === 'Jollof rice' && count($find('jollof rice')) === 1, $find('jollof rice'));
check('"red handbag" (no item has both): still shows the handbag', in_array("Ladies' handbag, brown leather", $find('red handbag'), true), $find('red handbag'));
check('little words alone are searched ("the")', SmartSearch::parse('the')->words() === ['the']);
check('"I want to buy sneakers" drops the little words', SmartSearch::parse('I want to buy sneakers')->words() === ['sneaker']);
check('nothing typed: empty', SmartSearch::parse('  ')->isEmpty());
check('ties keep the source order (nearest / newest)', $find('kg') === ['Rice, 5 kg', 'Sugar, 1 kg', 'Washing powder, 1 kg'], $find('kg'));
check('"%" and "_" are searched as text, not as wildcards', !in_array('%', SmartSearch::parse('100%')->forms(), true));

echo "-- the database part\n";
$sql = SmartSearch::parse('savon', 'test', $texts)->constrain(\Modules\MarketManagement\Entities\MarketItem::query(), ['title'], ['shop' => ['name']]);
$bind = $sql->getBindings();
check('the database looks for "savon" and "soap"', in_array('%savon%', $bind, true) && in_array('%soap%', $bind, true), $bind);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
