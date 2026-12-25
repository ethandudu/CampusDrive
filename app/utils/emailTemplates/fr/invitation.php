<?php
/**
 * An ambassador invites a student, who may already have an account or not.
 *
 * @var string $promotion
 * @var string $link invitation page
 * @var int $days how long the link works
 */

return [
    'subject' => 'Invitation à rejoindre une promotion sur CampusDrive',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Vous êtes invité(e) sur CampusDrive</h2>
<p>Bonjour,</p>
<p>L’ambassadeur de la promotion <strong>{$promotion}</strong> vous invite à la rejoindre sur CampusDrive.</p>
<p>Ouvrez le lien ci-dessous : vous pourrez vous connecter à votre compte, ou en créer un, puis rejoindre la promotion. Ce lien est valable {$days} jours.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Voir l’invitation</a>
</p>
<p>Si le bouton ne fonctionne pas, copiez-collez ce lien dans votre navigateur : <br>{$link}</p>
HTML,
];
