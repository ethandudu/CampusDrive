<?php
/**
 * An ambassador approved a file: sent to its author.
 *
 * @var string $fileName
 */

return [
    'subject' => 'Your file has been approved',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#198754;">File approved</h2>
<p>Hello,</p>
<p>Good news: your file <strong>{$fileName}</strong> has been approved by your promotion's ambassador.</p>
<p>It is now visible to the whole promotion.</p>
HTML,
];
