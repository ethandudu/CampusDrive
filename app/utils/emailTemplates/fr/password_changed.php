<?php
/**
 * The password changed: an unauthorized change is noticed quickly.
 */

return [
    'subject' => 'Votre mot de passe a été modifié',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Mot de passe modifié</h2>
<p>Bonjour,</p>
<p>Le mot de passe de votre compte CampusDrive vient d'être modifié. Vos autres sessions ont été déconnectées.</p>
<p>Si vous n'êtes pas à l'origine de ce changement, contactez-nous immédiatement via la page Contact de CampusDrive.</p>
HTML,
];
