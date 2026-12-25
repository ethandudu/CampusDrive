<?php
/**
 * An administrator added the account to a promotion.
 *
 * @var string $promotion
 * @var string $link student area
 */

return [
    'subject' => 'Vous avez rejoint une promotion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Nouvelle promotion</h2>
<p>Bonjour,</p>
<p>L’administration de CampusDrive vous a ajouté(e) à la promotion <strong>{$promotion}</strong> : vous pouvez consulter ses documents et partager les vôtres.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Ouvrir la promotion</a>
</p>
<p>Vous pouvez quitter la promotion à tout moment depuis vos paramètres.</p>
HTML,
];
