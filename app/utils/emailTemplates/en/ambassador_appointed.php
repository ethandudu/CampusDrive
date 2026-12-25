<?php
/**
 * The member became ambassador of a promotion.
 *
 * @var string $promotion
 * @var string $link ambassador area
 */

return [
    'subject' => 'You are now an ambassador of a promotion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#198754;">You are an ambassador</h2>
<p>Hello,</p>
<p>You are now an ambassador of the <strong>{$promotion}</strong> promotion: you can invite students, manage members and approve shared documents.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#198754;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Open the ambassador area</a>
</p>
HTML,
];
