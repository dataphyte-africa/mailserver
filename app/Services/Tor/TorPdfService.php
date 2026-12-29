<?php

namespace App\Services\Tor;

use App\Models\TorInvitation;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

class TorPdfService
{
    public function verifiedBytes(TorInvitation $invitation): ?string
    {
        if (! $invitation->signed_pdf_path || ! $invitation->document_hash) {
            return null;
        }
        $bytes = Storage::disk('local')->get($invitation->signed_pdf_path);

        return is_string($bytes) && $bytes !== '' && hash_equals($invitation->document_hash, hash('sha256', $bytes)) ? $bytes : null;
    }

    public function generate(TorInvitation $invitation, array $passportPhotos = []): string
    {
        $invitation->loadMissing('flow.organisation');
        $organisation = $invitation->flow->organisation;
        $firstOffice = $organisation->publicAddresses()[0] ?? [];
        $address = trim((string) ($firstOffice['address'] ?? ''));
        $logoDataUri = null;
        if (filled($organisation->logo_path) && Storage::disk('public')->exists($organisation->logo_path)) {
            $disk = Storage::disk('public');
            $mimeType = $disk->mimeType($organisation->logo_path) ?: 'image/png';
            $logoDataUri = 'data:'.$mimeType.';base64,'.base64_encode($disk->get($organisation->logo_path));
        }

        $passportImages = [];
        foreach ($passportPhotos as $handle => $photo) {
            $passportImages[$handle] = $this->squarePhotoDataUri(file_get_contents($photo->getRealPath()));
        }

        $pdf = Pdf::loadView('tor.pdf.signed', [
            'invitation' => $invitation,
            'headerAddress' => $address,
            'headerLogoDataUri' => $logoDataUri,
            'passportImages' => $passportImages,
        ])->setPaper('a4');

        $dompdf = $pdf->getDomPDF();
        $dompdf->render();

        $contents = $dompdf->output();
        $path = 'tor-signed/'.$invitation->flow->organisation_id.'/'.$invitation->id.'-'.$invitation->verification_code.'.pdf';
        Storage::disk('local')->put($path, $contents);

        return $path;
    }

    private function squarePhotoDataUri(string $bytes): string
    {
        $source = imagecreatefromstring($bytes);
        if ($source === false) {
            throw new \RuntimeException('The passport photo could not be prepared for the signed PDF.');
        }
        $square = imagecreatetruecolor(600, 600);
        imagefill($square, 0, 0, imagecolorallocate($square, 255, 255, 255));
        $scale = min(600 / imagesx($source), 600 / imagesy($source));
        $width = max(1, (int) round(imagesx($source) * $scale));
        $height = max(1, (int) round(imagesy($source) * $scale));
        imagecopyresampled($square, $source, (int) ((600 - $width) / 2), (int) ((600 - $height) / 2), 0, 0, $width, $height, imagesx($source), imagesy($source));
        ob_start();
        imagepng($square);
        $png = ob_get_clean();
        imagedestroy($source);
        imagedestroy($square);

        return 'data:image/png;base64,'.base64_encode($png);
    }
}
