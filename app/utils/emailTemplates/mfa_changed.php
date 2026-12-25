<?php
require_once __DIR__ . '/layout.php';

/**
 * Tells the owner of an account that its protection changed, so that an unauthorized change is noticed quickly.
 *
 * @param 'enabled'|'disabled'|'recovery_used'|'recovery_renewed' $event
 * @return array{subject: string, body: string}
 */
function mfaChangedEmailTemplate(string $event): array
{
    [$fr, $en] = match ($event) {
        'enabled' => ['L’application d’authentification a été activée sur votre compte.', 'The authentication app was turned on for your account.'],
        'disabled' => ['L’application d’authentification a été désactivée sur votre compte. Un code par e-mail vous sera demandé à la connexion.',
            'The authentication app was turned off for your account. You will be asked for a code sent by email when signing in.'],
        'recovery_used' => ['Un code de secours vient d’être utilisé pour accéder à votre compte. Il ne fonctionnera plus.',
            'A recovery code was just used to access your account. It no longer works.'],
        'recovery_renewed' => ['De nouveaux codes de secours ont été créés. Les anciens ne fonctionnent plus.',
            'New recovery codes were created. The previous ones no longer work.'],
    };

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Sécurité de votre compte</h2>
<p>{$fr}</p>
<p>Si vous n'êtes pas à l'origine de cette action, changez votre mot de passe et contactez-nous via la page Contact de CampusDrive.</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Your account's security</h2>
<p>{$en}</p>
<p>If this was not you, change your password and contact us through the CampusDrive Contact page.</p>
HTML;

    return [
        'subject' => 'Sécurité de votre compte / Your account security',
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
