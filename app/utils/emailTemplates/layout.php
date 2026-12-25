<?php

const EMAIL_FOOTERS = [
    'fr' => 'Ceci est un message automatique, merci de ne pas y répondre.',
    'en' => 'This is an automated message, please do not reply.',
];

/** The HTML page common to every email, around the content of a template. */
function renderEmailLayout(string $content, string $language): string
{
    $footer = EMAIL_FOOTERS[$language];
    return <<<HTML
<!DOCTYPE html>
<html lang="{$language}">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>CampusDrive</title>
</head>
<body style="margin:0;padding:0;background-color:#f4f6f8;font-family:Arial, Helvetica, sans-serif;color:#212529;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f6f8;padding:24px 0;">
<tr>
<td align="center">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="background-color:#ffffff;border-radius:8px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,0.1);">
<tr>
<td align="center" style="background-color:#0d6efd;padding:20px 32px;text-align:center;">
<img src="cid:campusdrive-logo" alt="CampusDrive" width="220" style="display:block;margin:0 auto;width:220px;max-width:100%;height:auto;border:0;">
</td>
</tr>
<tr>
<td style="padding:32px;">
{$content}
</td>
</tr>
<tr>
<td style="background-color:#f8f9fa;padding:16px 32px;text-align:center;">
<span style="font-size:12px;color:#6c757d;">CampusDrive &middot; {$footer}</span>
</td>
</tr>
</table>
</td>
</tr>
</table>
</body>
</html>
HTML;
}
