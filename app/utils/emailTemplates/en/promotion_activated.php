<?php
/**
 * An administrator approved the promotion request: its author is now its ambassador.
 *
 * @var string $promotion
 */

return [
    'subject' => 'Your promotion workspace is now active',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#198754;">Promotion workspace activated</h2>
<p>Hello,</p>
<p>Your request to open the <strong>{$promotion}</strong> workspace has been approved by the administration.</p>
<p>You are now this promotion's ambassador and can invite your classmates and manage shared documents.</p>
HTML,
];
