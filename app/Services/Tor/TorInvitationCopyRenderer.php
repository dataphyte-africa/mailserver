<?php

namespace App\Services\Tor;

use App\Models\TorInvitation;
use Illuminate\Support\HtmlString;

class TorInvitationCopyRenderer
{
    public function render(TorInvitation $invitation, string $copy): HtmlString
    {
        $values = array_merge([
            'full_name' => $invitation->signer_name ?: $invitation->expected_name ?: 'Signer',
            'fullname' => $invitation->signer_name ?: $invitation->expected_name ?: 'Signer',
            'email' => $invitation->email,
            'organisation_name' => $invitation->flow->organisation->name,
            'tor_title' => $invitation->flow->title,
            'tor_link' => app(TorPublicUrlService::class)->signingUrl($invitation),
        ], $invitation->invitation_values ?? []);

        $rendered = $copy === strip_tags($copy) ? nl2br(e($copy), false) : $copy;
        $rendered = strtr($rendered, [
            ':full_name' => e($values['full_name']),
            ':organisation_name' => e($values['organisation_name']),
            ':tor_title' => e($values['tor_title']),
        ]);
        $rendered = preg_replace_callback('/\[([a-z0-9_]+)\]/i', function (array $match) use ($values, $invitation): string {
            $handle = strtolower($match[1]);
            $value = $values[$handle] ?? $match[0];
            $column = collect($invitation->flow->invitation_columns ?? [])->firstWhere('handle', $handle);

            if ($handle === 'tor_link' && filter_var($value, FILTER_VALIDATE_URL)) {
                return '<a href="'.e($value).'" style="color:#183a70;word-break:break-word;">Read and sign the ToR</a>';
            }

            // Existing TORs may have captured a URL in a Text column before Link
            // columns were introduced. A valid URL should still work for them.
            if (filter_var($value, FILTER_VALIDATE_URL)) {
                $escaped = e($value);

                return '<a href="'.$escaped.'" style="color:#183a70;word-break:break-word;">'.$escaped.'</a>';
            }

            return e($value);
        }, $rendered) ?? $rendered;

        $config = \HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed', 'h2,h3,p,ul,ol,li,strong,em,u,blockquote,a[href],br');

        return new HtmlString((new \HTMLPurifier($config))->purify($rendered));
    }

    /** @return array<int, array{label: string, url: string}> */
    public function linkFallbacks(TorInvitation $invitation): array
    {
        return collect($invitation->flow->invitation_columns ?? [])
            ->map(fn (array $column) => ['label' => $column['label'], 'url' => $invitation->invitation_values[$column['handle']] ?? null])
            ->filter(fn (array $link) => filter_var($link['url'], FILTER_VALIDATE_URL))
            ->values()
            ->all();
    }
}
