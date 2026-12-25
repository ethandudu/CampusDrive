<?php

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/emailTemplates/layout.php';

/*
 * Every email has one template per language: emailTemplates/<language>/<name>.php, which returns its subject and its
 * content. The recipient's language is the one of their account.
 */

/**
 * @param array<string, string|int|bool> $data the variables of the template, as plain text: they are escaped here
 * @return array{subject: string, body: string}
 */
function renderEmail(string $template, string $language, array $data = []): array
{
    $language = array_key_exists($language, SUPPORTED_LOCALES) ? $language : DEFAULT_LOCALE;
    $escaped = array_map(static fn(string|int|bool $value): string|int|bool
        => is_string($value) ? htmlspecialchars($value, ENT_QUOTES, 'UTF-8') : $value, $data);
    $email = (static function (): array {
        extract(func_get_arg(1));
        return require func_get_arg(0);
    })(__DIR__ . "/emailTemplates/{$language}/{$template}.php", $escaped);
    return [
        'subject' => html_entity_decode($email['subject'], ENT_QUOTES, 'UTF-8'), // not HTML
        'body' => renderEmailLayout($email['content'], $language),
    ];
}

/** One Mailer per message: Mailer::sendMail() adds its recipient to the ones already set. */
function sendEmail(string $address, string $language, string $template, array $data = []): bool
{
    $email = renderEmail($template, $language, $data);
    return (bool) (new Mailer())->sendMail($address, $email['subject'], $email['body']);
}

/**
 * @param array<string, mixed>|null $user the recipient, as stored; nothing is sent if the account no longer exists
 * @return bool whether the email was sent
 */
function sendUserEmail(?array $user, string $template, array $data = []): bool
{
    return $user !== null
        && sendEmail(html_entity_decode((string) $user['email'], ENT_QUOTES, 'UTF-8'), (string) $user['language'], $template, $data);
}
