<?php
/**
 * The password changed: an unauthorized change is noticed quickly.
 */

return [
    'subject' => 'Your password has been changed',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Password changed</h2>
<p>Hello,</p>
<p>The password of your CampusDrive account has just been changed. Your other sessions have been signed out.</p>
<p>If you did not make this change, please contact us immediately through the CampusDrive Contact page.</p>
HTML,
];
