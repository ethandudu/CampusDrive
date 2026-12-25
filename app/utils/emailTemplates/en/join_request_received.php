<?php
/**
 * Someone asks to join a promotion: sent to its ambassadors, at most once an hour.
 *
 * @var string $promotion
 * @var string $requester address of the account
 * @var string $link ambassador area
 */

return [
    'subject' => 'New join request',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">New join request</h2>
<p>Hello,</p>
<p><strong>{$requester}</strong> asks to join the <strong>{$promotion}</strong> promotion. You can accept or decline the request from the ambassador area.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">See the requests</a>
</p>
<p>You receive at most one email an hour for this promotion: other requests may be waiting.</p>
HTML,
];
