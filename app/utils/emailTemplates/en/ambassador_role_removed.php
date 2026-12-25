<?php
/**
 * An administrator took the ambassador role away; the person stays a member.
 *
 * @var string $promotion
 */

return [
    'subject' => 'You are no longer an ambassador of a promotion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#6c757d;">Ambassador role removed</h2>
<p>Hello,</p>
<p>The CampusDrive administration has taken away your ambassador role in the <strong>{$promotion}</strong> promotion.</p>
<p>You remain a member of the promotion and keep access to its documents.</p>
HTML,
];
