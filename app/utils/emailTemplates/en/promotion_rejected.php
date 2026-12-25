<?php
/**
 * An administrator rejected the promotion request.
 *
 * @var string $promotion
 * @var string $message from the administrator, or empty
 */

$note = trim($message) === '' ? '' : '<p><strong>Message from the administration:</strong><br>' . nl2br(trim($message)) . '</p>';

return [
    'subject' => 'Your promotion workspace request was rejected',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Request rejected</h2>
<p>Hello,</p>
<p>Your request to open the <strong>{$promotion}</strong> workspace has been rejected by the administration.</p>
{$note}
HTML,
];
