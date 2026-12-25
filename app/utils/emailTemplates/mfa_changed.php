<?php
require_once __DIR__ . '/layout.php';

/**
 * Tells the owner of an account that its protection changed, so that an unauthorized change is noticed quickly.
 *
 * @param 'enabled'|'disabled'|'passkey_added'|'passkey_deleted'|'recovery_used'|'recovery_renewed'|'reset' $event
 * @return array{subject: string, body: string}
 */
function mfaChangedEmailTemplate(string $event): array
{
    $lastFr = 'Sans application ni passkey, un code par e-mail vous sera demandé à la connexion.';
    $lastEn = 'Without an app or a passkey, you will be asked for a code sent by email when signing in.';
    [$fr, $en] = match ($event) {
        'enabled' => ['L’application d’authentification a été activée sur votre compte.', 'The authentication app was turned on for your account.'],
        'disabled' => ['L’application d’authentification a été désactivée sur votre compte. ' . $lastFr,
            'The authentication app was turned off for your account. ' . $lastEn],
        'passkey_added' => ['Une passkey a été ajoutée à votre compte.', 'A passkey was added to your account.'],
        'passkey_deleted' => ['Une passkey a été supprimée de votre compte. ' . $lastFr, 'A passkey was deleted from your account. ' . $lastEn],
        'recovery_used' => ['Un code de secours vient d’être utilisé pour accéder à votre compte. Il ne fonctionnera plus.',
            'A recovery code was just used to access your account. It no longer works.'],
        'recovery_renewed' => ['De nouveaux codes de secours ont été créés. Les anciens ne fonctionnent plus.',
            'New recovery codes were created. The previous ones no longer work.'],
        'reset' => ['Un administrateur a retiré l’application d’authentification, les passkeys et les codes de secours de votre compte. ' . $lastFr,
            'An administrator removed the authentication app, passkeys and recovery codes from your account. ' . $lastEn],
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
