<?php
/**
 * The protection of the account changed: an unauthorized change is noticed quickly.
 *
 * @var 'enabled'|'replaced'|'disabled'|'passkey_added'|'passkey_deleted'|'recovery_used'|'recovery_renewed'|'reset' $event
 */

$last = 'Sans application ni passkey, un code par e-mail vous sera demandé à la connexion.';
$what = match ($event) {
    'enabled' => 'L’application d’authentification a été activée sur votre compte.',
    'replaced' => 'L’application d’authentification de votre compte a été remplacée. L’ancienne ne fonctionne plus.',
    'disabled' => 'L’application d’authentification a été désactivée sur votre compte. ' . $last,
    'passkey_added' => 'Une passkey a été ajoutée à votre compte.',
    'passkey_deleted' => 'Une passkey a été supprimée de votre compte. ' . $last,
    'recovery_used' => 'Un code de secours vient d’être utilisé pour accéder à votre compte. Il ne fonctionnera plus.',
    'recovery_renewed' => 'De nouveaux codes de secours ont été créés. Les anciens ne fonctionnent plus.',
    'reset' => 'Un administrateur a retiré l’application d’authentification, les passkeys et les codes de secours de votre compte. ' . $last,
};

return [
    'subject' => 'Sécurité de votre compte',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Sécurité de votre compte</h2>
<p>{$what}</p>
<p>Si vous n'êtes pas à l'origine de cette action, changez votre mot de passe et contactez-nous via la page Contact de CampusDrive.</p>
HTML,
];
