<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Confirm unsubscribe · {{ $organisation->name }}</title>
    <link rel="stylesheet" href="{{ asset('css/newsletter-preferences.css') }}">
</head>
<body><main class="preference-shell preference-result"><div class="preference-result-content">
    <h1>Stop all newsletter mail from {{ $organisation->name }}?</h1>
    <p>This includes private audience mail. Essential messages such as application receipts may still be sent.</p>
    <form method="post" action="{{ $confirmUrl }}">
        @csrf
        <input type="hidden" name="organisation_opt_out" value="1">
        <button class="preference-submit" type="submit">Confirm unsubscribe</button>
    </form>
    <a href="{{ $preferencesUrl }}">Keep my subscriptions</a>
</div></main></body></html>
