<?php
/**
 * The account will be deleted for inactivity: signing in before the date keeps it.
 *
 * @var string $date YYYY-MM-DD
 * @var string $link sign-in page
 */

$day = date('d/m/Y', strtotime($date));
$button = 'style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;"';

return [
    'subject' => 'Votre compte va être supprimé',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Compte inactif</h2>
<p>Bonjour,</p>
<p>Vous ne vous êtes pas connecté(e) à CampusDrive depuis près d’un an. Sans connexion de votre part, votre compte sera supprimé le <strong>{$day}</strong>.</p>
<p>Pour le garder, il suffit de vous connecter avant cette date.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" {$button}>Me connecter</a>
</p>
<p>Les fichiers que vous avez partagés restent dans leurs promotions.</p>
HTML,
];
