<?php

namespace App\Services\Tor;

use App\Models\TorInvitation;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

class TorPdfService
{
    public function generate(TorInvitation $invitation): string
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

        $pdf = Pdf::loadView('tor.pdf.signed', [
            'invitation' => $invitation,
            'headerAddress' => $address,
            'headerLogoDataUri' => $logoDataUri,
        ])->setPaper('a4');

        $dompdf = $pdf->getDomPDF();
        $dompdf->render();

        $contents = $dompdf->output();
        $path = 'tor-signed/'.$invitation->flow->organisation_id.'/'.$invitation->id.'-'.$invitation->verification_code.'.pdf';
        Storage::disk('local')->put($path, $contents);

        return $path;
    }
}
