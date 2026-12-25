<?php

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

require_once __DIR__ . '/../vendor/autoload.php';

/** A QR code as a data: address for an <img>. It is drawn here: its content is never sent to another site. */
function qrCodeDataUri(string $content): string
{
    return (new QRCode(new QROptions([
        'outputInterface' => QRMarkupSVG::class,
        'outputBase64' => true,
        'eccLevel' => EccLevel::M,
        'addQuietzone' => true,
    ])))->render($content);
}
