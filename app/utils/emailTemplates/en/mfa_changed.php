<?php
/**
 * The protection of the account changed: an unauthorized change is noticed quickly.
 *
 * @var 'enabled'|'replaced'|'disabled'|'passkey_added'|'passkey_deleted'|'recovery_used'|'recovery_renewed'|'reset' $event
 */

$last = 'Without an app or a passkey, you will be asked for a code sent by email when signing in.';
$what = match ($event) {
    'enabled' => 'The authentication app was turned on for your account.',
    'replaced' => 'The authentication app of your account was replaced. The previous one no longer works.',
    'disabled' => 'The authentication app was turned off for your account. ' . $last,
    'passkey_added' => 'A passkey was added to your account.',
    'passkey_deleted' => 'A passkey was deleted from your account. ' . $last,
    'recovery_used' => 'A recovery code was just used to access your account. It no longer works.',
    'recovery_renewed' => 'New recovery codes were created. The previous ones no longer work.',
    'reset' => 'An administrator removed the authentication app, passkeys and recovery codes from your account. ' . $last,
};

return [
    'subject' => 'Your account security',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Your account's security</h2>
<p>{$what}</p>
<p>If this was not you, change your password and contact us through the CampusDrive Contact page.</p>
HTML,
];
