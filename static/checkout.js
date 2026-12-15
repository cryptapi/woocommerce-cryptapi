(() => {
    'use strict';

    const INIT_KEY = '__cryptapiCheckoutInitialized';
    const SHARED_EVENT_SET_KEY = '__wcCryptoUpdateCheckoutEvents';
    const SELECT_SELECTOR = '#payment_cryptapi_coin, select[name="cryptapi_coin"]';

    if (typeof window === 'undefined' || typeof document === 'undefined') {
        return;
    }

    function isSafeLogoUrl(raw) {
        if (typeof raw !== 'string') {
            return false;
        }
        const url = raw.trim();
        if (!url) {
            return false;
        }
        if (/^https?:\/\//i.test(url)) {
            return true;
        }
        if (/^\/(?!\/)/.test(url)) {
            return true;
        }
        if (/^data:image\/(?:png|jpe?g|webp|gif);base64,[A-Za-z0-9+/=\s]+$/i.test(url)) {
            return true;
        }
        return false;
    }

    function isOrderPayContext(el) {
        if (document.body && document.body.classList && document.body.classList.contains('woocommerce-order-pay')) {
            return true;
        }
        if (el && typeof el.closest === 'function' && el.closest('form#order_review')) {
            return true;
        }
        return false;
    }

    function bindImageErrorGuard(img, onFail) {
        if (!img || img.dataset.caErrBound === '1') {
            return;
        }
        img.dataset.caErrBound = '1';
        img.addEventListener('error', onFail);
    }

    function syncSelect(select) {
        if (!select || typeof select.closest !== 'function') {
            return;
        }
        const wrap = select.closest('.cryptapi-coin-select-wrap');
        if (!wrap || wrap.getAttribute('data-show-logos') !== '1') {
            return;
        }

        const preview = wrap.querySelector('.cryptapi-coin-preview');
        const img = preview ? preview.querySelector('.cryptapi-coin-preview-img') : null;
        if (!preview || !img) {
            return;
        }

        const opt = select.options && select.selectedIndex >= 0 ? select.options[select.selectedIndex] : null;
        const rawUrl = opt && opt.value !== 'none' ? (opt.getAttribute('data-image') || '') : '';
        const safeUrl = isSafeLogoUrl(rawUrl) ? rawUrl.trim() : '';

        if (!safeUrl) {
            preview.hidden = true;
            img.removeAttribute('src');
            wrap.classList.remove('has-selected-logo');
            return;
        }

        bindImageErrorGuard(img, () => {
            preview.hidden = true;
            wrap.classList.remove('has-selected-logo');
        });

        const currentSrc = img.getAttribute('src') || '';
        if (currentSrc !== safeUrl) {
            img.setAttribute('src', safeUrl);
        }

        if (img.complete && img.naturalWidth === 0 && typeof img.decode === 'function' && currentSrc === safeUrl) {
            preview.hidden = true;
            wrap.classList.remove('has-selected-logo');
            return;
        }

        preview.hidden = false;
        wrap.classList.add('has-selected-logo');
    }

    function syncAll(root) {
        const container = root && typeof root.querySelectorAll === 'function' ? root : document;
        container.querySelectorAll(SELECT_SELECTOR).forEach(syncSelect);
    }

    function dispatchUpdateCheckoutOnce(sourceEvent) {
        if (!document.body || isOrderPayContext(null)) {
            return;
        }

        let seen = window[SHARED_EVENT_SET_KEY];
        if (!seen || typeof seen.has !== 'function') {
            seen = typeof WeakSet === 'function' ? new WeakSet() : null;
            if (seen) {
                window[SHARED_EVENT_SET_KEY] = seen;
            }
        }

        if (seen && sourceEvent && typeof sourceEvent === 'object') {
            if (seen.has(sourceEvent)) {
                return;
            }
            seen.add(sourceEvent);
        }

        let ev;
        if (typeof CustomEvent === 'function') {
            ev = new CustomEvent('update_checkout', { bubbles: true });
        } else {
            ev = document.createEvent('Event');
            ev.initEvent('update_checkout', true, true);
        }
        document.body.dispatchEvent(ev);
    }

    function observeCheckoutForm() {
        if (typeof MutationObserver !== 'function') {
            return;
        }
        const scope = document.querySelector('form.checkout, form#order_review');
        if (!scope || scope.dataset.caObserverBound === '1') {
            return;
        }
        scope.dataset.caObserverBound = '1';

        const observer = new MutationObserver((mutations) => {
            for (let i = 0; i < mutations.length; i += 1) {
                const added = mutations[i].addedNodes;
                if (!added || added.length === 0) {
                    continue;
                }
                for (let j = 0; j < added.length; j += 1) {
                    const node = added[j];
                    if (!node || node.nodeType !== 1) {
                        continue;
                    }
                    if (typeof node.matches === 'function' && node.matches(SELECT_SELECTOR)) {
                        syncSelect(node);
                    } else if (typeof node.querySelectorAll === 'function') {
                        const selects = node.querySelectorAll(SELECT_SELECTOR);
                        if (selects.length > 0) {
                            selects.forEach(syncSelect);
                        }
                    }
                }
            }
        });

        observer.observe(scope, { childList: true, subtree: true });
    }

    function init() {
        if (window[INIT_KEY]) {
            syncAll(document);
            observeCheckoutForm();
            return;
        }
        window[INIT_KEY] = true;

        document.addEventListener('change', (event) => {
            const target = event && event.target;
            if (!target || target.nodeType !== 1 || typeof target.matches !== 'function') {
                return;
            }

            if (target.matches(SELECT_SELECTOR)) {
                syncSelect(target);
                if (!isOrderPayContext(target) && typeof target.closest === 'function' && target.closest('form.checkout')) {
                    dispatchUpdateCheckoutOnce(event);
                }
                return;
            }

            if (target.matches('input[name="payment_method"]')) {
                if (!isOrderPayContext(target) && typeof target.closest === 'function' && target.closest('form.checkout')) {
                    dispatchUpdateCheckoutOnce(event);
                }
            }
        });

        syncAll(document);
        observeCheckoutForm();
    }

    window.cryptapiCheckout = { sync: syncAll };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();
