@extends('statamic::layout')
@section('title', 'Newsletter performance')
@section('content')
<div class="analytics-cp-header">
    <h1 class="analytics-cp-title">Newsletter performance</h1>
    <a class="btn" href="{{ cp_route('newsletter.analytics.index') }}">Analytics overview</a>
</div>
@if($organisations->isEmpty())
    <p>No active organisation is available for reporting.</p>
@else
    <form method="get" class="analytics-cp-filters mb-4">
        <label>Report scope
            <select name="scope" class="input-text" required>
                @foreach($organisations as $org)
                    <optgroup label="{{ $org->name }}">
                        <option value="organisation:{{ $org->id }}" @selected($selection === 'organisation:'.$org->id)>{{ $org->name }} · entire organisation</option>
                        @foreach($products->get($org->id, []) as $item)
                            <option value="product:{{ $item->id }}" @selected($selection === 'product:'.$item->id)>{{ $item->name }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
        </label>
        <label>Campaigns from <input class="input-text" type="date" name="from" value="{{ $from }}" required></label>
        <label>Through <input class="input-text" type="date" name="to" value="{{ $to }}" required></label>
        <button class="btn-primary">Apply filters</button>
    </form>
    @if($errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif

    <div class="analytics-cp-header">
        <h2 class="analytics-cp-card-title">{{ $organisation->name }} @if($product) / {{ $product->name }} @endif</h2>
        <a class="btn" href="{{ cp_route('newsletter.analytics.performance', ['scope' => $selection, 'from' => $from, 'to' => $to, 'format' => 'csv']) }}">Export report CSV</a>
    </div>
    <div class="analytics-cp-overview-row analytics-cp-overview-row-two">
        <section class="analytics-cp-card">
            <h2 class="analytics-cp-card-title">Campaign performance</h2>
            <p>{{ $from }} through {{ $to }} · {{ $timezone }} · Campaign send date</p>
            <table class="data-table">
                <thead><tr><th scope="col">Measure</th><th scope="col">Value</th></tr></thead>
                <tbody>
                @foreach($labels as $key => $label)
                    <tr><th scope="row">{{ $label }}</th><td>{{ $campaign[$key] }}</td></tr>
                @endforeach
                </tbody>
            </table>
            <p>Recipient rows include queued and skipped sends. Delivery rate uses recipient rows, open rate uses delivered rows, and click-to-open rate uses opened rows.</p>
        </section>
        <section class="analytics-cp-card">
            <h2 class="analytics-cp-card-title">Audience growth</h2>
            <p>As of {{ $asOf }} · {{ $timezone }}</p>
            <dl><dt>Ever joined</dt><dd>{{ $growth['joined'] }}</dd><dt>Currently eligible</dt><dd>{{ $growth['current'] }}</dd></dl>
            <table class="data-table">
                <thead><tr><th scope="col">Month</th><th scope="col">New joiners</th><th scope="col">Cumulative joined</th></tr></thead>
                <tbody>
                @foreach($growth['months'] as $month)
                    <tr><th scope="row">{{ $month['label'] }}</th><td>{{ $month['new'] }}</td><td>{{ $month['total_joined'] }}</td></tr>
                @endforeach
                </tbody>
            </table>
            <p>Each person counts once in the selected scope. The series covers the latest twelve calendar months, including the current month to date. {{ $product ? "This product’s public audiences are included." : "Organisation totals include public product audiences and private organisation audiences." }}</p>
        </section>
    </div>
@endif
@endsection
