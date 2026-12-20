{{--
    The "Sign in with webid" button, with webid's mark, in the visitor's language:
    <x-webid::button />  ·  <x-webid::button return="/checkout" />  ·  <x-webid::button theme="light" />
    For a person signed in with the site's own password, <x-webid::button connect /> links their account with webid.
    Its look is inline, so it needs no stylesheet; give it a class="…" and plain to style it yourself.
    Once pressed it says so (a spinner and busy="…", "Connecting to webid…" by default) and takes no second press, until
    the visitor comes back to the page; a plain button has the same .webid-button-* parts to style.
--}}
@props(['return' => null, 'theme' => 'brand', 'plain' => false, 'connect' => false, 'busy' => null])
@php
    $label = $slot->isEmpty()
        ? ($connect
            ? (['hy' => 'Կապել webid-ի հետ', 'ru' => 'Привязать webid'][app()->getLocale()] ?? 'Connect webid')
            : (['hy' => 'Մուտք webid-ով', 'ru' => 'Войти через webid'][app()->getLocale()] ?? 'Sign in with webid'))
        : $slot;
    $busy ??= ['hy' => 'Միանում ենք webid-ին…', 'ru' => 'Соединяемся с webid…'][app()->getLocale()] ?? 'Connecting to webid…';
    $light = $theme === 'light';
    $style = $plain ? null : 'display:inline-flex;align-items:center;gap:10px;padding:10px 18px 10px 12px;border-radius:980px;'
        .'font:600 15px/1.2 system-ui,-apple-system,"Segoe UI",sans-serif;text-decoration:none;cursor:pointer;'
        .($light ? 'background:#fff;color:#1d1d1f;border:1px solid #d2d2d7;' : 'background:#0a66e8;color:#fff;border:0;');
@endphp
<a href="{{ route($connect ? 'webid.connect' : 'webid.login', array_filter(['return' => $return])) }}" data-webid-button {{ $attributes->merge(['class' => 'webid-button', 'style' => $style]) }}>
    {{-- webid's mark: the W; on the light button graphite and blue, on the blue one white. --}}
    <svg class="webid-button-mark" width="30" height="15" viewBox="11.5 21.2 61.5 31.3" aria-hidden="true" focusable="false" style="flex:none">
        <path d="M17.5 26 31.5 48.5M67.5 26 53.5 48.5" fill="none" stroke="{{ $light ? '#1d1d1f' : '#fff' }}" stroke-width="7.4" stroke-linecap="round"/>
        <path d="M31.5 48.5 42.5 26.5 53.5 48.5" fill="none" stroke="{{ $light ? '#0a66e8' : '#fff' }}" stroke-width="7.4" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>
    {{-- Shown in place of the mark and the words once the button is pressed (the script below). --}}
    <svg class="webid-button-spinner" width="30" height="18" viewBox="-6 0 30 18" aria-hidden="true" focusable="false" style="flex:none;display:none">
        <circle cx="9" cy="9" r="7" fill="none" stroke="currentColor" stroke-opacity=".3" stroke-width="2.4"/>
        <path d="M9 2a7 7 0 0 1 7 7" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/>
    </svg>
    <span class="webid-button-label">{{ $label }}</span>
    <span class="webid-button-busy" style="display:none">{{ $busy }}</span>
</a>
@once
<style>
.webid-button[aria-busy="true"]{cursor:progress!important;opacity:.9}
.webid-button[aria-busy="true"] .webid-button-mark,.webid-button[aria-busy="true"] .webid-button-label{display:none!important}
.webid-button[aria-busy="true"] .webid-button-busy{display:inline!important}
.webid-button[aria-busy="true"] .webid-button-spinner{display:block!important}
.webid-button-spinner path{transform-origin:9px 9px;animation:webid-button-spin .8s linear infinite}
@keyframes webid-button-spin{to{transform:rotate(360deg)}}
</style>
<script>
/* webid's button, once pressed: it says that the sign-in is on its way and takes no second press. Back on the page
   (the browser's Back, a page kept as it was left) it is itself again; so it is after 20 seconds with no answer. */
(function () {
    if (window.webidButtonBusy) return;
    window.webidButtonBusy = true;
    var idle = function (button) {
        clearTimeout(button.webidBusyTimer);
        button.removeAttribute('aria-busy');
        button.removeAttribute('aria-disabled');
    };
    document.addEventListener('click', function (event) {
        var button = event.target instanceof Element ? event.target.closest('[data-webid-button]') : null;
        if (!button) return;
        if (button.getAttribute('aria-busy') === 'true') {
            event.preventDefault();
            return;
        }
        // Opened elsewhere (a new tab or window), or stopped by the page: this page stays as it is.
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
            || (button.target && button.target !== '_self')) return;
        button.setAttribute('aria-busy', 'true');
        button.setAttribute('aria-disabled', 'true');
        button.webidBusyTimer = setTimeout(function () { idle(button); }, 20000);
    });
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('[data-webid-button][aria-busy="true"]').forEach(idle);
    });
})();
</script>
@endonce
