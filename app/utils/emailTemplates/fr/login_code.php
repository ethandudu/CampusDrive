<?php
/**
 * The code asked after the password.
 *
 * @var string $code
 * @var int $minutes how long it works
 */

$style = 'font-size:32px;font-weight:bold;letter-spacing:6px;margin:24px 0;';

return [
    'subject' => 'Votre code de connexion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Votre code de connexion</h2>
<p>Saisissez ce code sur la page de connexion de CampusDrive :</p>
<p style="{$style}">{$code}</p>
<p>Il est valable {$minutes} minutes et ne sert qu'une fois. Ne le communiquez à personne.</p>
<p>Si vous n'essayez pas de vous connecter, quelqu'un connaît votre mot de passe : changez-le dès maintenant.</p>
HTML,
];
