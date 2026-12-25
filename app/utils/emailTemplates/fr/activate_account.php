<?php
/**
 * A new account must be activated from this email.
 *
 * @var string $email
 * @var string $link activation page
 */

return [
    'subject' => 'Activez votre compte !',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Bienvenue sur CampusDrive !</h2>
<p>Bonjour,</p>
<p>Votre compte <strong>{$email}</strong> a été créé avec succès.</p>
<p>Merci d'activer votre compte en ouvrant le lien suivant et en saisissant le mot de passe choisi à l'inscription : <a href="{$link}">Activer mon compte</a>.</p>
<p>Si vous n'avez pas demandé l'activation de votre compte, vous pouvez ignorer cet email.</p>
<p>À bientôt sur CampusDrive !</p>
HTML,
];
