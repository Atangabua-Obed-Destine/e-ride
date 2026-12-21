<?php

namespace App\Lib;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * What a customer typed in a search box, understood the way people in Cameroon search:
 * any word order, English, French or Pidgin, singular or plural, with or without
 * accents, and one slip of the finger forgiven ("sneekers", "jolof").
 *
 * Use: $s = SmartSearch::parse($typed, 'market', fn() => <texts to learn words from>);
 *  - $s->constrain($query, [columns], [relation => [columns]]) narrows the database
 *    to rows holding any of the words (or their other forms);
 *  - $s->rank($rows, fn($row) => [text => weight, ...]) keeps the rows that match
 *    every word (or, if none does, at least half of them) and sorts them best first,
 *    keeping the source's own order (nearest, newest...) among equals.
 *
 * Database and PHP only: no outside call, no cost.
 */
final class SmartSearch
{
    /** How many rows the database hands over for ranking. */
    public const CANDIDATES = 500;

    /** Words that say nothing about what is wanted (en, fr, pidgin). */
    private const STOP = [
        'a', 'an', 'the', 'and', 'or', 'of', 'for', 'to', 'in', 'on', 'at', 'with', 'my', 'me', 'i', 'im', 'want', 'need', 'buy',
        'some', 'any', 'please', 'new', 'used', 'cheap', 'good', 'best', 'nice',
        'le', 'la', 'les', 'l', 'de', 'du', 'des', 'd', 'un', 'une', 'et', 'ou', 'pour', 'avec', 'au', 'aux', 'en', 'mon', 'ma',
        'mes', 'je', 'veux', 'cherche', 'acheter', 'pas', 'cher', 'bon', 'bonne', 'neuf', 'neuve', 'occasion',
        'dey', 'wey', 'na', 'abeg', 'wan', 'fit', 'fine',
    ];

    /**
     * Words for the same thing. A word of a group finds the others (a little lower
     * than itself). Written without accents and in the singular.
     */
    public const SAME = [
        // Food and groceries
        ['bread', 'pain', 'loaf', 'baguette'], ['rice', 'riz'], ['milk', 'lait'], ['sugar', 'sucre'],
        ['oil', 'huile', 'cooking oil'], ['palm oil', 'huile rouge', 'red oil'], ['salt', 'sel'], ['soap', 'savon'],
        ['washing powder', 'detergent', 'lessive', 'omo'], ['coffee', 'cafe'], ['tea', 'lipton', 'infusion'], ['water', 'eau'],
        ['juice', 'jus'], ['beer', 'biere'], ['wine', 'vin'], ['soft drink', 'soda', 'sucrerie', 'boisson', 'drink'],
        ['chicken', 'poulet', 'fowl'], ['fish', 'poisson'], ['beef', 'boeuf', 'meat', 'viande'], ['pork', 'porc'],
        ['goat', 'chevre'], ['egg', 'oeuf'], ['tomato', 'tomate'], ['onion', 'oignon'], ['pepper', 'piment', 'pima'],
        ['plantain', 'plantin', 'banane plantain'], ['banana', 'banane'], ['cocoyam', 'macabo'], ['cassava', 'manioc'],
        ['garri', 'gari', 'tapioca'], ['bean', 'haricot'], ['groundnut', 'arachide', 'peanut'], ['corn', 'maize', 'mais'],
        ['yam', 'igname'], ['potato', 'pomme de terre', 'patate'], ['flour', 'farine'], ['spaghetti', 'pasta', 'pate', 'macaroni'],
        ['noodle', 'nouille', 'indomie'], ['diaper', 'nappy', 'nappie', 'couche', 'pampers'],
        ['toilet paper', 'papier toilette', 'tissue', 'mouchoir'], ['toothpaste', 'dentifrice', 'colgate'], ['butter', 'beurre'],
        ['cheese', 'fromage'], ['yogurt', 'yaourt', 'yoghurt'], ['chocolate', 'chocolat'], ['biscuit', 'cookie'],
        ['cake', 'gateau'], ['sweet', 'candy', 'bonbon'], ['ice cream', 'glace'], ['grilled', 'braise', 'roast', 'grille'],
        ['fried', 'frit'], ['soup', 'soupe'], ['puff puff', 'beignet', 'bofrot'], ['fufu', 'foufou', 'couscous'],
        ['eru', 'okok'], ['jollof', 'jolof'], ['shawarma', 'chawarma'], ['spring roll', 'nem'],
        ['food', 'nourriture', 'chop', 'meal', 'repas', 'plat'], ['breakfast', 'petit dejeuner'], ['lunch', 'dejeuner'],
        ['dinner', 'diner', 'souper'], ['medicine', 'medicament', 'drug', 'pharmacy', 'pharmacie'],
        // Clothes and beauty
        ['shoe', 'chaussure', 'sneaker', 'basket', 'tennis'], ['sandal', 'sandale', 'slipper', 'babouche', 'tapette'],
        ['heel', 'talon', 'escarpin'], ['dress', 'robe', 'gown'], ['kaba', 'kabba', 'ngondo'], ['shirt', 'chemise'],
        ['t-shirt', 'tee shirt', 'tshirt', 'maillot'], ['trouser', 'pantalon', 'pant'], ['skirt', 'jupe'],
        ['underwear', 'sous vetement', 'boxer', 'slip'], ['bra', 'soutien gorge'],
        ['bag', 'sac', 'handbag', 'sac a main', 'backpack', 'sac a dos'], ['wallet', 'portefeuille', 'purse'],
        ['watch', 'montre'], ['necklace', 'collier', 'chain', 'chaine'], ['earring', 'boucle d oreille'],
        ['jewelry', 'jewellery', 'bijou'], ['hat', 'chapeau', 'cap', 'casquette'], ['fabric', 'tissu', 'pagne', 'wax', 'cloth'],
        ['clothe', 'clothing', 'vetement', 'habit'], ['toghu', 'atoghu'], ['suit', 'costume'], ['uniform', 'uniforme'],
        ['tailor', 'couturier', 'couturiere', 'couture', 'tailleur', 'sewing'], ['braid', 'tresse', 'natte', 'knotless', 'hair'],
        ['wig', 'perruque', 'hair'], ['weave', 'meche', 'attachment', 'hair'],
        ['hairdresser', 'coiffeur', 'coiffeuse', 'coiffure', 'barber', 'barbier', 'hair salon', 'hair'], ['hair', 'cheveu', 'cheveux'],
        ['makeup', 'maquillage'], ['perfume', 'parfum'], ['cream', 'creme', 'lotion', 'pomade', 'pommade'],
        ['nail', 'ongle', 'manicure', 'pedicure'],
        // Electronics and home
        ['phone', 'telephone', 'portable', 'smartphone', 'cellphone'], ['laptop', 'ordinateur', 'computer', 'ordi'],
        ['charger', 'chargeur'], ['earphone', 'ecouteur', 'headphone', 'headset', 'casque'],
        ['tv', 'tele', 'television', 'televiseur'], ['fridge', 'frigo', 'refrigerateur', 'freezer', 'congelateur'],
        ['speaker', 'baffle', 'enceinte'], ['generator', 'groupe electrogene', 'generateur'], ['solar', 'solaire'],
        ['battery', 'batterie', 'pile'], ['screen', 'ecran'], ['repair', 'reparation', 'reparer', 'fix', 'fixing', 'depannage'],
        ['bulb', 'ampoule'], ['iron', 'fer a repasser'], ['fan', 'ventilateur'], ['gas', 'gaz'],
        ['cooker', 'cuisiniere', 'stove', 'rechaud'], ['blender', 'mixeur'], ['bed', 'lit'], ['mattress', 'matelas', 'foam'],
        ['chair', 'chaise'], ['sofa', 'canape', 'fauteuil', 'couch'], ['cupboard', 'armoire', 'wardrobe', 'placard'],
        ['curtain', 'rideau'], ['pot', 'marmite', 'casserole'], ['plate', 'assiette'], ['bucket', 'seau'], ['broom', 'balai'],
        // Work and services
        ['driver', 'chauffeur'], ['plumber', 'plombier', 'plumbing', 'plomberie'],
        ['electrician', 'electricien', 'electricity', 'electricite'], ['mechanic', 'mecanicien', 'garage'],
        ['carpenter', 'menuisier', 'charpentier'], ['mason', 'macon', 'builder', 'construction'],
        ['painter', 'peintre', 'painting', 'peinture'],
        ['cleaner', 'cleaning', 'nettoyage', 'menage', 'menagere', 'housekeeper', 'house help'],
        ['cook', 'cuisinier', 'chef'], ['teacher', 'enseignant', 'professeur', 'tutor', 'repetiteur', 'lesson', 'cours'],
        ['nurse', 'infirmier', 'infirmiere'], ['doctor', 'docteur', 'medecin'],
        ['security', 'gardien', 'guard', 'vigile', 'watchman', 'securite'],
        ['sales', 'vendeur', 'vendeuse', 'seller', 'salesperson', 'commercial'], ['cashier', 'caissier', 'caissiere'],
        ['accountant', 'comptable', 'accounting', 'comptabilite'], ['secretary', 'secretaire', 'receptionist', 'receptionniste'],
        ['waiter', 'serveur', 'serveuse', 'waitress'], ['delivery', 'livraison', 'livreur'],
        ['photographer', 'photographe', 'photo'], ['graphic designer', 'graphiste'], ['developer', 'developpeur', 'programmer', 'programmeur'],
        ['job', 'emploi', 'travail', 'work', 'boulot', 'vacancy'], ['internship', 'stage', 'stagiaire', 'intern'],
        ['part time', 'temps partiel'], ['full time', 'temps plein'],
        // Things and places
        ['car', 'voiture', 'vehicule'], ['motorbike', 'moto', 'okada', 'bendskin'], ['house', 'maison'], ['room', 'chambre'],
        ['apartment', 'appartement', 'flat'], ['land', 'terrain', 'plot'], ['shop', 'boutique', 'store', 'magasin'],
        ['men', 'man', 'homme', 'male'], ['women', 'woman', 'femme', 'ladies', 'lady', 'female'], ['book', 'livre'], ['school', 'ecole', 'college', 'lycee'], ['toy', 'jouet'], ['baby', 'bebe'], ['child', 'kid', 'enfant'],
        ['gift', 'cadeau'], ['wedding', 'mariage'], ['birthday', 'anniversaire'], ['decoration', 'deco'],
        ['airtime', 'credit', 'recharge'],
    ];

    /** @var array<int, array{word:string, alts:array<string,float>}> */
    private array $groups = [];

    private function __construct(public readonly string $typed)
    {
    }

    /**
     * @param string $source a name for the word list learnt from the source ("market", "food"...)
     * @param callable|null $texts returns the texts (titles, tags...) the source holds, to forgive typos
     */
    public static function parse(string $typed, string $source = '', ?callable $texts = null): self
    {
        $s = new self(trim($typed));
        // Words that are one entry of the word list ("palm oil", "sac a main") stay together,
        // before the little words go.
        $all = self::joinPhrases(array_map([self::class, 'stem'], self::tokens($typed)));
        $words = array_values(array_unique(array_filter($all, fn($w) => !in_array($w, self::STOP, true))));
        // Everything was a little word ("the", "a"): search what was typed.
        if (!$words) {
            $words = array_values(array_unique($all));
        }
        $words = array_slice($words, 0, 6);
        $vocab = $texts ? self::vocabulary($source, $texts) : [];
        foreach ($words as $w) {
            $alts = [$w => 1.0];
            $fixed = [];
            // English plural in "-es": dresses -> dresse -> dress, watches -> watch (not French "couches", "tresses").
            $short = substr($w, 0, -1);
            if (strlen($w) > 4 && str_ends_with($w, 'e') && !self::sameAs($w) && $vocab && !in_array($w, $vocab, true)
                && (in_array($short, $vocab, true) || self::sameAs($short))) {
                $alts[$short] = 0.95;
                $fixed[] = $short;
            }
            if ($vocab && mb_strlen($w) >= 4 && !self::known($w, $vocab) && !array_filter($fixed, fn($f) => self::known($f, $vocab))) {
                foreach (self::nearWords($w, $vocab) as $near) {
                    $alts[$near] = 0.8;
                    $fixed[] = $near;
                }
            }
            foreach (array_merge([$w], $fixed) as $base) {
                foreach (self::sameAs($base) as $other) {
                    $alts[$other] = max($alts[$other] ?? 0, $base === $w ? 0.85 : 0.7);
                }
            }
            $s->groups[] = ['word' => $w, 'alts' => $alts];
        }
        return $s;
    }

    public function isEmpty(): bool
    {
        return !$this->groups;
    }

    /** Every form of every word, for the database's rough first pass. */
    public function forms(): array
    {
        $out = [];
        foreach ($this->groups as $g) {
            foreach (array_keys($g['alts']) as $a) {
                $out[$a] = true;
            }
        }
        return array_keys($out);
    }

    /** The words as understood (for tests and the "people look for" counts). */
    public function words(): array
    {
        return array_column($this->groups, 'word');
    }

    /**
     * Rows holding any form of any word in one of the columns (or a related row's).
     * Accents and case are ignored by the database collation.
     *
     * @param array<string, string[]> $relations relation => its columns
     */
    public function constrain($query, array $columns, array $relations = [])
    {
        $forms = $this->forms();
        return $query->where(function ($q) use ($forms, $columns, $relations) {
            foreach ($forms as $f) {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $f) . '%';
                foreach ($columns as $c) {
                    $q->orWhere($c, 'like', $like);
                }
            }
            foreach ($relations as $relation => $cols) {
                $q->orWhereHas($relation, function ($r) use ($forms, $cols) {
                    $r->where(function ($w) use ($forms, $cols) {
                        foreach ($forms as $f) {
                            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $f) . '%';
                            foreach ($cols as $c) {
                                $w->orWhere($c, 'like', $like);
                            }
                        }
                    });
                });
            }
        });
    }

    /**
     * How well some texts match: how many of the words are found, and a score
     * (text weight x how close the form is x how well it sits in the text).
     *
     * @param array<string, float> $fields text => weight (title 3, tags 2, description 1...)
     * @param bool $exact only the words as typed (and their plural), no translation or typo fix
     * @return array{found:int, of:int, score:float}
     */
    public function match(array $fields, bool $exact = false): array
    {
        $prepared = [];
        foreach ($fields as $text => $weight) {
            $text = (string)$text;
            if ($text === '' || $weight <= 0) {
                continue;
            }
            $tokens = self::tokens($text);
            $prepared[] = [' ' . implode(' ', $tokens) . ' ', array_map([self::class, 'stem'], $tokens), $tokens, (float)$weight];
        }
        $found = 0;
        $score = 0.0;
        foreach ($this->groups as $g) {
            $best = 0.0;
            foreach ($g['alts'] as $alt => $altWeight) {
                if ($exact && $altWeight < 1) {
                    continue;
                }
                foreach ($prepared as [$joined, $stems, $tokens, $weight]) {
                    // Another word for it (a translation, a typo fixed) counts in a title or tags, not in
                    // a long description: "pain" for bread must not find paracetamol "for pain".
                    if ($altWeight < 1 && $weight < 1.5) {
                        continue;
                    }
                    $fit = self::fit($alt, $joined, $stems, $tokens);
                    if ($fit > 0) {
                        $best = max($best, $fit * $altWeight * $weight);
                    }
                }
            }
            if ($best > 0) {
                $found++;
                $score += $best;
            }
        }
        return ['found' => $found, 'of' => count($this->groups), 'score' => $score];
    }

    /**
     * The rows that match, best first. Rows matching every word come first and alone;
     * if none does, rows matching at least half of the words. Ties keep the rows' order.
     *
     * @param callable $fields fn($row) => [text => weight]
     */
    public function rank(iterable $rows, callable $fields): Collection
    {
        $scored = [];
        $i = 0;
        foreach ($rows as $row) {
            $m = $this->match($fields($row));
            if ($m['found'] > 0) {
                $scored[] = ['row' => $row, 'm' => $m, 'i' => $i];
            }
            $i++;
        }
        $all = count($this->groups);
        $full = array_filter($scored, fn($s) => $s['m']['found'] === $all);
        if ($full) {
            $scored = $full;
        } else {
            $need = max(1, (int)ceil($all / 2));
            $scored = array_filter($scored, fn($s) => $s['m']['found'] >= $need);
        }
        usort($scored, fn($a, $b) => [$b['m']['found'], round($b['m']['score'], 3), $a['i']] <=> [$a['m']['found'], round($a['m']['score'], 3), $b['i']]);
        return collect(array_map(fn($s) => $s['row'], $scored));
    }

    // ------------------------------------------------------------------ words

    /** Lower case, no accents, letters and digits only. */
    public static function tokens(string $text): array
    {
        $t = mb_strtolower(Str::ascii(strip_tags($text)));
        $t = preg_replace("/['’`]/u", ' ', $t);
        return preg_split('/[^a-z0-9]+/', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * One plural less: shoes -> shoe, batteries -> battery, gateaux -> gateau. Short words stay.
     * English "-es" (dresses -> dresse) is handled in parse(), which also tries "dress".
     */
    public static function stem(string $w): string
    {
        $n = strlen($w);
        if ($n <= 3) {
            return $w;
        }
        if (str_ends_with($w, 'eaux')) {
            return substr($w, 0, -1);
        }
        if ($n > 4 && str_ends_with($w, 'ies')) {
            return substr($w, 0, -3) . 'y';
        }
        if (str_ends_with($w, 's') && !str_ends_with($w, 'ss') && !str_ends_with($w, 'us') && !str_ends_with($w, 'is')) {
            return substr($w, 0, -1);
        }
        return $w;
    }

    /** The other words of the word's groups. */
    public static function sameAs(string $w): array
    {
        static $index = null;
        if ($index === null) {
            $index = [];
            foreach (self::SAME as $group) {
                $norm = array_map(fn($x) => implode(' ', array_map([self::class, 'stem'], self::tokens($x))), $group);
                foreach ($norm as $x) {
                    $index[$x] = array_merge($index[$x] ?? [], $norm);
                }
            }
        }
        return array_values(array_diff(array_unique($index[$w] ?? []), [$w]));
    }

    /**
     * How well one form sits in a text: 1 a whole word, 0.75 the start of a word (still typing:
     * "sneak"), 0.5 inside a word, for 4 letters or more ("phone" in "smartphone"). A word of the word list in another
     * language (0.85) beats a word that only starts the same ("pain": bread before painkillers).
     */
    private static function fit(string $alt, string $joined, array $stems, array $tokens): float
    {
        if (str_contains($alt, ' ')) {
            return str_contains($joined, ' ' . $alt . ' ') || str_contains($joined, ' ' . $alt) ? 1.0 : 0.0;
        }
        $len = strlen($alt);
        $best = 0.0;
        foreach ($tokens as $k => $t) {
            if ($t === $alt || $stems[$k] === $alt) {
                return 1.0;
            }
            if ($len >= 3 && str_starts_with($t, $alt)) {
                $best = max($best, 0.75);
            } elseif ($len >= 4 && str_contains($t, $alt)) {
                $best = max($best, 0.5);
            }
        }
        return $best;
    }

    private static function joinPhrases(array $words): array
    {
        $out = [];
        for ($i = 0; $i < count($words); $i++) {
            foreach ([3, 2] as $n) {
                if ($i + $n <= count($words)) {
                    $phrase = implode(' ', array_slice($words, $i, $n));
                    if (self::sameAs($phrase)) {
                        $out[] = $phrase;
                        $i += $n - 1;
                        continue 2;
                    }
                }
            }
            $out[] = $words[$i];
        }
        return $out;
    }

    /** The words a source holds, plus the word list's, kept 10 minutes. */
    private static function vocabulary(string $source, callable $texts): array
    {
        try {
            return Cache::remember('smart_search_vocab_' . $source, 600, function () use ($texts) {
                $set = [];
                foreach ($texts() as $text) {
                    foreach (self::tokens((string)$text) as $t) {
                        if (strlen($t) >= 3 && !ctype_digit($t)) {
                            $set[self::stem($t)] = true;
                        }
                    }
                }
                foreach (self::SAME as $group) {
                    foreach ($group as $x) {
                        foreach (self::tokens($x) as $t) {
                            $set[self::stem($t)] = true;
                        }
                    }
                }
                return array_keys($set);
            });
        } catch (Throwable $e) {
            report($e);
            return [];
        }
    }

    private static function known(string $w, array $vocab): bool
    {
        if (in_array($w, $vocab, true)) {
            return true;
        }
        // Still typing: "sneak" is the start of a known word.
        foreach ($vocab as $v) {
            if (str_starts_with($v, $w)) {
                return true;
            }
        }
        return false;
    }

    /** Known words one slip away (two for long words): a letter wrong, missing, extra or two letters swapped. */
    private static function nearWords(string $w, array $vocab): array
    {
        $max = strlen($w) >= 8 ? 2 : 1;
        $hits = [];
        foreach ($vocab as $v) {
            // People rarely miss the first letter: "homme" is not "pomme".
            if (abs(strlen($v) - strlen($w)) > $max || $v[0] !== $w[0]) {
                continue;
            }
            $d = self::distance($w, $v);
            if ($d <= $max) {
                $hits[$v] = $d;
            }
        }
        asort($hits);
        return array_slice(array_keys($hits), 0, 3);
    }

    /** Edit distance where swapping two letters next to each other counts as one slip. */
    private static function distance(string $a, string $b): int
    {
        $d = levenshtein($a, $b);
        if ($d === 2 && strlen($a) === strlen($b)) {
            for ($i = 0; $i < strlen($a) - 1; $i++) {
                if ($a[$i] !== $b[$i]) {
                    $swapped = substr($a, 0, $i) . $a[$i + 1] . $a[$i] . substr($a, $i + 2);
                    return $swapped === $b ? 1 : 2;
                }
            }
        }
        return $d;
    }
}
