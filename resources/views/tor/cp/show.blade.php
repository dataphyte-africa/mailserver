@extends('statamic::layout')

@section('title', $flow->title)

@section('content')
@include('tor.cp._styles')
<div class="tor-shell tor-manage-shell">
    <a class="tor-back" href="{{ cp_route('tor-flows.index') }}">← Back to TOR Signing</a>

    <header class="tor-manage-header">
        <div>
            <p class="tor-eyebrow">TOR signing flow</p>
            <h1 class="tor-page-title">{{ $flow->title }}</h1>
            <div class="tor-manage-meta"><span>{{ $flow->organisation->name }}</span><span aria-hidden="true">•</span><span class="tor-badge {{ $flow->acceptsSignatures() ? 'tor-badge-active' : 'tor-badge-draft' }}">{{ $flow->deadlineHasPassed() ? 'Signing closed' : ($flow->signingHasNotOpened() ? 'Not open yet' : ucfirst($flow->status)) }}</span><span aria-hidden="true">•</span><span>{{ $flow->signing_opens_at ? 'Opens '.$flow->signing_opens_at->format('d M Y, H:i') : 'Open immediately' }}</span><span aria-hidden="true">•</span><span>{{ $flow->signing_deadline ? 'Closes '.$flow->signing_deadline->format('d M Y, H:i') : 'No closing date' }}</span><span aria-hidden="true">•</span><span>Last updated {{ $flow->updated_at?->format('d M Y, H:i') }}</span></div>
        </div>
        <div class="tor-header-actions">
            <a class="tor-secondary-button tor-edit-button" href="{{ cp_route('tor-flows.edit', $flow) }}">Edit TOR</a>
            @if($flow->canInviteSigners())
                <form method="POST" action="{{ cp_route('tor-flows.send', $flow) }}">@csrf<button class="tor-primary-button" {{ $pendingCount === 0 ? 'disabled' : '' }}>Send {{ $pendingCount ? $pendingCount.' unsent' : 'unsent' }} invitation{{ $pendingCount === 1 ? '' : 's' }}</button></form>
                <form method="POST" action="{{ cp_route('tor-flows.signer-register', $flow) }}">@csrf<input type="hidden" name="version" value="initial"><button class="tor-secondary-button" {{ $stats['authorised'] === 0 ? 'disabled title="Import signers before sending the register"' : '' }}>Send initial CSV</button></form>
                @if($stats['authorised'] === 0)<p class="tor-action-help">Import signers to enable delivery controls.</p>@endif
            @elseif($flow->status === 'active')
                <form method="POST" action="{{ cp_route('tor-flows.signer-register', $flow) }}">@csrf<input type="hidden" name="version" value="final"><button class="tor-primary-button">Send final updated CSV</button></form>
                <p class="tor-action-help">The signing deadline has passed. Edit the TOR to extend it.</p>
            @endif
        </div>
    </header>

    @if(session('success'))<div class="tor-notice" role="status">{{ session('success') }}</div>@endif
    @if($errors->has('signers_csv'))<div class="tor-notice tor-notice-error" role="alert"><strong>Signer import could not be completed.</strong><span>{{ $errors->first('signers_csv') }}</span></div>@endif
    @if($errors->has('signer.full_name') || $errors->has('signer.email'))<div class="tor-notice tor-notice-error" role="alert"><strong>Signer could not be added.</strong><span>{{ $errors->first('signer.full_name') ?: $errors->first('signer.email') }}</span></div>@endif
    @if(session('import_warning'))<div class="tor-notice tor-notice-error" role="alert"><strong>Some invitations were not sent.</strong><span>{{ session('import_warning') }}</span></div>@endif
    @if($importStatus)<div class="tor-notice {{ $importStatus['status'] === 'failed' ? 'tor-notice-error' : '' }}" role="status"><strong>{{ ucfirst($importStatus['status']) }} signer import{{ isset($importStatus['file_name']) ? ': '.$importStatus['file_name'] : '' }}.</strong><span>{{ $importStatus['processed'] ?? 0 }} row(s) processed, {{ $importStatus['invitations_queued'] ?? 0 }} invitation(s) queued{{ ($importStatus['skipped'] ?? 0) ? ', '.($importStatus['skipped']).' skipped' : '' }}{{ ($importStatus['failed'] ?? 0) ? ', '.($importStatus['failed']).' needing attention' : '' }}.</span>@if(! empty($importStatus['errors']))<span>{{ implode(' ', $importStatus['errors']) }}</span>@endif</div>@endif

    <section class="tor-manage-stats" aria-label="Invitation progress">
        <div class="tor-stat"><span class="tor-stat-value">{{ $stats['authorised'] }}</span><span class="tor-stat-label">Authorised signers</span></div>
        <div class="tor-stat"><span class="tor-stat-value">{{ $stats['delivered'] }}</span><span class="tor-stat-label">Delivered</span></div>
        <div class="tor-stat"><span class="tor-stat-value">{{ $stats['clicked'] }}</span><span class="tor-stat-label">Clicked</span></div>
        <div class="tor-stat"><span class="tor-stat-value">{{ $stats['signed'] }}</span><span class="tor-stat-label">Signed</span></div>
    </section>

    @if($flow->signerInputFields() !== [])
        <section class="tor-configured-fields" aria-label="Signer form fields">
            <div><p class="tor-eyebrow">Signing form</p><h2>Required signer fields</h2><p>These fields appear on each signer’s secure TOR page; they are separate from CSV import columns.</p></div>
            <div class="tor-configured-field-list">@foreach($flow->signerInputFields() as $field)<span class="tor-configured-field"><strong>{{ $field['label'] }}</strong><small>{{ str($field['type'])->replace('_', ' ')->title() }}{{ ! empty($field['required']) ? ' · Required' : ' · Optional' }}</small></span>@endforeach</div>
        </section>
    @endif

    <section class="tor-manage-grid">
        <div class="tor-import-stack">
            <form class="tor-import-card" method="POST" enctype="multipart/form-data" action="{{ cp_route('tor-flows.import', $flow) }}">@csrf
                <p class="tor-eyebrow">Step 1</p>
                <h2>Import authorised signers</h2>
                <p>Upload a CSV of people who can sign this TOR. The CSV and invitation emails are processed in the background, so this page stays responsive.</p>
                <label class="tor-csv-upload"><span>Signer CSV</span><span class="tor-file-picker"><span class="tor-file-button">Choose CSV file</span><span class="tor-file-name" data-csv-file-name aria-live="polite">No file selected</span><input class="tor-file-input" name="signers_csv" type="file" accept=".csv,text/csv" required onchange="this.closest('.tor-csv-upload').querySelector('[data-csv-file-name]').textContent = this.files[0] ? this.files[0].name : 'No file selected'" {{ ! $flow->canInviteSigners() ? 'disabled' : '' }}></span><small>Required columns: <code>full_name</code>, <code>email</code> (also accepts <code>Name</code> and <code>Email Address</code>).@foreach($flow->invitation_columns ?? [] as $column) {{ $loop->first ? ' Additional columns:' : '' }} <code>{{ $column['handle'] }}</code>{{ ! empty($column['required']) ? ' (required)' : '' }}.@endforeach</small></label>
                <div class="tor-import-footer"><span>{{ $flow->deadlineHasPassed() ? 'Extend the signing close date before importing signers.' : 'Use UTF-8 CSV. Duplicate emails update the existing unsigned signer record.' }}</span><button class="tor-secondary-button" type="submit" {{ ! $flow->canInviteSigners() ? 'disabled' : '' }}>Queue CSV import</button></div>
            </form>
            <form class="tor-manual-signer-card" method="POST" action="{{ cp_route('tor-flows.signers.store', $flow) }}">@csrf
                <p class="tor-eyebrow">Or add individually</p>
                <h2>Add one authorised signer</h2>
                <p>Add a person without preparing a CSV. Their unique signing link is queued by email immediately.</p>
                <div class="tor-manual-signer-grid">
                    <label><span>Full name <em>*</em></span><input class="tor-control" name="signer[full_name]" value="{{ old('signer.full_name') }}" required {{ ! $flow->canInviteSigners() ? 'disabled' : '' }}></label>
                    <label><span>Email address <em>*</em></span><input class="tor-control" type="email" name="signer[email]" value="{{ old('signer.email') }}" required {{ ! $flow->canInviteSigners() ? 'disabled' : '' }}></label>
                    @foreach($flow->invitation_columns ?? [] as $column)
                        <label><span>{{ $column['label'] }} @if(! empty($column['required']))<em>*</em>@endif</span><input class="tor-control" type="{{ ($column['type'] ?? 'text') === 'link' ? 'url' : 'text' }}" name="signer[values][{{ $column['handle'] }}]" value="{{ old('signer.values.'.$column['handle']) }}" @required(! empty($column['required'])) {{ ! $flow->canInviteSigners() ? 'disabled' : '' }}></label>
                    @endforeach
                </div>
                <div class="tor-manual-signer-actions"><span>{{ $flow->deadlineHasPassed() ? 'Extend the signing close date before adding signers.' : 'Required fields are marked with an asterisk.' }}</span><button class="tor-secondary-button" type="submit" {{ ! $flow->canInviteSigners() ? 'disabled' : '' }}>Add signer</button></div>
            </form>
        </div>
        <aside class="tor-send-card">
            <p class="tor-eyebrow">Step 2</p>
            <h2>Invitation delivery</h2>
            <p>Each valid import sends every unsigned signer their unique secure TOR link automatically. Delivery, link clicks, and completed signatures are tracked below.</p>
            <dl class="tor-send-list"><div><dt>Signing opens</dt><dd>{{ $flow->signing_opens_at ? $flow->signing_opens_at->format('d M Y, H:i') : 'Immediately' }}</dd></div><div><dt>Signing closes</dt><dd>{{ $flow->signing_deadline ? $flow->signing_deadline->format('d M Y, H:i') : 'No deadline' }}</dd></div><div><dt>Signing record</dt><dd>PDF + verification code</dd></div><div><dt>Completed copy</dt><dd>Signer and internal recipients</dd></div></dl>
        </aside>
    </section>

    <section class="tor-tracking-card" id="invitation-tracking">
        <header class="tor-tracking-header"><div><p class="tor-eyebrow">Signer activity</p><h2>Invitation tracking</h2><p>Monitor each signer from delivery through completion. Click a column heading to sort.</p></div><span class="tor-badge tor-badge-draft">{{ $invitations->total() }} total</span></header>
        <form method="GET" action="{{ cp_route('tor-flows.show', $flow) }}#invitation-tracking" class="tor-column-picker" style="padding-top:20px">
            <input type="hidden" name="sort" value="{{ $sort }}"><input type="hidden" name="direction" value="{{ $direction }}">@foreach($visible as $key)<input type="hidden" name="columns[]" value="{{ $key }}">@endforeach
            <label for="signer-filter">Show signers</label> <select id="signer-filter" name="filter"><option value="all" @selected($filter === 'all')>All signers</option><option value="unsigned" @selected($filter === 'unsigned')>Not signed</option><option value="signed" @selected($filter === 'signed')>Signed</option></select> <button class="tor-secondary-button" type="submit">Apply filter</button>
        </form>
        <form id="tor-bulk-reminders" method="POST" action="{{ cp_route('tor-flows.reminders', $flow) }}" class="tor-column-picker">@csrf
            <label for="reminder-selection">Resend invitations to</label> <select id="reminder-selection" name="selection"><option value="selected">Selected signers on this page</option>@if($filter === 'unsigned')<option value="all_unsigned">All {{ $invitations->total() }} unsigned signers across all pages</option>@endif</select>
            <button type="submit" class="tor-secondary-button" @disabled(! $flow->canInviteSigners())>Queue resend</button>
            <p style="font-size:12px;margin-top:8px">Use the first checkbox to select this page. Filter to Not signed to select all unsigned signers across every page. Already queued invitations are skipped.</p>
        </form>
        @if($errors->has('invitations') || $errors->has('selection'))<p class="tor-column-picker" role="alert">{{ $errors->first('invitations') ?: $errors->first('selection') }}</p>@endif
        <details class="tor-column-picker"><summary>Choose columns ({{ count($visible) }} shown)</summary><form method="GET" action="{{ cp_route('tor-flows.show', $flow) }}#invitation-tracking"><input type="hidden" name="filter" value="{{ $filter }}"><input type="hidden" name="sort" value="{{ $sort }}"><input type="hidden" name="direction" value="{{ $direction }}"><div class="tor-column-options">@foreach($columns as $key => $column)<label><input type="checkbox" name="columns[]" value="{{ $key }}" @checked(in_array($key, $visible, true))> {{ $column['label'] }}</label>@endforeach</div><button type="submit" class="tor-secondary-button">Apply columns</button> <a href="{{ cp_route('tor-flows.show', $flow) }}#invitation-tracking">Reset</a></form></details>
        <div class="tor-table-wrap" tabindex="0" role="region" aria-label="Signer invitation table"><table class="tor-table tor-tracking-table"><thead><tr><th><input type="checkbox" aria-label="Select all eligible signers on this page" onchange="document.querySelectorAll('[data-reminder-row]').forEach(input => input.checked = this.checked)"></th>@foreach($visible as $key)<th aria-sort="{{ $sort === $key ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}"><a href="{{ cp_route('tor-flows.show', $flow).'?'.http_build_query(['filter' => $filter, 'columns' => $visible, 'sort' => $key, 'direction' => $sort === $key && $direction === 'asc' ? 'desc' : 'asc']).'#invitation-tracking' }}">{{ $columns[$key]['label'] }} <span aria-hidden="true">{{ $sort === $key ? ($direction === 'asc' ? '↑' : '↓') : '↕' }}</span></a></th>@endforeach<th class="tor-action-column" aria-sort="{{ $sort === 'action' ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}"><a href="{{ cp_route('tor-flows.show', $flow).'?'.http_build_query(['filter' => $filter, 'columns' => $visible, 'sort' => 'action', 'direction' => $sort === 'action' && $direction === 'asc' ? 'desc' : 'asc']).'#invitation-tracking' }}">Action <span aria-hidden="true">{{ $sort === 'action' ? ($direction === 'asc' ? '↑' : '↓') : '↕' }}</span></a></th></tr></thead><tbody>
        @forelse($invitations as $invitation)
            <tr><td>@if(! $invitation->isComplete() && $invitation->signed_at === null && ! in_array($invitation->status, ['revoked', 'queued'], true))<input type="checkbox" form="tor-bulk-reminders" name="invitations[]" value="{{ $invitation->id }}" data-reminder-row aria-label="Select {{ $invitation->email }}">@endif</td>@foreach($visible as $key)@php($value = app(\App\Services\Tor\TorInvitationTable::class)->value($invitation, $columns[$key]))<td>@if($key === 'status')<span class="tor-badge {{ $invitation->status === 'signed' ? 'tor-badge-complete' : ($invitation->status === 'clicked' ? 'tor-badge-active' : 'tor-badge-draft') }}">{{ ucfirst($value) }}</span>@elseif($columns[$key]['type'] === 'link' && preg_match('/^https?:\/\//i', $value) && filter_var($value, FILTER_VALIDATE_URL))<a href="{{ $value }}" target="_blank" rel="noopener noreferrer">{{ $value }}</a>@else{{ $value }}@endif</td>@endforeach<td class="tor-action-column">@if(! $invitation->isComplete())<form method="POST" action="{{ cp_route('tor-flows.send', $flow) }}">@csrf<input type="hidden" name="invitation" value="{{ $invitation->id }}"><button class="tor-table-action">Resend</button></form>@else<span class="tor-complete-label">Complete</span>@endif</td></tr>
        @empty
            <tr><td colspan="{{ count($visible) + 2 }}"><div class="tor-table-empty"><strong>No matching signers on this page</strong><span>Change the filter or import authorised signers.</span></div></td></tr>
        @endforelse
        </tbody></table></div>
        <footer class="tor-tracking-pagination"><span>{{ $invitations->firstItem() ?? 0 }}–{{ $invitations->lastItem() ?? 0 }} of {{ $invitations->total() }} signers · 50 per page</span><nav aria-label="Signer pages">@if($invitations->onFirstPage())<span>Previous</span>@else<a href="{{ $invitations->previousPageUrl() }}#invitation-tracking">Previous</a>@endif <span>Page {{ $invitations->currentPage() }} of {{ $invitations->lastPage() }}</span> @if($invitations->hasMorePages())<a href="{{ $invitations->nextPageUrl() }}#invitation-tracking">Next</a>@else<span>Next</span>@endif</nav></footer>
    </section>
</div>
@endsection
