<?php
require_once __DIR__ . '/layout.php';

/**
 * @return array{subject: string, body: string}
 */
function loginCodeEmailTemplate(string $code, int $minutes): array
{
    $code = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
    $style = 'font-size:32px;font-weight:bold;letter-spacing:6px;margin:24px 0;';

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Votre code de connexion</h2>
<p>Saisissez ce code sur la page de connexion de CampusDrive :</p>
<p style="{$style}">{$code}</p>
<p>Il est valable {$minutes} minutes et ne sert qu'une fois. Ne le communiquez à personne.</p>
<p>Si vous n'essayez pas de vous connecter, quelqu'un connaît votre mot de passe : changez-le dès maintenant.</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Your sign-in code</h2>
<p>Enter this code on the CampusDrive sign-in page:</p>
<p style="{$style}">{$code}</p>
<p>It is valid for {$minutes} minutes and works once. Never share it with anyone.</p>
<p>If you are not trying to sign in, someone knows your password: change it now.</p>
HTML;

    return [
        'subject' => 'Votre code de connexion / Your sign-in code',
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
