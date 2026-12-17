(() => {
    'use strict';

    // Livewire navigation retains the original document CSP. Registration requires
    // a full document load both when entering and when leaving the challenge page.
    const registrationPath = url => /\/register\/?$/.test(url.pathname);
    const initialRegistration = registrationPath(new URL(window.location.href))
        || document.querySelector('[data-turnstile-test-page]') !== null;
    document.addEventListener('livewire:navigate', event => {
        if (!event.detail?.url) return;
        const target = new URL(event.detail.url, window.location.href);
        if (!registrationPath(target) && !initialRegistration) return;
        event.preventDefault();
        if (target.href === window.location.href) window.location.reload();
        else window.location.assign(target.href);
    }, true);

    const mount = () => {
        const widget = document.querySelector('[data-registration-turnstile]');
        if (!widget || widget.dataset.started) return;
        widget.dataset.started = '1';
        const showError = () => {
            if (widget.querySelector('[data-turnstile-error]')) return;
            const error = document.createElement('p');
            error.className = 'auth-info';
            error.dataset.turnstileError = '';
            error.setAttribute('role', 'alert');
            error.textContent = widget.dataset.failed;
            widget.appendChild(error);
        };
        const script = document.createElement('script');
        script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
        script.async = true;
        script.onerror = showError;
        script.onload = () => {
            if (!window.turnstile) {
                showError();
                return;
            }
            window.turnstile.ready(() => {
                if (!widget.isConnected) return;
                try {
                    window.turnstile.render(widget, {
                        sitekey: widget.dataset.sitekey,
                        action: widget.dataset.action,
                        cData: widget.dataset.cdata,
                        language: widget.dataset.language,
                        theme: document.documentElement.dataset.adminColorScheme
                            || document.documentElement.dataset.siteScheme || widget.dataset.theme || 'auto',
                        size: widget.clientWidth < 300 ? 'compact' : 'flexible',
                        'error-callback': showError,
                        'refresh-expired': 'auto',
                        callback: () => widget.querySelector('[data-turnstile-error]')?.remove(),
                    });
                } catch {
                    showError();
                }
            });
        };
        document.head.appendChild(script);
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount);
    else mount();

    window.addEventListener('pageshow', event => {
        if (event.persisted && document.querySelector('[data-registration-turnstile]')) window.location.reload();
    });
})();
