<?php

namespace App\Services\Tor;

use App\Models\TorFlow;
use App\Models\TorInvitation;
use Illuminate\Http\Request;

class TorInvitationTable
{
    public function columns(TorFlow $flow): array
    {
        $columns = [];
        foreach (['email' => 'Email', 'expected_name' => 'Full name', 'status' => 'Status', 'sent_at' => 'Sent', 'delivered_at' => 'Delivered', 'clicked_at' => 'Clicked', 'signed_at' => 'Signed'] as $key => $label) {
            $columns[$key] = ['label' => $label, 'path' => $key, 'type' => str_ends_with($key, '_at') ? 'date' : 'text'];
        }
        foreach ($flow->invitation_columns ?? [] as $column) {
            $handle = $column['handle'];
            if (! preg_match('/^[a-zA-Z0-9_]+$/', $handle)) continue;
            $columns['invite_'.$handle] = ['label' => $column['label'], 'path' => 'invitation_values->'.$handle, 'type' => $column['type'] ?? 'text'];
        }
        foreach ($flow->signerInputFields() as $field) {
            $handle = $field['handle'];
            if (! preg_match('/^[a-zA-Z0-9_]+$/', $handle)) continue;
            $type = $field['type'] ?? 'text';
            $parts = $type === 'bank_account' ? ['bank_name' => 'Bank', 'account_number' => 'Account number', 'account_name' => 'Account name'] : ['' => $field['label']];
            foreach ($parts as $part => $label) {
                $path = 'signer_field_values->'.$handle.($part ? '->'.$part : ($type === 'passport_photo' ? '->drive_url' : ''));
                $columns['field_'.$handle.($part ? '_'.$part : '')] = ['label' => $part ? $field['label'].' — '.$label : $label, 'path' => $path, 'type' => $type === 'passport_photo' ? 'link' : ($type === 'checkbox' ? 'checkbox' : 'text')];
            }
        }
        foreach (['ip_address' => 'IP address', 'latitude' => 'Latitude', 'longitude' => 'Longitude', 'location_accuracy' => 'Location accuracy (m)', 'location_captured_at' => 'Location captured'] as $key => $label) {
            if ($key !== 'ip_address' && ! $flow->collect_signer_location) continue;
            $columns[$key] = ['label' => $label, 'path' => $key, 'type' => str_ends_with($key, '_at') ? 'date' : 'text'];
        }

        return $columns;
    }

    public function data(TorFlow $flow, Request $request): array
    {
        $columns = $this->columns($flow);
        $requested = $request->input('columns', ['email', 'status', 'sent_at', 'delivered_at', 'clicked_at', 'signed_at']);
        $visible = array_values(array_intersect(is_array($requested) ? $requested : [], array_keys($columns)));
        if ($visible === []) $visible = ['email'];
        $sort = $request->input('sort', 'created_at');
        if (! is_string($sort) || (! isset($columns[$sort]) && ! in_array($sort, ['created_at', 'action'], true))) $sort = 'created_at';
        $direction = $request->input('direction') === 'asc' ? 'asc' : 'desc';
        $query = $flow->invitations();
        $filter = in_array($request->input('filter'), ['unsigned', 'signed'], true) ? $request->input('filter') : 'all';
        if ($filter === 'unsigned') $query->whereNotIn('status', ['signed', 'revoked'])->whereNull('signed_at');
        if ($filter === 'signed') $query->where('status', 'signed');
        if ($sort === 'action') {
            $query->orderByRaw("CASE WHEN status = 'signed' THEN 1 ELSE 0 END ".$direction);
        } else {
            $query->orderBy($columns[$sort]['path'] ?? 'created_at', $direction);
        }
        $invitations = $query->orderBy('id')->paginate(50)->withQueryString();

        return compact('columns', 'visible', 'sort', 'direction', 'invitations', 'filter');
    }

    public function value(TorInvitation $invitation, array $column): string
    {
        $value = data_get($invitation, str_replace('->', '.', $column['path']));
        if ($column['type'] === 'date') return $value?->format('d M Y, H:i') ?? '—';
        if ($column['type'] === 'checkbox') return $value === null ? '—' : ($value ? 'Yes' : 'No');

        return is_scalar($value) && (string) $value !== '' ? (string) $value : '—';
    }
}
