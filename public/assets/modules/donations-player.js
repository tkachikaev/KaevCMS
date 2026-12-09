(() => {
    'use strict';
    const initialized = new WeakMap();
    const format = (minor, exponent) => {
        const factor = 10n ** BigInt(exponent);
        return `${minor / factor}${exponent ? `.${String(minor % factor).padStart(exponent, '0')}` : ''}`;
    };
    const readBonusRules = option => {
        try {
            const rules = JSON.parse(option?.dataset.bonusRules ?? '[]');
            if (!Array.isArray(rules) || rules.length > 100) return [];
            return rules.filter(rule => rule && Number.isSafeInteger(rule.threshold_minor) && rule.threshold_minor > 0
                && Number.isInteger(rule.percent) && rule.percent >= 1 && rule.percent <= 100)
                .sort((a, b) => a.threshold_minor - b.threshold_minor);
        } catch { return []; }
    };
    const initializeCalculator = root => {
        const form = root.querySelector('[data-testid="donations-quote-form"]');
        if (!form || initialized.has(root) || typeof BigInt !== 'function') return;
        const coins = form.elements.namedItem('coins');
        const currency = form.elements.namedItem('currency');
        const slider = form.querySelector('[type="range"]');
        const result = root.querySelector('[data-testid="donations-quote-result"]');
        const error = root.querySelector('[data-testid="donations-quote-error"]');
        const total = result.querySelector('[data-donations-total]');
        const receive = result.querySelector('[data-donations-receive]');
        const breakdown = result.querySelector('[data-donations-breakdown]');
        const bonusLine = result.querySelector('[data-donations-bonus]');
        const bonusText = result.querySelector('[data-donations-bonus-text]');
        const nextBonus = result.querySelector('[data-donations-next-bonus]');
        const order = root.querySelector('[data-testid="donations-create-order"]');
        const orderButton = order?.querySelector('[type="submit"]');
        const submitError = order?.querySelector('[data-donations-submit-error]');
        const providers = [...(order?.querySelectorAll('[data-donations-provider]') ?? [])];
        const label = orderButton?.textContent;
        let busy = false;
        let quotedTotal = '';
        let quotedPercent = 0;
        let quotedBonus = 0;
        let revisedQuote = null;
        let submittedSelection = '';
        let submission = 0;
        let activeRequest;
        const selectionKey = () => [coins.value, currency.value, order?.elements.namedItem('provider')?.value ?? ''].join('|');
        const coinLabel = amount => {
            const russian = document.documentElement.lang.startsWith('ru');
            const plural = russian ? (amount % 100 >= 11 && amount % 100 <= 14 ? 'many' : (amount % 10 === 1 ? 'one' : (amount % 10 >= 2 && amount % 10 <= 4 ? 'few' : 'many'))) : (amount === 1 ? 'one' : 'many');
            const name = receive.dataset[plural] || (russian ? { one: 'монета', few: 'монеты', many: 'монет' }[plural] : (amount === 1 ? 'coin' : 'coins'));
            return new Intl.NumberFormat(document.documentElement.lang).format(amount) + ' ' + name;
        };
        const refresh = () => {
            const option = currency.selectedOptions[0];
            const count = coins.value;
            const validCoins = /^[1-9][0-9]{0,6}$/.test(count) && coins.checkValidity();
            const exponent = Number(option?.dataset.exponent);
            const price = option?.dataset.priceMinor ?? '';
            const validCurrency = /^[A-Z]{3}$/.test(option?.value ?? '') && /^[1-9][0-9]{0,8}$/.test(price)
                && Number.isInteger(exponent) && exponent >= 0 && exponent <= 4;
            const valid = validCoins && validCurrency;
            coins.setAttribute('aria-invalid', String(!validCoins));
            error.hidden = valid;
            error.textContent = valid ? '' : (validCoins ? error.dataset.invalidCurrency : error.dataset.invalidCoins);
            for (const row of providers) {
                row.hidden = !row.dataset.currencies.split(',').includes(option?.value);
                const input = row.querySelector('input');
                input.disabled = row.hidden || busy;
                if (row.hidden) input.checked = false;
            }
            if (providers.length && !providers.some(row => !row.hidden && row.querySelector('input').checked)) {
                const first = providers.find(row => !row.hidden);
                if (first) first.querySelector('input').checked = true;
            }
            if (order) {
                orderButton.disabled = busy || !valid || !providers.some(row => !row.hidden && row.querySelector('input').checked);
                order.elements.namedItem('coins').value = valid ? count : '';
                order.elements.namedItem('currency').value = valid ? option.value : '';
            }
            result.hidden = false;
            quotedTotal = '';
            quotedPercent = 0;
            quotedBonus = 0;
            if (bonusLine) bonusLine.hidden = true;
            if (nextBonus) nextBonus.hidden = true;
            if (revisedQuote && revisedQuote.selection !== selectionKey()) revisedQuote = null;
            if (!valid) {
                total.textContent = '—';
                receive.textContent = '—';
                breakdown.textContent = '';
                return false;
            }
            slider.value = count;
            const span = Number(slider.max) - Number(slider.min);
            slider.style.setProperty('--donations-progress', `${span ? (Number(count) - Number(slider.min)) / span * 100 : 100}%`);
            const quotePrice = revisedQuote?.price ?? price;
            const quoteExponent = revisedQuote?.exponent ?? exponent;
            quotedTotal = String(BigInt(quotePrice) * BigInt(count));
            total.textContent = `${format(BigInt(quotedTotal), quoteExponent)} ${option.value}`;
            const amount = Number(count);
            const rules = readBonusRules(option);
            const achieved = rules.filter(rule => BigInt(rule.threshold_minor) <= BigInt(quotedTotal)).at(-1);
            quotedPercent = achieved?.percent ?? 0;
            quotedBonus = Number(BigInt(count) * BigInt(quotedPercent) / 100n);
            // Existing orders can retain older terms; use the exact server quote
            // only for the selection that received the conflict response.
            if (revisedQuote) {
                quotedPercent = revisedQuote.percent;
                quotedBonus = revisedQuote.bonus;
            }
            receive.textContent = coinLabel(amount + quotedBonus);
            if (bonusLine && bonusText && quotedBonus > 0) {
                bonusText.textContent = bonusLine.dataset.template.replace(/:percent|:bonus/g, field => field === ':percent' ? String(quotedPercent) : coinLabel(quotedBonus));
                bonusLine.hidden = false;
            }
            let next = null;
            for (const rule of rules) {
                if (BigInt(rule.threshold_minor) <= BigInt(quotedTotal)) continue;
                const countAtThreshold = (BigInt(rule.threshold_minor) + BigInt(price) - 1n) / BigInt(price);
                if (countAtThreshold > BigInt(coins.max)) break;
                const payment = countAtThreshold * BigInt(price);
                const reached = rules.filter(candidate => BigInt(candidate.threshold_minor) <= payment).at(-1);
                if (reached && reached.percent > quotedPercent && countAtThreshold * BigInt(reached.percent) / 100n > 0n) {
                    next = { payment, percent: reached.percent };
                    break;
                }
            }
            if (nextBonus && next && !revisedQuote) {
                nextBonus.textContent = nextBonus.dataset.template.replace(/:percent|:amount/g, field => field === ':percent' ? String(next.percent) : format(next.payment, exponent) + ' ' + option.value);
                nextBonus.hidden = false;
            }
            if (order) {
                for (const [name, value] of Object.entries({quoted_total_minor: quotedTotal, quoted_bonus_percent: quotedPercent, quoted_bonus_coins: quotedBonus})) {
                    const field = order.elements.namedItem(name);
                    if (field) field.value = String(value);
                }
            }
            breakdown.textContent = breakdown.dataset.template.replace(/:coins|:price|:currency/g, key => ({
                ':coins': count, ':price': format(BigInt(quotePrice), quoteExponent), ':currency': option.value,
            })[key]);
            return true;
        };
        const setBusy = value => {
            busy = value;
            coins.disabled = value;
            currency.disabled = value;
            slider.disabled = value;
            if (order) {
                order.setAttribute('aria-busy', String(value));
                orderButton.textContent = value ? order.dataset.pending : label;
            }
            refresh();
        };
        const input = event => {
            if (event.target === slider) coins.value = slider.value;
            if (submitError) submitError.hidden = true;
            refresh();
        };
        form.addEventListener('input', input);
        form.addEventListener('change', input);
        form.addEventListener('submit', event => { event.preventDefault(); refresh(); });
        order?.addEventListener('change', refresh);
        order?.addEventListener('submit', async event => {
            event.preventDefault();
            if (busy) return;
            if (!refresh()) { coins.focus(); return; }
            if (orderButton.disabled) return;
            const selection = selectionKey();
            if (submittedSelection && submittedSelection !== selection) {
                order.elements.namedItem('request_key').value = crypto.randomUUID();
            }
            submittedSelection = selection;
            const data = new FormData(order);
            const submittedAmount = format(BigInt(quotedTotal), revisedQuote?.exponent ?? Number(currency.selectedOptions[0].dataset.exponent));
            data.set('quoted_total_minor', quotedTotal);
            data.set('quoted_bonus_percent', String(quotedPercent));
            data.set('quoted_bonus_coins', String(quotedBonus));
            submitError.hidden = true;
            setBusy(true);
            const currentSubmission = ++submission;
            const controller = new AbortController();
            activeRequest = controller;
            const timeout = setTimeout(() => controller.abort(), 20000);
            let redirecting = false;
            try {
                const response = await fetch(order.dataset.topupUrl, {
                    method: 'POST', body: data, credentials: 'same-origin', cache: 'no-store',
                    signal: controller.signal,
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!response.headers.get('Content-Type')?.includes('application/json')) throw new Error(order.dataset.failed);
                const payload = await response.json();
                if (!root.isConnected || currentSubmission !== submission) return;
                if (response.status === 409 && payload.quote) {
                    const option = currency.selectedOptions[0];
                    const quote = payload.quote;
                    if (quote.currency_code !== option.value || quote.coins !== Number(coins.value)
                        || !Number.isSafeInteger(quote.unit_price_minor) || quote.unit_price_minor < 1 || quote.unit_price_minor > 999999999
                        || !Number.isInteger(quote.exponent) || quote.exponent < 0 || quote.exponent > 4
                        || !Number.isInteger(quote.bonus_percent) || quote.bonus_percent < 0 || quote.bonus_percent > 100
                        || !Number.isInteger(quote.bonus_coins) || quote.bonus_coins !== Number(BigInt(coins.value) * BigInt(quote.bonus_percent) / 100n)
                        || quote.total_minor !== quote.unit_price_minor * Number(coins.value)
                        || quote.total_coins !== Number(coins.value) + quote.bonus_coins) throw new Error(order.dataset.failed);
                    if (payload.existing_order === false) {
                        option.dataset.priceMinor = String(quote.unit_price_minor);
                        option.dataset.exponent = String(quote.exponent);
                    }
                    if (Array.isArray(payload.bonus_rules)) option.dataset.bonusRules = JSON.stringify(payload.bonus_rules);
                    revisedQuote = { selection, price: quote.unit_price_minor, exponent: quote.exponent, percent: quote.bonus_percent, bonus: quote.bonus_coins };
                    throw new Error(payload.message);
                }
                if (!response.ok) throw new Error(Object.values(payload.errors ?? {}).flat()[0] || payload.message || order.dataset.failed);
                // Accept only the reviewed adapter selected in this form. The server
                // creates and validates immutable checkout terms before returning them.
                const provider = order.elements.namedItem('provider').value;
                const fields = payload.fields;
                const amount = submittedAmount;
                if (!fields || typeof fields !== 'object') throw new Error(order.dataset.failed);
                if (provider === 'yoomoney') {
                    if (payload.action !== 'https://yoomoney.ru/quickpay/confirm' || payload.method !== 'POST'
                        || fields.sum !== amount) throw new Error(order.dataset.failed);
                    const external = document.createElement('form');
                    external.method = 'POST';
                    external.action = payload.action;
                    external.hidden = true;
                    for (const name of ['receiver', 'quickpay-form', 'label', 'sum', 'successURL', 'paymentType']) {
                        if (typeof fields[name] !== 'string') throw new Error(order.dataset.failed);
                        const input = document.createElement('input');
                        input.type = 'hidden'; input.name = name; input.value = fields[name];
                        external.append(input);
                    }
                    document.body.append(external);
                    HTMLFormElement.prototype.submit.call(external);
                    redirecting = true;
                } else if (provider === 'freekassa') {
                    const names = ['m', 'oa', 'currency', 'o', 's'];
                    if (payload.action !== 'https://pay.fk.money/' || payload.method !== 'GET'
                        || Object.keys(fields).length !== names.length
                        || names.some(name => typeof fields[name] !== 'string')
                        || fields.oa !== amount || fields.currency !== currency.value
                        || !/^[1-9][0-9]{0,17}$/.test(fields.m)
                        || !/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(fields.o)
                        || !/^[0-9a-f]{32}$/i.test(fields.s)) throw new Error(order.dataset.failed);
                    const url = new URL(payload.action);
                    for (const name of names) url.searchParams.set(name, fields[name]);
                    window.location.assign(url.toString());
                    redirecting = true;
                } else if (provider === 'enot') {
                    if (payload.method !== 'GET' || Object.keys(fields).length !== 0
                        || typeof payload.action !== 'string'
                        || !/^https:\/\/enot\.io\/pay\/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(payload.action)) {
                        throw new Error(order.dataset.failed);
                    }
                    window.location.assign(payload.action);
                    redirecting = true;
                } else if (provider === 'lava') {
                    if (payload.method !== 'GET' || Object.keys(fields).length !== 0
                        || typeof payload.action !== 'string'
                        || !/^https:\/\/pay\.lava\.ru\/invoice\/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(payload.action)) {
                        throw new Error(order.dataset.failed);
                    }
                    window.location.assign(payload.action);
                    redirecting = true;
                } else if (provider === 'paypal') {
                    const url = new URL(payload.action);
                    if (payload.method !== 'GET' || Object.keys(fields).length !== 0
                        || url.protocol !== 'https:' || url.hostname !== 'www.paypal.com'
                        || (url.port && url.port !== '443') || url.username || url.password || url.hash
                        || !['/checkoutnow', '/checkoutnow/'].includes(url.pathname)
                        || url.searchParams.getAll('token').length !== 1
                        || !/^[A-Za-z0-9_-]{1,190}$/.test(url.searchParams.get('token'))) {
                        throw new Error(order.dataset.failed);
                    }
                    window.location.assign(url.toString());
                    redirecting = true;
                } else {
                    throw new Error(order.dataset.failed);
                }
            } catch (exception) {
                if (currentSubmission === submission) {
                    submitError.textContent = exception instanceof Error && !(exception instanceof TypeError) && exception.name !== 'AbortError' ? exception.message : order.dataset.failed;
                    submitError.hidden = false;
                }
            } finally {
                clearTimeout(timeout);
                if (!redirecting && currentSubmission === submission) setBusy(false);
            }
        });
        const reset = () => { submission++; activeRequest?.abort(); setBusy(false); };
        initialized.set(root, reset);
        root.closest('dialog')?.addEventListener('close', reset);
        refresh();
        form.querySelector('[data-donations-range-control]').hidden = false;
        form.querySelector('[data-donations-live-help]').hidden = false;
        form.querySelector('#donations-player-limits').hidden = true;
        form.querySelector('[data-donations-calculate-fallback]').hidden = true;
    };
    let loading;
    let opener;
    let backdropPress = false;
    const dialogForLink = link => {
        if (!link || link.hasAttribute('data-donations-fallback')) return null;
        const url = new URL(link.href, location.href);
        return Array.from(document.querySelectorAll('[data-donations-dialog]')).find(dialog => {
            const endpoint = new URL(dialog.dataset.url, location.href);
            return url.origin === endpoint.origin && url.pathname === endpoint.pathname;
        });
    };
    const outsideDialog = (event, dialog) => {
        const bounds = dialog.getBoundingClientRect();
        return event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom;
    };
    document.addEventListener('pointerdown', event => {
        const dialog = event.target.closest('[data-donations-dialog]');
        backdropPress = dialog?.open && event.target === dialog && outsideDialog(event, dialog);
    }, true);
    const initialize = () => {
        document.querySelectorAll('[data-donations-calculator]').forEach(initializeCalculator);
        document.querySelectorAll('[data-donations-dialog]').forEach(dialog => {
            if (dialog.dataset.initialized) return;
            dialog.dataset.initialized = 'true';
            dialog.addEventListener('close', () => { loading?.abort(); if (opener?.isConnected) opener.focus(); });
        });
    };
    // Livewire starts link navigation on mousedown / Enter, before the click.
    // Keep the normal href as a no-JS fallback, but reserve these links for the dialog.
    const reserveDialogLink = event => {
        if (event.type === 'keydown' && event.key !== 'Enter') return;
        if (event.type === 'mousedown' && event.button !== 0) return;
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[href]');
        if (link?.target !== '_blank' && dialogForLink(link)) event.stopImmediatePropagation();
    };
    document.addEventListener('mousedown', reserveDialogLink, true);
    document.addEventListener('keydown', reserveDialogLink, true);
    document.addEventListener('click', async event => {
        const activeDialog = event.target.closest('[data-donations-dialog]');
        if (event.target.closest('[data-donations-close]')) { activeDialog?.close(); return; }
        if (activeDialog && event.target === activeDialog) {
            if (backdropPress && outsideDialog(event, activeDialog)) activeDialog.close();
            backdropPress = false;
            return;
        }
        const link = event.target.closest('a[href]');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.target === '_blank') return;
        const dialog = dialogForLink(link);
        if (!dialog) return;
        const url = new URL(link.href, location.href);
        event.preventDefault();
        event.stopImmediatePropagation();
        opener = link.closest('details')?.querySelector('summary') || link;
        document.querySelectorAll('.account-profile-menu[open]').forEach(menu => menu.removeAttribute('open'));
        document.documentElement.classList.remove('account-sidebar-open');
        document.querySelector('[data-account-sidebar-toggle]')?.setAttribute('aria-expanded', 'false');
        if (!dialog.open) dialog.showModal();
        const content = dialog.querySelector('[data-donations-dialog-content]');
        if (content.childElementCount && dialog.dataset.kind !== 'exchange') { content.querySelector('input')?.focus(); return; }
        content.replaceChildren();
        loading?.abort();
        const controller = new AbortController();
        loading = controller;
        const progress = dialog.querySelector('[data-donations-loading]');
        const failed = dialog.querySelector('[data-donations-load-error]');
        progress.hidden = false; failed.hidden = true;
        content.setAttribute('aria-busy', 'true');
        try {
            url.searchParams.set('dialog', '1');
            const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
            if (!response.ok) throw new Error('Unavailable');
            const markup = new DOMParser().parseFromString(await response.text(), 'text/html');
            const calculator = markup.querySelector(dialog.dataset.kind === 'exchange' ? '[data-exchange-content]' : '[data-donations-calculator]');
            if (!calculator) throw new Error('Unavailable');
            if (!dialog.open || !dialog.isConnected) return;
            content.replaceChildren(document.importNode(calculator, true));
            if (dialog.dataset.kind === 'exchange') document.dispatchEvent(new Event('donations:content-loaded'));
            else initializeCalculator(content.firstElementChild);
            content.querySelector('select, input:not([type="hidden"])')?.focus();
        } catch (exception) {
            if (exception.name !== 'AbortError') failed.hidden = false;
        } finally {
            if (loading === controller) {
                progress.hidden = true;
                content.removeAttribute('aria-busy');
            }
        }
    }, true);
    document.addEventListener('livewire:navigating', () => {
        loading?.abort();
        document.querySelectorAll('[data-donations-dialog][open]').forEach(dialog => dialog.close());
    });
    document.addEventListener('livewire:navigated', initialize);
    window.addEventListener('pageshow', () => document.querySelectorAll('[data-donations-calculator]').forEach(root => initialized.get(root)?.()));
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize, { once: true });
    else initialize();
})();
