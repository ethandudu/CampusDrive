<?php
/**
 * Another member became ambassador of a promotion: sent to its other ambassadors.
 *
 * @var string $promotion
 * @var string $email the new ambassador
 * @var string $link ambassador area
 */

return [
    'subject' => 'New ambassador in your promotion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#198754;">New ambassador</h2>
<p>Hello,</p>
<p><strong>{$email}</strong> is now an ambassador of the <strong>{$promotion}</strong> promotion, with the same rights as you.</p>
<p>You can see the list of members and ambassadors in the ambassador area.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#198754;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Open the ambassador area</a>
</p>
HTML,
];
