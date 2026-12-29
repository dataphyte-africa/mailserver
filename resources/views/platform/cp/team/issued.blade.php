@extends('statamic::layout')
@section('title', 'Invitation code')
@section('content')
<h1>Invitation code</h1>
<p>Share this code privately with the recipient. They can sign in and enter it at <a href="{{ route('team.workspace') }}">{{ route('team.workspace') }}</a> within 48 hours.</p>
<code>{{ $token }}</code>
<p>If the recipient needs a sign-in, a super administrator can review this invitation in Operator Access and provide a separate account activation link.</p>
@endsection
