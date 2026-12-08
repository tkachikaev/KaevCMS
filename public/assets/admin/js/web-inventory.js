(() => {
    'use strict';

    const initialize = () => {
        const form = document.querySelector('[data-inventory-grant]');
        if (!(form instanceof HTMLFormElement)) return;
        const input = form.querySelector('[data-inventory-search]');
        const item = form.querySelector('[data-inventory-item]');
        const results = form.querySelector('[data-inventory-results]');
        const icon = form.querySelector('[data-inventory-icon]');
        const submit = form.querySelector('[data-inventory-submit]');
        if (!input || !item || !results || !icon || !submit) return;
        const events = new AbortController();
        const options = { signal: events.signal };
        let request = null;
        let timer = null;
        let generation = 0;
        let matches = [];
        let active = -1;

        const close = () => {
            results.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        };
        const cancel = () => {
            generation++;
            window.clearTimeout(timer);
            request?.abort();
            close();
        };
        const setDisabled = (disabled) => {
            submit.disabled = disabled;
            submit.classList.toggle('disabled', disabled);
        };
        const clearSelection = () => {
            item.value = '';
            icon.replaceChildren();
            icon.hidden = true;
            setDisabled(true);
            input.setCustomValidity(form.dataset.selectItem ?? '');
        };
        const select = (match) => {
            cancel();
            item.value = String(match.id);
            input.value = match.name + ' · ID ' + match.id;
            input.setCustomValidity('');
            icon.replaceChildren();
            if (match.icon) {
                const image = new Image(32, 32);
                image.src = match.icon;
                image.alt = '';
                icon.append(image);
            } else {
                icon.textContent = match.name.slice(0, 1).toUpperCase();
            }
            icon.hidden = false;
            setDisabled(false);
            form.elements.namedItem('amount')?.focus();
        };
        const message = (value) => {
            const row = document.createElement('li');
            row.className = 'shop-item-search-empty';
            row.textContent = value;
            results.replaceChildren(row);
            matches = [];
            results.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        };
        const render = (items) => {
            matches = items.filter((match) => Number.isInteger(match.id) && match.id > 0 && match.id <= 2147483647 && typeof match.name === 'string').slice(0, 12);
            if (!matches.length) {
                message(form.dataset.noMatches ?? '');
                return;
            }
            results.replaceChildren();
            matches.forEach((match, index) => {
                const row = document.createElement('li');
                row.id = 'inventory-search-option-' + index;
                row.setAttribute('role', 'option');
                row.setAttribute('aria-selected', 'false');
                row.dataset.index = String(index);
                if (match.icon) {
                    const image = new Image(32, 32);
                    image.src = match.icon;
                    image.alt = '';
                    row.append(image);
                }
                const label = document.createElement('span');
                label.textContent = match.name;
                const id = document.createElement('small');
                id.textContent = 'ID ' + match.id;
                row.append(label, id);
                results.append(row);
            });
            active = -1;
            results.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        };
        const search = async (value, version) => {
            request = new AbortController();
            try {
                const url = new URL(form.dataset.catalogueUrl, window.location.href);
                url.searchParams.set('q', value);
                const response = await fetch(url, {
                    credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: request.signal,
                });
                if (!response.ok) throw new Error('catalogue_failed');
                const payload = await response.json();
                if (version === generation && form.isConnected) render(Array.isArray(payload.items) ? payload.items : []);
            } catch (error) {
                if (error.name !== 'AbortError' && version === generation && form.isConnected) message(form.dataset.searchError ?? '');
            }
        };
        input.addEventListener('input', () => {
            cancel();
            clearSelection();
            const value = input.value.trim();
            if (!value || value.length > 100 || (!/^\d+$/.test(value) && value.length < 2)) return;
            const version = generation;
            timer = window.setTimeout(() => search(value, version), 250);
        }, options);
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                cancel();
                return;
            }
            if (results.hidden || !matches.length) return;
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                active = active < 0
                    ? (event.key === 'ArrowDown' ? 0 : matches.length - 1)
                    : (active + (event.key === 'ArrowDown' ? 1 : matches.length - 1)) % matches.length;
                [...results.children].forEach((row, index) => row.setAttribute('aria-selected', index === active ? 'true' : 'false'));
                const row = results.children[active];
                input.setAttribute('aria-activedescendant', row.id);
                row.scrollIntoView({ block: 'nearest' });
            } else if (event.key === 'Enter' && active >= 0) {
                event.preventDefault();
                select(matches[active]);
            }
        }, options);
        results.addEventListener('click', (event) => {
            const row = event.target instanceof Element ? event.target.closest('[data-index]') : null;
            const match = row ? matches[Number(row.dataset.index)] : null;
            if (match) select(match);
        }, options);
        document.addEventListener('click', (event) => {
            if (!form.contains(event.target)) cancel();
        }, options);
        form.addEventListener('submit', (event) => {
            if (!item.value) {
                event.preventDefault();
                input.reportValidity();
                return;
            }
            cancel();
            setDisabled(true);
        }, options);
        if (!item.value) {
            clearSelection();
            const value = input.value.trim();
            if (value) search(value, generation);
            input.focus({ preventScroll: true });
        } else {
            setDisabled(false);
            form.elements.namedItem('amount')?.focus({ preventScroll: true });
        }

        return () => {
            cancel();
            events.abort();
        };
    };

    if (window.KaevCMSAdmin?.registerPage) {
        window.KaevCMSAdmin.registerPage('web-inventory', initialize);
    } else {
        initialize();
    }
})();
