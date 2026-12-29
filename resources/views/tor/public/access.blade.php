<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ $torFlow->title }}</title><style>body{font-family:system-ui;background:#f5f7f8;color:#17212b}.box{max-width:520px;margin:8vh auto;background:#fff;padding:32px;border-radius:10px}input{box-sizing:border-box;width:100%;padding:11px;margin:10px 0 18px}button{background:#123c52;color:#fff;border:0;padding:12px 18px;border-radius:5px}.notice{background:#eef4ff;border:1px solid #c9daf5;border-radius:6px;color:#244364;padding:12px}</style></head><body><main class="box"><h1>{{ $torFlow->title }}</h1><p>{{ $torFlow->organisation->name }}</p>
@if(session('success'))
    <p>{{ session('success') }}</p>
@else
    @if($signingUnavailableMessage)
        <p class="notice">{{ $signingUnavailableMessage }}</p>
    @endif
    <p>Enter your approved email address. We will send your personal signing link.</p>
    <form method="POST" action="{{ route('tor.public.access.request', $torFlow) }}">
        @csrf
        <label>Email address<input type="email" name="email" required autocomplete="email"></label>
        <button>Send my signing link</button>
    </form>
@endif
</main></body></html>
