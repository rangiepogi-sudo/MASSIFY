<?php
declare(strict_types=1);
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\{QRCode, QROptions};

require_once __DIR__.'/vendor/autoload.php';

// Render only opaque verification codes; no student data enters the QR payload.
function token_qr_svg(string $token): string {
    if (!preg_match('/^(?:MP1-[A-F0-9]{32}|MF1-(?:[A-F0-9]{32}|[A-F0-9]{64}))$/D', $token)) {
        throw new InvalidArgumentException('Invalid QR payload.');
    }
    $options=new QROptions;
    $options->eccLevel=EccLevel::M;
    $options->outputType=QROutputInterface::MARKUP_SVG;
    $options->outputBase64=false;
    $options->svgAddXmlHeader=false;
    $options->addQuietzone=true;
    $options->quietzoneSize=4;
    $svg=(new QRCode($options))->render($token);
    if(!str_starts_with($svg,'<svg'))throw new RuntimeException('QR renderer did not return inline SVG.');
    return substr_replace($svg,' role="img" aria-label="Massify student identification QR code"',4,0);
}
