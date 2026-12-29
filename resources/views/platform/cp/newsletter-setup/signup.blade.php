@php
    $signupForms = app(\App\Services\Forms\PrimarySignupForm::class);
    $eligible = $signupForms->eligible($organisation);
    $primary = $signupForms->recommended($organisation, $eligible);
@endphp
<section class="card mb-4">
    <h3>Organisation signup form</h3>
    @error('form_id')<p role="alert">{{ $message }}</p>@enderror
    @if($primary)
        <a href="{{ app(\App\Services\Forms\ProductFormService::class)->hostedPageUrl($primary) }}">{{ $primary->name }}</a>
    @elseif($eligible->isEmpty() && $canManage)
        <a href="{{ cp_route('subscription-forms.create', ['organisation_id' => $organisation->id]) }}">Create signup form</a>
    @elseif(! $canManage)
        <p>Ask an organisation admin to {{ $eligible->isEmpty() ? 'publish' : 'select' }} the primary signup form.</p>
    @endif
    @if($eligible->count() > 1 && $canManage)
        <form method="POST" action="{{ cp_route('newsletter-setup.primary-form', $organisation) }}" class="mt-2">
            @csrf @method('PUT')
            <label for="signup-form-{{ $organisation->id }}">Choose primary form</label>
            <select id="signup-form-{{ $organisation->id }}" name="form_id" required>
                <option value="">Select a signup form</option>
                @foreach($eligible as $form)
                    <option value="{{ $form->id }}" @selected($primary?->is($form))>{{ $form->name }}</option>
                @endforeach
            </select>
            <button class="btn" type="submit">Save primary form</button>
        </form>
    @endif
</section>
