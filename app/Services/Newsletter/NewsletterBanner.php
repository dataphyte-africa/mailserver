<?php

namespace App\Services\Newsletter;

use App\Models\Organisation;
use App\Models\Product;
use Illuminate\Support\Facades\Storage;

class NewsletterBanner
{
    public function defaultUrl(?Product $product, ?Organisation $organisation): ?string
    {
        foreach ([$product?->banner_path, $organisation?->banner_path] as $path) {
            if ($path && ($url = $this->availableUrl(url(Storage::disk('public')->url($path))))) {
                return $url;
            }
        }

        return null;
    }

    public function linkUrl(mixed $value): ?string
    {
        if (! is_string($value) || ! filter_var($value, FILTER_VALIDATE_URL)) {
            return null;
        }

        return strtolower((string) parse_url($value, PHP_URL_SCHEME)) === 'https' ? $value : null;
    }

    public function imageUrl(mixed $value): ?string
    {
        return $this->availableUrl($this->linkUrl($value));
    }

    public function availableUrl(?string $url): ?string
    {
        if (! $url || parse_url($url, PHP_URL_HOST) !== parse_url(config('app.url'), PHP_URL_HOST)) {
            return $url;
        }
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        if (! str_starts_with($path, '/storage/')) {
            return $url;
        }
        $relative = substr($path, strlen('/storage/'));
        if (in_array('..', explode('/', $relative), true)) {
            return null;
        }
        $disk = Storage::disk('public');
        if (! $disk->exists($relative)) {
            return null;
        }
        // A changed file receives a fresh URL, including after a cached 404.
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $query['v'] = $disk->lastModified($relative).'-'.$disk->size($relative);

        return strtok($url, '?#').'?'.http_build_query($query);
    }
}
