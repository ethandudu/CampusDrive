<?php
/**
 * An administrator added the account to a promotion.
 *
 * @var string $promotion
 * @var string $link student area
 */

return [
    'subject' => 'You have joined a promotion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">New promotion</h2>
<p>Hello,</p>
<p>The CampusDrive administration has added you to the <strong>{$promotion}</strong> promotion: you can view its documents and share your own.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Open the promotion</a>
</p>
<p>You can leave the promotion at any time from your settings.</p>
HTML,
];
