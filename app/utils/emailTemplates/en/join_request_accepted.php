<?php
/**
 * An ambassador accepted the request to join a promotion.
 *
 * @var string $promotion
 * @var string $link student area
 */

return [
    'subject' => 'Join request accepted',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#198754;">Request accepted</h2>
<p>Hello,</p>
<p>Your request to join the <strong>{$promotion}</strong> promotion has been accepted: you can view its documents and share your own.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Open the promotion</a>
</p>
HTML,
];
