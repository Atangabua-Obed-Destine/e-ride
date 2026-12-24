<?php

namespace App\Lib;

use Illuminate\Support\Carbon;

/** Words of the policy pages and of "Close your account" on the website, in English and French. */
class LegalWords
{
    private const WORDS = [
        'en' => [
            'home' => 'Home', 'terms_and_conditions' => 'Terms', 'privacy_policy' => 'Privacy policy', 'refund_policy' => 'Refund policy', 'close' => 'Close your account', 'contact' => 'Contact us',
            'on_page' => 'On this page', 'rights' => 'All rights reserved.', 'draft' => 'Draft: only the team can see this page. What is in yellow is still to fill in or to confirm.',
            'soon' => 'This page is being written. Until then, ask us anything.', 'write' => 'Write to us on WhatsApp',
            'published' => 'Published on {date}', 'applies' => 'This text applies from {date}.', 'before' => 'Read the one that applies until then', 'old' => 'This is the text that applies until {date}.', 'new' => 'Read the new one',
            'c_title' => 'Close your account', 'c_lead' => 'You can do it here or in the app: open your profile, then "Close my account".',
            'c_what' => 'What happens',
            'c_now' => 'Your account is closed at once. You are signed out on every phone, and your shop, your items and your homes leave E-Ride.',
            'c_days' => 'After {n} days we erase it. Until then, write to us and we open it again.', 'c_day0' => 'We erase it within the hour.',
            'c_gone' => 'We erase your name, phone number, email, photos, ID papers, addresses, voice notes, messages, shop and Work Card.',
            'c_kept' => 'Trips, orders and payments stay in our accounts, without your name, number or address.',
            'c_hide' => 'Your details are hidden from everyone but the E-Ride team. To have them erased, write to us.',
            'c_first' => 'First', 'c_finish' => 'Finish a trip or an order that is running, and pay what is due.', 'c_earn' => 'Drivers: ask for your earnings before you close.',
            'c_which' => 'Which account?', 'c_customer' => 'E-Ride (passenger)', 'c_driver' => 'E-Ride Driver', 'c_phone' => 'Phone number', 'c_password' => 'Password', 'c_go' => 'Continue',
            'c_lost' => 'You forgot your password, or you sign in with a code or with Google?', 'c_wa' => 'Hello E-Ride, I want to close my account. My number is: ',
            'wrong' => 'The number or the password is not right.', 'code_user' => 'This account signs in with a code. Write to us and we close it for you.', 'inactive' => 'This account is blocked. Write to us and we look at it with you.', 'blocked' => 'Too many wrong passwords. Try again in {n} min.',
            'c_sure' => 'Close this account?', 'c_stops' => 'You cannot close it yet', 'c_notes' => 'Before you close it', 'c_yes' => 'Yes, close my account', 'c_no' => 'No, keep it',
            'c_done' => 'Your account is closed', 'c_done_erase' => 'It is erased on {date}. If you change your mind before that day, write to us.', 'c_done_hide' => 'If you change your mind, write to us.',
        ],
        'fr' => [
            'home' => 'Accueil', 'terms_and_conditions' => "Conditions d'utilisation", 'privacy_policy' => 'Politique de confidentialité', 'refund_policy' => 'Politique de remboursement', 'close' => 'Fermer votre compte', 'contact' => 'Nous contacter',
            'on_page' => 'Sur cette page', 'rights' => 'Tous droits réservés.', 'draft' => "Brouillon : seule l'équipe voit cette page. Ce qui est en jaune reste à remplir ou à confirmer.",
            'soon' => "Cette page est en cours d'écriture. D'ici là, posez-nous toutes vos questions.", 'write' => 'Écrivez-nous sur WhatsApp',
            'published' => 'Publié le {date}', 'applies' => "Ce texte s'applique à partir du {date}.", 'before' => "Lire celui qui s'applique jusque-là", 'old' => "Voici le texte qui s'applique jusqu'au {date}.", 'new' => 'Lire le nouveau',
            'c_title' => 'Fermer votre compte', 'c_lead' => "Vous pouvez le faire ici ou dans l'application : ouvrez votre profil, puis « Fermer mon compte ».",
            'c_what' => 'Ce qui se passe',
            'c_now' => 'Votre compte est fermé tout de suite. Vous êtes déconnecté sur tous les téléphones, et votre boutique, vos articles et vos logements quittent E-Ride.',
            'c_days' => "Après {n} jours, nous l'effaçons. D'ici là, écrivez-nous et nous le rouvrons.", 'c_day0' => "Nous l'effaçons dans l'heure.",
            'c_gone' => "Nous effaçons votre nom, votre numéro, votre e-mail, vos photos, vos pièces d'identité, vos adresses, vos notes vocales, vos messages, votre boutique et votre carte de travail.",
            'c_kept' => 'Les courses, les commandes et les paiements restent dans nos comptes, sans votre nom, votre numéro ni votre adresse.',
            'c_hide' => "Vos informations sont cachées à tout le monde, sauf à l'équipe E-Ride. Pour les faire effacer, écrivez-nous.",
            'c_first' => "D'abord", 'c_finish' => 'Terminez la course ou la commande en cours, et payez ce qui est dû.', 'c_earn' => 'Chauffeurs : demandez vos gains avant de fermer.',
            'c_which' => 'Quel compte ?', 'c_customer' => 'E-Ride (passager)', 'c_driver' => 'E-Ride Driver (chauffeur)', 'c_phone' => 'Numéro de téléphone', 'c_password' => 'Mot de passe', 'c_go' => 'Continuer',
            'c_lost' => 'Mot de passe oublié, ou vous vous connectez avec un code ou avec Google ?', 'c_wa' => 'Bonjour E-Ride, je veux fermer mon compte. Mon numéro est : ',
            'wrong' => "Le numéro ou le mot de passe n'est pas bon.", 'code_user' => 'Ce compte se connecte avec un code. Écrivez-nous et nous le fermons pour vous.', 'inactive' => 'Ce compte est bloqué. Écrivez-nous et nous regardons cela avec vous.', 'blocked' => 'Trop de mauvais mots de passe. Réessayez dans {n} min.',
            'c_sure' => 'Fermer ce compte ?', 'c_stops' => 'Vous ne pouvez pas encore le fermer', 'c_notes' => 'Avant de le fermer', 'c_yes' => 'Oui, fermer mon compte', 'c_no' => 'Non, le garder',
            'c_done' => 'Votre compte est fermé', 'c_done_erase' => "Il sera effacé le {date}. Si vous changez d'avis avant ce jour, écrivez-nous.", 'c_done_hide' => "Si vous changez d'avis, écrivez-nous.",
        ],
    ];

    public function __construct(public readonly string $lang)
    {
    }

    public function __invoke(string $key, array $with = []): string
    {
        $text = self::WORDS[$this->lang][$key] ?? self::WORDS['en'][$key] ?? $key;
        foreach ($with as $name => $value) {
            $text = str_replace('{' . $name . '}', (string)$value, $text);
        }
        return $text;
    }

    /** 8 January 2027, 8 janvier 2027 */
    public function day(mixed $date): string
    {
        return Carbon::parse($date)->locale($this->lang)->isoFormat('D MMMM YYYY');
    }
}
