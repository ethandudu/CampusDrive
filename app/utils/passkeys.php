<?php

/*
 * The challenge a passkey signs: one per session, kept until an answer comes, so that a page left open or a
 * second tab still works. It is used once.
 */

function passkeyChallenge(): string
{
    return $_SESSION['passkey_challenge'] ??= random_bytes(32);
}

/** The challenge given to the browser, or '' if there is none. */
function takePasskeyChallenge(): string
{
    $challenge = $_SESSION['passkey_challenge'] ?? '';
    unset($_SESSION['passkey_challenge']);
    return $challenge;
}

/** The attributes assets/js/passkeys.js reads on a form: 'create' or 'get', and the texts of its errors. */
function passkeyFormAttributes(string $type, string $options): string
{
    $attributes = 'data-passkey="' . $type . '"';
    $values = ['options' => $options, 'cancelled' => t('passkey_cancelled'), 'known' => t('passkey_known'), 'unsupported' => t('passkey_unsupported')];
    foreach ($values as $name => $value) {
        $attributes .= ' data-' . $name . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
    }
    return $attributes;
}
