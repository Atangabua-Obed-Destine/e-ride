<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Food and shops have refunds now: the refund policy page and what Ask E-Ride says about it.
 * Only where the text is still ours: the team's own words stay.
 */
return new class extends Migration {
    /** The policy as it was before, in English and French. */
    private const BEFORE = ['4626b974baf242ef06abcfd785fe6430', '630cc4cbf510a78a5f700d6bba86cd3f'];

    public function up(): void
    {
        $sum = fn(?string $text) => md5(str_replace("\r\n", "\n", trim((string)$text)));
        $row = DB::table('business_settings')->where(['key_name' => 'refund_policy', 'settings_type' => PAGES_SETTINGS])->first();
        $page = $row ? json_decode($row->value, true) : null;
        if (is_array($page) && [$sum($page['long_description'] ?? ''), $sum($page['long_description_fr'] ?? '')] === self::BEFORE) {
            foreach (['long_description' => 'en', 'long_description_fr' => 'fr'] as $key => $lang) {
                $page[$key] = trim((string)file_get_contents(base_path("Modules/BusinessManagement/Resources/policies/refund_policy.$lang.html")));
            }
            DB::table('business_settings')->where('id', $row->id)->update(['value' => json_encode($page, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            Cache::forget(CACHE_BUSINESS_SETTINGS);
        }
        if (Schema::hasTable('assistant_entries')) {
            DB::table('assistant_entries')->where('audience', 'customer')->where('title_en', 'Refunds and problems with money')->where('body_en', 'like', 'Paid food orders are not refunded%')->update([
                'body_en' => "Food and shops: if a paid order is stopped, all your money comes back without asking. If it never came, came much too late or was not right, open the order in Activity and tap Ask for my money back. The store answers first; if it refuses or does not answer, E-Ride decides. The money comes by Mobile Money and the order shows the reference.\nA ride or a parcel: open the trip in Activity.\nFor any other problem with money, write to E-Ride support from the app.",
                'body_fr' => "Repas et boutiques : si une commande payée est arrêtée, tout votre argent revient sans rien demander. Si elle n'est jamais arrivée, est arrivée beaucoup trop tard ou n'était pas bonne, ouvrez la commande dans Activité et appuyez sur Demander mon argent. La boutique répond d'abord ; si elle refuse ou ne répond pas, E-Ride décide. L'argent arrive par Mobile Money et la commande affiche la référence.\nUne course ou un colis : ouvrez la course dans Activité.\nPour tout autre problème d'argent, écrivez à l'assistance E-Ride depuis l'application.",
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
    }
};
