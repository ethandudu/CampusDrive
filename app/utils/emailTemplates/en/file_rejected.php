<?php
/**
 * An ambassador rejected a file: sent to its author.
 *
 * @var string $fileName
 */

return [
    'subject' => 'Your file has been rejected',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">File rejected</h2>
<p>Hello,</p>
<p>Your file <strong>{$fileName}</strong> was rejected by your promotion's ambassador and has been removed.</p>
<p>Feel free to contact them if you have any questions.</p>
HTML,
];
