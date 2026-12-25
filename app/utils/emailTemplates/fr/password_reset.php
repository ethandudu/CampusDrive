<?php
/**
 * Link to choose a new password.
 *
 * @var string $link
 */

return [
    'subject' => 'Réinitialisation de votre mot de passe',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Réinitialisation du mot de passe</h2>
<p>Vous avez demandé à réinitialiser votre mot de passe CampusDrive.</p>
<p><a href="{$link}">Choisir un nouveau mot de passe</a></p>
<p>Ce lien expirera dans une heure. Si vous n'avez pas fait cette demande, ignorez cet e-mail.</p>
HTML,
];
