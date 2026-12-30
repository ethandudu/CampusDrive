<?php
/**
 * The ambassadors declined the request to join a promotion.
 *
 * @var string $promotion
 * @var string $message from the ambassador, or empty
 * @var int $days before another request
 */

$note = trim($message) === '' ? '' : '<p><strong>Message from the ambassador:</strong><br>' . nl2br(trim($message)) . '</p>';

return [
    'subject' => 'Join request declined',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Request declined</h2>
<p>Hello,</p>
<p>Your request to join the <strong>{$promotion}</strong> promotion has been declined by its ambassadors.</p>
{$note}
<p>You can send a new request in {$days} days.</p>
HTML,
];
