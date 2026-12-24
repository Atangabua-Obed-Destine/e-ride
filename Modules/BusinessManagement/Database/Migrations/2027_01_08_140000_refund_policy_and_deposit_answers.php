<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The refund policy (deposits, cancellations, refunds) in English and French, for the "Refund policy"
 * page of both apps, where the admin has not written one; and what Ask E-Ride says about deposits.
 */
return new class extends Migration {
    public function up(): void
    {
        $has = DB::table('business_settings')->where(['key_name' => 'refund_policy', 'settings_type' => PAGES_SETTINGS])->exists();
        if (!$has) {
            $read = fn(string $lang) => trim((string)file_get_contents(base_path("Modules/BusinessManagement/Resources/policies/refund_policy.$lang.html")));
            DB::table('business_settings')->insert(['id' => (string)Str::uuid(), 'key_name' => 'refund_policy', 'settings_type' => PAGES_SETTINGS, 'created_at' => now(), 'updated_at' => now(), 'value' => json_encode([
                'image' => '',
                'name' => 'refund_policy',
                'short_description' => 'How deposits, cancellations and refunds work on E-Ride.',
                'long_description' => $read('en'),
                'short_description_fr' => "Comment fonctionnent les acomptes, les annulations et les remboursements sur E-Ride.",
                'long_description_fr' => $read('fr'),
            ], JSON_UNESCAPED_UNICODE)]);
        }
        if (!Schema::hasTable('assistant_entries')) {
            return;
        }
        // Only where the text is still the first one: the team's own words stay.
        DB::table('assistant_entries')->where('help_key', 'driver_deposit')->where('body_en', 'like', '%If the customer cancels late, you receive part of it.%')->update([
            'body_en' => "Some customers pay a deposit after you accept. Wait for it before you set off: your phone rings when it is paid.\nThe deposit is part of the price. A completed ride gives you your normal pay, the deposit is not an extra.\nIf you cancel after it was paid, it goes to the next driver.\nIf the customer cancels after you set off, E-Ride checks what happened. If you did your part, the deposit is shared and your part is added to your earnings.",
            'body_fr' => "Certains clients paient un acompte après votre acceptation. Attendez-le avant de partir : votre téléphone sonne quand il est payé.\nL'acompte fait partie du prix. Une course terminée vous donne votre paiement normal, l'acompte n'est pas un supplément.\nSi vous annulez après son paiement, il va au chauffeur suivant.\nSi le client annule après votre départ, E-Ride vérifie ce qui s'est passé. Si vous avez fait votre part, l'acompte est partagé et votre part est ajoutée à vos gains.",
            'updated_at' => now(),
        ]);
        if (!DB::table('assistant_entries')->where('audience', 'customer')->where('title_en', 'The ride deposit')->exists()) {
            $like = DB::table('assistant_entries')->where('audience', 'customer')->where('title_en', 'Refunds and problems with money')->first();
            $row = ['id' => (string)Str::uuid(), 'audience' => 'customer', 'help_key' => null, 'service' => 'rides', 'is_active' => 1, 'sort' => ($like->sort ?? 9), 'created_at' => now(), 'updated_at' => now(),
                'title_en' => 'The ride deposit', 'title_fr' => "L'acompte d'une course",
                'body_en' => "When a driver accepts, your phone rings: pay the deposit by Mobile Money and the driver sets off.\nIt is part of the price, and the least a ride costs.\nThe driver cancels: it goes to the next driver, you pay nothing again.\nThe ride does not take place: E-Ride holds it. Open the trip in Activity and tap Ask for it back. We check what happened and answer you.\nWe give it back when your complaint is fair, not when the driver did their part.",
                'body_fr' => "Quand un chauffeur accepte, votre téléphone sonne : payez l'acompte par Mobile Money et le chauffeur part.\nIl fait partie du prix, et c'est le moins que coûte une course.\nLe chauffeur annule : il va au chauffeur suivant, vous ne payez rien de plus.\nLa course n'a pas lieu : E-Ride le garde. Ouvrez la course dans Activité et appuyez sur Demander le remboursement. Nous vérifions ce qui s'est passé et nous vous répondons.\nNous le rendons quand votre plainte est juste, pas quand le chauffeur a fait sa part."];
            DB::table('assistant_entries')->insert($row);
        }
    }

    public function down(): void
    {
        DB::table('assistant_entries')->where('audience', 'customer')->where('title_en', 'The ride deposit')->delete();
    }
};
