<?php

namespace App\Services\Tor;

use App\Models\Organisation;
use App\Models\TorFlow;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Stores organisation-owned application uploads in the shared Google Drive
 * root. Folder permissions are inherited from that root; no public sharing is
 * ever created by this service.
 */
class GoogleDriveOrganisationUploadStorage
{
    public function configured(): bool
    {
        $config = $this->config();

        return filled($config['client_id']) && filled($config['client_secret'])
            && filled($config['refresh_token']) && filled($config['organisation_uploads_root_folder_id']);
    }

    /** @return array{id: string, url: string, filename: string} */
    public function uploadTorPassportPhoto(UploadedFile $file, TorFlow $flow, Organisation $organisation, int $invitationId, string $signerName): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('Organisation upload storage is not configured. Please contact the organisation.');
        }

        $organisationFolder = $this->ensureFolder((string) $this->config()['organisation_uploads_root_folder_id'], $organisation->name);
        $torFolder = $this->ensureFolder($organisationFolder, 'TOR signing');
        $flowFolder = $this->ensureFolder($torFolder, 'TOR-'.$flow->id.'-'.Str::limit(Str::slug($flow->title), 80, ''));
        $extension = $file->extension() ?: 'jpg';
        $name = Str::limit(Str::slug($signerName), 120, '');
        $filename = ($name !== '' ? $name : 'signer-'.$invitationId).'-passport.'.$extension;
        $metadata = json_encode(['name' => $filename, 'parents' => [$flowFolder]], JSON_THROW_ON_ERROR);
        $boundary = 'tor-passport-'.bin2hex(random_bytes(16));
        $body = "--{$boundary}\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n{$metadata}\r\n";
        $body .= "--{$boundary}\r\nContent-Type: {$file->getMimeType()}\r\n\r\n";
        $body .= file_get_contents($file->getRealPath());
        $body .= "\r\n--{$boundary}--\r\n";

        $response = Http::withToken($this->accessToken())
            ->timeout(45)
            ->withBody($body, "multipart/related; boundary={$boundary}")
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,webViewLink&supportsAllDrives=true');

        if (! $response->successful() || ! is_string($response->json('id'))) {
            throw new RuntimeException('Google Drive could not store the passport photo. Please try again.');
        }

        $id = $response->json('id');

        return [
            'id' => $id,
            'url' => $response->json('webViewLink') ?: "https://drive.google.com/file/d/{$id}/view",
            'filename' => $filename,
        ];
    }

    public function delete(string $fileId): void
    {
        if ($fileId === '' || ! $this->configured()) {
            return;
        }

        $response = Http::withToken($this->accessToken())->timeout(15)
            ->delete('https://www.googleapis.com/drive/v3/files/'.rawurlencode($fileId).'?supportsAllDrives=true');
        if (! $response->successful() && ! $response->notFound()) {
            throw new RuntimeException('Google Drive could not remove the unaccepted passport photo.');
        }
    }

    private function ensureFolder(string $parentId, string $name): string
    {
        $escapedName = str_replace("'", "\\'", $name);
        $query = "'{$parentId}' in parents and name = '{$escapedName}' and mimeType = 'application/vnd.google-apps.folder' and trashed = false";
        $response = Http::withToken($this->accessToken())->timeout(20)->get('https://www.googleapis.com/drive/v3/files', [
            'q' => $query,
            'fields' => 'files(id)',
            'pageSize' => 1,
            'supportsAllDrives' => 'true',
            'includeItemsFromAllDrives' => 'true',
        ]);

        if ($response->successful() && is_string($response->json('files.0.id'))) {
            return $response->json('files.0.id');
        }

        $create = Http::withToken($this->accessToken())->timeout(20)
            ->post('https://www.googleapis.com/drive/v3/files?supportsAllDrives=true', [
                'name' => $name,
                'mimeType' => 'application/vnd.google-apps.folder',
                'parents' => [$parentId],
            ]);

        if (! $create->successful() || ! is_string($create->json('id'))) {
            throw new RuntimeException('Google Drive could not prepare the organisation upload folder.');
        }

        return $create->json('id');
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return config('focal_point_applications.google_drive');
    }

    private function accessToken(): string
    {
        return Cache::remember('organisation_uploads.google_drive.access_token', 3000, function (): string {
            $response = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'client_id' => $this->config()['client_id'],
                'client_secret' => $this->config()['client_secret'],
                'refresh_token' => $this->config()['refresh_token'],
                'grant_type' => 'refresh_token',
            ]);

            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new RuntimeException('Google Drive authentication is unavailable.');
            }

            return $response->json('access_token');
        });
    }
}
