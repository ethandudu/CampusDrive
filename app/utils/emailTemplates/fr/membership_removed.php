<?php
/**
 * An ambassador, or an administrator, removed the member from a promotion.
 *
 * @var string $promotion
 * @var bool $byAdministrator
 */

$who = $byAdministrator
    ? "L’administration de CampusDrive vous a retiré de la promotion <strong>{$promotion}</strong>."
    : "Un ambassadeur de la promotion <strong>{$promotion}</strong> vous en a retiré.";

return [
    'subject' => 'Vous ne faites plus partie d’une promotion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#6c757d;">Retrait d’une promotion</h2>
<p>Bonjour,</p>
<p>{$who} Vous n’avez plus accès à ses documents.</p>
<p>Les fichiers que vous y avez partagés restent dans la promotion. Votre compte CampusDrive et vos autres promotions ne changent pas.</p>
HTML,
];
