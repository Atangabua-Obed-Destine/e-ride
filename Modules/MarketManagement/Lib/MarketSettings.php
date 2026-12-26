<?php

namespace Modules\MarketManagement\Lib;

/**
 * E-Ride Market switches and numbers (admin E-Ride Market > Settings), with defaults.
 * Off until an admin turns it on.
 */
class MarketSettings
{
    public const TYPE = 'market_settings';

    public const CATEGORIES = ['fashion', 'phones', 'electronics', 'home', 'food', 'beauty', 'kids', 'vehicle_parts', 'services', 'digital', 'other'];
    public const DIGITAL_KINDS = ['ebook', 'course', 'design', 'music', 'service', 'other'];
    public const DELIVERY_PAYERS = ['buyer', 'seller', 'seller_chooses'];

    /**
     * Words and phrases that stop a post (checked without accents or case, as whole words).
     * Weapons, drugs and medicines, adult content, money schemes, exam leaks, hacked or pirated goods.
     */
    public const DEFAULT_BANNED = "gun\npistol\nrifle\nammunition\nfusil\nmunition\ncannabis\nweed\nmarijuana\ncocaine\nheroin\ntramadol\ncodeine\nkush\ndrogue\nviagra\nantibiotic\nantibiotique\nmedicine\nmedicament\nporn\nporno\nescort\nsex\nsexe\ninvestment plan\ninvestissement garanti\ndouble your money\ndoubler votre argent\nforex signal\nbetting tips\npronostic\nfixed match\nmatch truque\nexam leak\nfuite d examen\nleaked\nsujets bac\nhacked\npirate\ncracked\nfake money\nfaux billets\nvisa offer\njob offer fee\nrecrutement payant";

    public static function all(): array
    {
        $get = fn(string $key, $default) => businessConfig($key, self::TYPE)?->value ?? $default;
        $payer = (string)$get('market_delivery_payer', 'buyer');
        return [
            'enabled' => (bool)(int)$get('market_enabled', 0),
            'digital_allowed' => (bool)(int)$get('market_digital_allowed', 1),
            // A red warning on digital products of shops that are new and not verified.
            'digital_warning' => (bool)(int)$get('market_digital_warning', 1),
            // Distinct people reporting an item before it is hidden until an admin decides.
            'hide_after_reports' => min(20, max(1, (int)$get('market_hide_after_reports', 3))),
            'items_per_shop' => min(500, max(1, (int)$get('market_items_per_shop', 50))),
            'banned_words' => (string)$get('market_banned_words', self::DEFAULT_BANNED),
            // Who pays the rest of a delivery fare when the seller books it (the seller always pays the deposit).
            'delivery_payer' => in_array($payer, self::DELIVERY_PAYERS, true) ? $payer : 'buyer',
            // Orders: minutes the seller has to answer a request, and the buyer to agree to changes.
            'answer_minutes' => min(1440, max(10, (int)$get('market_answer_minutes', 120))),
            'agree_minutes' => min(1440, max(10, (int)$get('market_agree_minutes', 60))),
            // Orders a buyer can have open at once (stops cart spam).
            'open_orders_per_buyer' => min(50, max(1, (int)$get('market_open_orders_per_buyer', 5))),
            // "Pay before delivery" only for E-Ride Verified shops.
            'before_pay_verified_only' => (bool)(int)$get('market_before_pay_verified_only', 1),
            // A shop that lets this many orders expire in 7 days drops in the feed for 7 days.
            'demote_after_expired' => min(50, max(1, (int)$get('market_demote_after_expired', 3))),
            // People selling things they own: how many items they can have for sale at once.
            'private_max_items' => min(100, max(1, (int)$get('market_private_max_items', 10))),
            // Auctions.
            'auction_who' => in_array($w = (string)$get('market_auction_who', 'everyone'), ['everyone', 'verified'], true) ? $w : 'everyone',
            'auction_bidders' => in_array($b = (string)$get('market_auction_bidders', 'phone_verified'), ['everyone', 'phone_verified'], true) ? $b : 'phone_verified',
            'auction_max_days' => min(30, max(1, (int)$get('market_auction_max_days', 7))),
            'auction_extend_minutes' => min(30, max(0, (int)$get('market_auction_extend_minutes', 2))),
            'auction_pay_hours' => min(168, max(1, (int)$get('market_auction_pay_hours', 24))),
            'auction_offer_hours' => min(72, max(1, (int)$get('market_auction_offer_hours', 12))),
            'auction_strikes' => min(10, max(1, (int)$get('market_auction_strikes', 2))),
            'auction_strike_days' => min(365, max(7, (int)$get('market_auction_strike_days', 90))),
            // Services: minutes the provider has to answer, hours a quote stays open, hours before the start a
            // client can still change or cancel for free, and no-shows or late cancels that pause booking.
            'service_answer_minutes' => min(1440, max(10, (int)$get('market_service_answer_minutes', 120))),
            'service_quote_hours' => min(168, max(1, (int)$get('market_service_quote_hours', 24))),
            'service_cancel_hours' => min(72, max(0, (int)$get('market_service_cancel_hours', 3))),
            'service_noshow_limit' => min(20, max(1, (int)$get('market_service_noshow_limit', 3))),
            'service_noshow_days' => min(365, max(7, (int)$get('market_service_noshow_days', 90))),
            // The day-before reminder goes at this hour (0 to 23).
            'service_reminder_hour' => min(23, max(0, (int)$get('market_service_reminder_hour', 18))),
            // Buying from other cities: on or off, which shops may send there, the most days a shop may
            // promise, the most an order paid before sending may cost (0: no limit), and the days after
            // the expected arrival when an order nobody complained about closes by itself (0: never).
            'far_enabled' => (bool)(int)$get('market_far_enabled', 1),
            'far_who' => in_array($f = (string)$get('market_far_who', 'verified'), ['verified', 'everyone'], true) ? $f : 'verified',
            'far_max_days' => min(30, max(1, (int)$get('market_far_max_days', 14))),
            'far_max_total' => max(0, (float)$get('market_far_max_total', 0)),
            'far_close_days' => min(60, max(0, (int)$get('market_far_close_days', 14))),
            // Zama (reselling): on or off, hours the owner has to answer a reseller, hours an item is kept
            // by default, and hours a price sent to a buyer stays open.
            'zama_enabled' => (bool)(int)$get('market_zama_enabled', 1),
            'zama_answer_hours' => min(48, max(1, (int)$get('market_zama_answer_hours', 6))),
            'zama_keep_hours' => min(72, max(1, (int)$get('market_zama_keep_hours', 24))),
            'zama_quote_hours' => min(168, max(1, (int)$get('market_zama_quote_hours', 24))),
        ];
    }

    public static function enabled(): bool
    {
        return self::all()['enabled'];
    }

    /** @return string[] lower case, accents removed, one per line, empty lines dropped */
    public static function bannedList(): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', self::all()['banned_words']) as $line) {
            $line = self::fold($line);
            if ($line !== '') {
                $out[] = $line;
            }
        }
        return array_values(array_unique($out));
    }

    /** Lower case, accents removed, punctuation and spaces collapsed to one space: how text is compared with the banned list. */
    public static function fold(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = strtr($text, ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u', 'ÿ' => 'y', 'ñ' => 'n']);
        // Punctuation counts as a space: "d'examen" matches "d examen".
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));
    }
}
