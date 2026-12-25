<?php
/**
 * An ambassador, or an administrator, removed the member from a promotion.
 *
 * @var string $promotion
 * @var bool $byAdministrator
 */

$who = $byAdministrator
    ? "The CampusDrive administration has removed you from the <strong>{$promotion}</strong> promotion."
    : "An ambassador of the <strong>{$promotion}</strong> promotion has removed you from it.";

return [
    'subject' => 'You are no longer part of a promotion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#6c757d;">Removed from a promotion</h2>
<p>Hello,</p>
<p>{$who} You no longer have access to its documents.</p>
<p>The files you shared there stay in the promotion. Your CampusDrive account and your other promotions do not change.</p>
HTML,
];
