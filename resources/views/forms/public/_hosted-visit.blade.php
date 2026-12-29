@if($visitToken)
    <input type="hidden" name="_hosted_visit" value="{{ $visitToken }}">
    <script>
        (() => {
            const form = document.currentScript.closest('form');
            form.addEventListener('input', () => {
                const body = new URLSearchParams({
                    _token: form.elements._token.value,
                    _hosted_visit: form.elements._hosted_visit.value
                });
                fetch(@js(route('product-forms.public.start', ['form' => $form->slug], false)), {
                    method: 'POST', body, keepalive: true
                }).catch(() => {});
            }, {once: true});
        })();
    </script>
@endif
