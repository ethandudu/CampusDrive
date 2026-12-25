<?php
/**
 * The member became ambassador of a promotion.
 *
 * @var string $promotion
 * @var string $link ambassador area
 */

return [
    'subject' => 'Vous êtes ambassadeur d’une promotion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#198754;">Vous êtes ambassadeur</h2>
<p>Bonjour,</p>
<p>Vous êtes désormais ambassadeur de la promotion <strong>{$promotion}</strong> : vous pouvez inviter des étudiants, gérer les membres et valider les documents partagés.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#198754;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Ouvrir l’espace ambassadeur</a>
</p>
HTML,
];
