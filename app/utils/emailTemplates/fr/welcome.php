<?php
/**
 * The account was created from an invitation: it can be used at once.
 *
 * @var string $email
 */

return [
    'subject' => 'Bienvenue sur CampusDrive !',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Bienvenue sur CampusDrive !</h2>
<p>Bonjour,</p>
<p>Votre compte <strong>{$email}</strong> a été créé avec succès.</p>
<p>Vous pouvez dès à présent vous connecter pour consulter les documents de votre promotion et partager les vôtres.</p>
<p>À bientôt sur CampusDrive !</p>
HTML,
];
