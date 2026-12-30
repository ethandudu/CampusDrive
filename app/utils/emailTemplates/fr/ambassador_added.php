<?php
/**
 * Another member became ambassador of a promotion: sent to its other ambassadors.
 *
 * @var string $promotion
 * @var string $email the new ambassador
 * @var string $link ambassador area
 */

return [
    'subject' => 'Nouvel ambassadeur dans votre promotion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#198754;">Nouvel ambassadeur</h2>
<p>Bonjour,</p>
<p><strong>{$email}</strong> est désormais ambassadeur de la promotion <strong>{$promotion}</strong>, avec les mêmes droits que vous.</p>
<p>Vous pouvez consulter la liste des membres et des ambassadeurs dans l’espace ambassadeur.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#198754;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Ouvrir l’espace ambassadeur</a>
</p>
HTML,
];
