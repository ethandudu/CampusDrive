<?php
/**
 * A message of the contact form, sent to the site's own address.
 *
 * @var string $name
 * @var string $email
 * @var string $subject
 * @var string $message
 */

$htmlMessage = nl2br($message);

return [
    'subject' => "[CampusDrive] {$subject}",
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Nouveau message de contact</h2>
<p><strong>Nom :</strong> {$name}</p>
<p><strong>E-mail :</strong> {$email}</p>
<p><strong>Objet :</strong> {$subject}</p>
<p><strong>Message :</strong><br>{$htmlMessage}</p>
HTML,
];
