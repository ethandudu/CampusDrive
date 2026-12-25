<?php
/**
 * The security scan refused a file: sent to its author.
 *
 * @var string $fileName
 */

return [
    'subject' => 'Your file failed the security scan',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">File refused</h2>
<p>Hello,</p>
<p>Your file <strong>{$fileName}</strong> was refused by the security scan and has been deleted. Nobody could see it.</p>
<p>Please check your file before uploading it again.</p>
HTML,
];
