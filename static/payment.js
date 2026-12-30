(() => {
    'use strict';

    const INITIAL_DELAY_MS = 500;
    const POLL_INTERVAL_MS = 2000;
    const POLL_TIMEOUT_MS = 10000;
    const COPY_FEEDBACK_MS = 5000;
    const STATE_DELAY_MS = 300;
    const SLIDE_MS = 200;

    const NAMED_ENTITIES = {
        euro: '\u20AC', pound: '\u00A3', yen: '\u00A5',
        cent: '\u00A2', curren: '\u00A4', nbsp: '\u00A0', amp: '&',
    };

    const uiInitialized = new WeakSet();
    const pollerInitialized = new WeakSet();
    const panelControllers = new WeakMap();
    const transitionTimers = new WeakMap();
    const sectionState = new WeakMap();

    const isValidFlag = (v) => typeof v === 'boolean' || v === 0 || v === 1 || v === '0' || v === '1';
    const isTruthyFlag = (v) => v === true || v === 1 || v === '1';
    const isDisplayAmount = (v) =>
        (typeof v === 'number' && Number.isFinite(v)) ||
        (typeof v === 'string' && v.trim() !== '' && Number.isFinite(Number(v.trim())));

    function decodeCurrencySymbol(raw) {
        if (raw == null) return '';
        return String(raw).replace(/&(?:#(\d+)|#x([0-9a-fA-F]+)|([a-zA-Z]+));/g, (m, dec, hex, named) => {
            if (dec || hex) {
                const code = parseInt(dec || hex, dec ? 10 : 16);
                return code > 0 && code <= 0x10FFFF ? String.fromCodePoint(code) : m;
            }
            const key = named.toLowerCase();
            return Object.prototype.hasOwnProperty.call(NAMED_ENTITIES, key) ? NAMED_ENTITIES[key] : m;
        });
    }

    function isValidStatusPayload(data) {
        if (!data || typeof data !== 'object' || Array.isArray(data) || data.status === 'error') {
            return false;
        }
        if (!('is_paid' in data) && !('cancelled' in data) && !('is_pending' in data)) {
            return false;
        }
        if (
            ('is_paid' in data && !isValidFlag(data.is_paid)) ||
            ('cancelled' in data && !isValidFlag(data.cancelled)) ||
            ('is_pending' in data && !isValidFlag(data.is_pending))
        ) {
            return false;
        }
        if (!isTruthyFlag(data.is_paid) && !isTruthyFlag(data.cancelled) && !isTruthyFlag(data.is_pending)) {
            return isDisplayAmount(data.remaining) || isDisplayAmount(data.fiat_remaining) || Boolean(data.order_history);
        }
        return true;
    }

    const prefersReducedMotion = () =>
        typeof window !== 'undefined' &&
        typeof window.matchMedia === 'function' &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function isVisible(el) {
        if (!el || el.style.display === 'none') return false;
        if (typeof window !== 'undefined' && typeof window.getComputedStyle === 'function') {
            try { return window.getComputedStyle(el).display !== 'none'; } catch (e) {}
        }
        return true;
    }

    function clearTransition(el) {
        const timer = transitionTimers.get(el);
        if (timer) {
            clearTimeout(timer);
            transitionTimers.delete(el);
        }
        sectionState.delete(el);
        el.style.transition = '';
        el.style.maxHeight = '';
        el.style.overflow = '';
        el.style.opacity = '';
    }

    function animateSection(el, show, displayValue, durationMs) {
        if (!el) return;
        const alreadyDone = show
            ? isVisible(el) && sectionState.get(el) !== 'hiding'
            : !isVisible(el);
        clearTransition(el);
        if (alreadyDone) {
            if (!show) el.style.display = 'none';
            return;
        }
        if (show) el.style.display = displayValue !== undefined ? displayValue : 'block';

        const height = el.scrollHeight || el.offsetHeight || 0;
        if (!durationMs || prefersReducedMotion() || height <= 0 || typeof requestAnimationFrame !== 'function') {
            if (!show) el.style.display = 'none';
            return;
        }

        const state = show ? 'showing' : 'hiding';
        sectionState.set(el, state);
        el.style.overflow = 'hidden';
        el.style.maxHeight = show ? '0px' : `${height}px`;
        el.style.opacity = show ? '0' : '1';
        el.style.transition = `max-height ${durationMs}ms ease, opacity ${durationMs}ms ease`;
        void el.offsetHeight;

        requestAnimationFrame(() => {
            if (sectionState.get(el) !== state) return;
            el.style.maxHeight = show ? `${el.scrollHeight || height}px` : '0px';
            el.style.opacity = show ? '1' : '0';
        });

        transitionTimers.set(el, setTimeout(() => {
            clearTransition(el);
            if (!show) el.style.display = 'none';
        }, durationMs + 50));
    }

    const showSection = (el, displayValue, durationMs) => animateSection(el, true, displayValue, durationMs);
    const hideSection = (el, durationMs) => animateSection(el, false, 'none', durationMs);

    function removeAll(panel, selector) {
        panel.querySelectorAll(selector).forEach((node) => {
            if (node.parentNode) node.parentNode.removeChild(node);
        });
    }

    function fallbackCopyText(text) {
        if (typeof window !== 'undefined' && window.clipboardData && typeof window.clipboardData.setData === 'function') {
            try { return Boolean(window.clipboardData.setData('Text', text)); } catch (e) { return false; }
        }
        if (typeof document.execCommand !== 'function') return false;

        const textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.setAttribute('readonly', '');
        textarea.setAttribute('aria-hidden', 'true');
        textarea.style.position = 'fixed';
        textarea.style.top = '-9999px';
        textarea.style.left = '-9999px';
        textarea.style.opacity = '0';

        const activeEl = document.activeElement;
        document.body.appendChild(textarea);
        try {
            if (typeof textarea.focus === 'function') {
                try { textarea.focus({ preventScroll: true }); } catch (e) { textarea.focus(); }
            }
            if (typeof textarea.select === 'function') textarea.select();
            if (typeof textarea.setSelectionRange === 'function') textarea.setSelectionRange(0, text.length);
            return document.execCommand('copy') === true;
        } catch (e) {
            return false;
        } finally {
            if (textarea.parentNode) textarea.parentNode.removeChild(textarea);
            if (activeEl && typeof activeEl.focus === 'function') {
                try { activeEl.focus({ preventScroll: true }); } catch (e) {}
            }
        }
    }

    async function copyText(text) {
        if (typeof text !== 'string' || text === '') return false;
        if (
            typeof navigator !== 'undefined' &&
            navigator.clipboard &&
            typeof navigator.clipboard.writeText === 'function' &&
            (typeof window === 'undefined' || window.isSecureContext !== false)
        ) {
            try {
                await navigator.clipboard.writeText(text);
                return true;
            } catch (e) {
                return false;
            }
        }
        return fallbackCopyText(text);
    }

    function renderHistory(panel, data) {
        const historyBox = panel.querySelector('.ca_history');
        const table = panel.querySelector('.ca_history_fill');
        const rawHistory = data.order_history;
        if (!historyBox || !table || !rawHistory || typeof rawHistory !== 'object') return;

        const entries = (Array.isArray(rawHistory) ? rawHistory : Object.values(rawHistory))
            .filter((item) => item && typeof item === 'object');

        const headerRow = table.querySelector('tr.ca_history_header');
        const rowContainer = (headerRow && headerRow.parentNode) || (table.tBodies && table.tBodies[0]) || table;

        Array.from(table.querySelectorAll('tr')).forEach((tr) => {
            if (!tr.classList.contains('ca_history_header') && tr.parentNode) {
                tr.parentNode.removeChild(tr);
            }
        });

        if (entries.length === 0) {
            historyBox.style.display = 'none';
            return;
        }

        historyBox.style.display = 'block';
        const lang = (document.documentElement && document.documentElement.lang) || undefined;
        const coin = data.coin != null ? String(data.coin) : '';
        const fiatSymbol = decodeCurrencySymbol(data.fiat_symbol);
        const frag = document.createDocumentFragment();

        entries.forEach((value) => {
            let time = '';
            let date = '';
            const ts = Number(value.timestamp);
            if (Number.isFinite(ts) && ts > 0) {
                const d = new Date(ts * 1000);
                try {
                    time = d.toLocaleTimeString(lang);
                    date = d.toLocaleDateString(lang);
                } catch (e) {
                    time = d.toLocaleTimeString();
                    date = d.toLocaleDateString();
                }
            }

            const tr = document.createElement('tr');
            const tdTime = document.createElement('td');
            tdTime.appendChild(document.createTextNode(time));
            const dateSpan = document.createElement('span');
            dateSpan.className = 'ca_history_date';
            dateSpan.textContent = date;
            tdTime.appendChild(dateSpan);

            const tdPaid = document.createElement('td');
            const paidText = value.value_paid != null ? String(value.value_paid) : '';
            tdPaid.textContent = coin ? `${paidText} ${coin}` : paidText;

            const tdFiat = document.createElement('td');
            const strongFiat = document.createElement('strong');
            const fiatText = value.value_paid_fiat != null ? String(value.value_paid_fiat) : '';
            strongFiat.textContent = fiatSymbol ? `${fiatText} ${fiatSymbol}` : fiatText;
            tdFiat.appendChild(strongFiat);

            tr.appendChild(tdTime);
            tr.appendChild(tdPaid);
            tr.appendChild(tdFiat);
            frag.appendChild(tr);
        });

        rowContainer.appendChild(frag);
    }

    function initUi(panel) {
        if (uiInitialized.has(panel)) return panelControllers.get(panel);
        uiInitialized.add(panel);

        let countdownInterval = null;
        let visibilityHandler = null;
        const stopCountdown = () => {
            if (countdownInterval !== null) {
                clearInterval(countdownInterval);
                countdownInterval = null;
            }
            if (visibilityHandler !== null) {
                document.removeEventListener('visibilitychange', visibilityHandler);
                visibilityHandler = null;
            }
        };

        let cancelDeadlineMs = null;
        let cancelWarningShown = false;
        const updateCancelCountdown = (nowMs) => {
            if (cancelDeadlineMs === null) return;
            const cancelBox = panel.querySelector('.ca_notification_cancel');
            if (!cancelBox) return;
            const cancelSpan = cancelBox.querySelector('.ca_cancel_timer');
            if (!cancelSpan) return;

            const now = typeof nowMs === 'number' ? nowMs : Date.now();
            const remaining = Math.max(0, Math.ceil((cancelDeadlineMs - now) / 1000)) || 0;
            cancelSpan.setAttribute('data-timestamp', String(remaining));

            if (remaining <= 60) {
                if (!cancelWarningShown) {
                    cancelWarningShown = true;
                    cancelBox.textContent = '';
                    const strong = document.createElement('strong');
                    cancelSpan.textContent = cancelBox.getAttribute('data-text') || '';
                    strong.appendChild(cancelSpan);
                    cancelBox.appendChild(strong);
                }
            } else {
                const h = String(Math.floor(remaining / 3600)).padStart(2, '0');
                const m = String(Math.floor((remaining % 3600) / 60)).padStart(2, '0');
                cancelSpan.textContent = `${h}:${m}`;
            }
        };

        const initCancelBox = panel.querySelector('.ca_notification_cancel');
        const initCancelSpan = initCancelBox ? initCancelBox.querySelector('.ca_cancel_timer') : null;
        if (initCancelSpan) {
            const rawCancelSeconds = parseInt(initCancelSpan.getAttribute('data-timestamp'), 10);
            if (!isNaN(rawCancelSeconds)) {
                const initNowMs = Date.now();
                cancelDeadlineMs = initNowMs + Math.max(0, rawCancelSeconds) * 1000;
                updateCancelCountdown(initNowMs);
            }
        }

        if (panel.querySelector('.ca_time_refresh') || initCancelBox) {
            if (cancelDeadlineMs !== null) {
                visibilityHandler = () => {
                    if (document.visibilityState !== 'visible') return;
                    if (panel.isConnected === false) { stopCountdown(); return; }
                    if (!panel.querySelector('.ca_time_refresh') && !panel.querySelector('.ca_notification_cancel')) {
                        stopCountdown();
                        return;
                    }
                    updateCancelCountdown();
                };
                document.addEventListener('visibilitychange', visibilityHandler);
            }

            countdownInterval = setInterval(() => {
                if (panel.isConnected === false) { stopCountdown(); return; }
                const timeRefresh = panel.querySelector('.ca_time_refresh');
                const cancelBox = panel.querySelector('.ca_notification_cancel');
                if (!timeRefresh && !cancelBox) { stopCountdown(); return; }

                if (timeRefresh) {
                    const refreshSpan = panel.querySelector('.ca_time_seconds_count');
                    if (refreshSpan) {
                        const now = Math.floor(Date.now() / 1000);
                        let deadline = parseInt(refreshSpan.getAttribute('data-deadline'), 10);
                        if (isNaN(deadline)) {
                            // Seed absolute deadline from server-rendered seconds; polls keep it resynced.
                            deadline = now + Math.max(0, parseInt(refreshSpan.getAttribute('data-seconds'), 10) || 0);
                            refreshSpan.setAttribute('data-deadline', String(deadline));
                        }
                        const refreshTime = Math.max(0, deadline - now);
                        if (refreshTime <= 0) {
                            refreshSpan.textContent = '00:00';
                        } else if (refreshTime <= 30) {
                            refreshSpan.textContent = refreshSpan.getAttribute('data-soon') || '00:00';
                        } else {
                            const h = Math.floor(refreshTime / 3600);
                            const m = String(Math.floor((refreshTime % 3600) / 60)).padStart(2, '0');
                            const s = String(Math.floor(refreshTime % 60)).padStart(2, '0');
                            refreshSpan.textContent = (h > 0 ? `${String(h).padStart(2, '0')}:` : '') + `${m}:${s}`;
                        }
                        refreshSpan.setAttribute('data-seconds', String(refreshTime));
                    }
                }

                if (cancelBox) {
                    updateCancelCountdown();
                }
            }, 1000);
        }

        panel.querySelectorAll('.ca_qrcode_btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                panel.querySelectorAll('.ca_qrcode_btn').forEach((other) => {
                    other.classList.remove('active');
                    other.setAttribute('aria-pressed', 'false');
                });
                btn.classList.add('active');
                btn.setAttribute('aria-pressed', 'true');
                const noValueImg = panel.querySelector('.ca_qrcode.no_value');
                const valueImg = panel.querySelector('.ca_qrcode.value');
                const showNoValue = btn.classList.contains('no_value');
                if (noValueImg) noValueImg.style.display = showNoValue ? '' : 'none';
                if (valueImg) valueImg.style.display = showNoValue ? 'none' : '';
            });
        });

        panel.querySelectorAll('.ca_copy').forEach((button) => {
            let feedbackTimer = null;
            button.addEventListener('click', (e) => {
                e.preventDefault();
                const text = button.getAttribute('data-tocopy') || '';
                const tip = button.querySelector('.ca_tooltip.tip');
                const success = button.querySelector('.ca_tooltip.success');

                copyText(text).then((copied) => {
                    if (feedbackTimer !== null) {
                        clearTimeout(feedbackTimer);
                        feedbackTimer = null;
                    }
                    if (!copied) {
                        button.classList.remove('is-copied');
                        if (success) success.style.display = 'none';
                        if (tip) tip.style.display = '';
                        return;
                    }
                    button.classList.add('is-copied');
                    if (success) success.style.display = 'block';
                    if (tip) tip.style.display = 'none';
                    feedbackTimer = setTimeout(() => {
                        feedbackTimer = null;
                        button.classList.remove('is-copied');
                        if (success) success.style.display = 'none';
                        if (tip) tip.style.display = '';
                    }, COPY_FEEDBACK_MS);
                });
            });
        });

        const controller = { stopCountdown };
        panelControllers.set(panel, controller);
        return controller;
    }

    function startPolling(panel, ajaxUrl, uiController) {
        if (pollerInitialized.has(panel) || typeof ajaxUrl !== 'string' || ajaxUrl === '') return;
        pollerInitialized.add(panel);

        let stopped = false;
        let inFlight = false;
        let pollTimer = null;
        let stateTimer = null;
        let currentState = 'waiting';

        const clearStateTimer = () => {
            if (stateTimer !== null) {
                clearTimeout(stateTimer);
                stateTimer = null;
            }
        };

        const stopAll = () => {
            stopped = true;
            if (pollTimer !== null) {
                clearTimeout(pollTimer);
                pollTimer = null;
            }
            if (uiController) uiController.stopCountdown();
        };

        function applyStatus(data) {
            const waitingPayment = panel.querySelector('.waiting_payment');
            const waitingNetwork = panel.querySelector('.waiting_network');
            const paymentDone = panel.querySelector('.payment_done');
            const paymentsWrapper = panel.querySelector('.ca_payments_wrapper');
            const paymentPrompt = panel.querySelector('.ca_payment_prompt');
            const paymentProcessing = panel.querySelector('.ca_payment_processing');
            const paymentConfirmed = panel.querySelector('.ca_payment_confirmed');
            const paymentCancelled = panel.querySelector('.ca_payment_cancelled');
            const progress = panel.querySelector('.ca_progress');

            if (paymentPrompt) {
                const showPrompt =
                    data.prompt_order_eligible === true &&
                    isValidFlag(data.is_paid) && !isTruthyFlag(data.is_paid) &&
                    isValidFlag(data.cancelled) && !isTruthyFlag(data.cancelled) &&
                    !isTruthyFlag(data.expired) &&
                    isValidFlag(data.is_pending) && !isTruthyFlag(data.is_pending) &&
                    isDisplayAmount(data.remaining) && Number(data.remaining) > 0;
                paymentPrompt.hidden = !showPrompt;
            }

            if (isDisplayAmount(data.remaining)) {
                const remainingStr = String(data.remaining);
                const valueEl = panel.querySelector('.ca_value');
                const copyAmountBtn = panel.querySelector('.ca_copy.ca_details_copy');
                if (valueEl) valueEl.textContent = remainingStr;
                if (copyAmountBtn) copyAmountBtn.setAttribute('data-tocopy', remainingStr);
            }
            if (isDisplayAmount(data.fiat_remaining)) {
                const fiatEl = panel.querySelector('.ca_fiat_total');
                if (fiatEl) fiatEl.textContent = String(data.fiat_remaining);
            }
            if (typeof data.qr_code_value === 'string') {
                const qrBase64 = data.qr_code_value.trim();
                const qrImg = panel.querySelector('.ca_qrcode.value');
                if (qrImg && qrBase64 !== '' && /^[A-Za-z0-9+/=\s]+$/.test(qrBase64)) {
                    qrImg.setAttribute('src', `data:image/png;base64,${qrBase64}`);
                }
            }

            renderHistory(panel, data);

            if (isTruthyFlag(data.is_paid)) {
                stopAll();
                clearStateTimer();
                currentState = 'paid';
                if (waitingPayment) waitingPayment.classList.add('done');
                if (waitingNetwork) waitingNetwork.classList.add('done');
                if (paymentDone) paymentDone.classList.add('done');
                removeAll(panel, '.ca_loader, .ca_notification_cancel');
                hideSection(paymentCancelled, 0);
                stateTimer = setTimeout(() => {
                    stateTimer = null;
                    hideSection(paymentsWrapper, SLIDE_MS);
                    hideSection(paymentProcessing, SLIDE_MS);
                    showSection(paymentConfirmed, 'block', SLIDE_MS);
                }, STATE_DELAY_MS);
                return;
            }

            // Expired: the time to pay ran out before the order was fully paid.
            const isCancelled = isTruthyFlag(data.cancelled);
            if (isCancelled || isTruthyFlag(data.expired)) {
                if (!isCancelled && paymentCancelled && data.expired_message) {
                    const message = paymentCancelled.querySelector('h2');
                    if (message) message.textContent = String(data.expired_message);
                }
                stopAll();
                clearStateTimer();
                currentState = 'cancelled';
                removeAll(panel, '.ca_loader, .ca_notification_cancel');
                hideSection(paymentProcessing, 0);
                hideSection(paymentConfirmed, 0);
                hideSection(paymentsWrapper, SLIDE_MS);
                hideSection(progress, SLIDE_MS);
                hideSection(panel.querySelector('.ca_branding'), SLIDE_MS);
                showSection(paymentCancelled, 'block', SLIDE_MS);
                return;
            }

            if (isTruthyFlag(data.is_pending)) {
                if (waitingPayment) waitingPayment.classList.add('done');
                if (waitingNetwork) waitingNetwork.classList.add('done');
                removeAll(panel, '.ca_loader');
                if (currentState !== 'pending') {
                    clearStateTimer();
                    currentState = 'pending';
                    hideSection(paymentCancelled, 0);
                    hideSection(paymentConfirmed, 0);
                    stateTimer = setTimeout(() => {
                        stateTimer = null;
                        hideSection(paymentsWrapper, SLIDE_MS);
                        showSection(paymentProcessing, 'block', SLIDE_MS);
                    }, STATE_DELAY_MS);
                }
                return;
            }

            if (
                !paymentsWrapper &&
                data.prompt_order_eligible === true &&
                isDisplayAmount(data.remaining) &&
                Number(data.remaining) > 0
            ) {
                stopAll();
                clearStateTimer();
                if (typeof window !== 'undefined' && window.location && typeof window.location.reload === 'function') {
                    window.location.reload();
                }
                return;
            }

            if (currentState !== 'waiting') {
                clearStateTimer();
                currentState = 'waiting';
                if (waitingNetwork) waitingNetwork.classList.remove('done');
                hideSection(paymentProcessing, SLIDE_MS);
                hideSection(paymentCancelled, 0);
                hideSection(paymentConfirmed, 0);
                showSection(paymentsWrapper, '', SLIDE_MS);
            }

            const minFeeNotice = panel.querySelector('.ca_notification_remaining');
            if (minFeeNotice) {
                minFeeNotice.style.display = isTruthyFlag(data.show_min_fee) ? 'block' : 'none';
            }

            if (
                isDisplayAmount(data.remaining) &&
                isDisplayAmount(data.crypto_total) &&
                Number(data.remaining) !== Number(data.crypto_total) &&
                isDisplayAmount(data.already_paid) &&
                isDisplayAmount(data.already_paid_fiat)
            ) {
                const receivedNotice = panel.querySelector('.ca_notification_payment_received');
                if (receivedNotice) receivedNotice.style.display = 'block';

                const amountEl = panel.querySelector('.ca_notification_ammount');
                if (amountEl) {
                    const coin = data.coin != null ? String(data.coin) : '';
                    const fiatSymbol = decodeCurrencySymbol(data.fiat_symbol);
                    amountEl.textContent = '';
                    amountEl.appendChild(document.createTextNode(`${data.already_paid}${coin ? ` ${coin}` : ''} (`));
                    const strong = document.createElement('strong');
                    strong.textContent = `${data.already_paid_fiat}${fiatSymbol ? ` ${fiatSymbol}` : ''}`;
                    amountEl.appendChild(strong);
                    amountEl.appendChild(document.createTextNode(')'));
                }
            }

            const timeRefresh = panel.querySelector('.ca_time_refresh');
            const secondsSpan = panel.querySelector('.ca_time_seconds_count');
            if (timeRefresh && secondsSpan && isDisplayAmount(data.counter)) {
                const counter = Math.max(0, parseInt(data.counter, 10) || 0);
                secondsSpan.setAttribute('data-deadline', String(Math.floor(Date.now() / 1000) + counter));
            }
        }

        function scheduleNext(delayMs) {
            if (stopped) return;
            if (pollTimer !== null) clearTimeout(pollTimer);
            pollTimer = setTimeout(() => {
                pollTimer = null;
                runPoll();
            }, delayMs);
        }

        function runPoll() {
            if (stopped || inFlight) return;
            if (panel.isConnected === false) { stopAll(); return; }
            if (typeof fetch !== 'function') return;

            inFlight = true;
            const controller = typeof AbortController === 'function' ? new AbortController() : null;
            let abortTimer = null;

            const fetchOptions = {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            };
            if (controller) fetchOptions.signal = controller.signal;

            let fetchPromise;
            try {
                fetchPromise = Promise.resolve(fetch(ajaxUrl, fetchOptions));
            } catch (e) {
                inFlight = false;
                scheduleNext(POLL_INTERVAL_MS);
                return;
            }
            fetchPromise.catch(() => {});

            const timeoutPromise = new Promise((_, reject) => {
                abortTimer = setTimeout(() => {
                    abortTimer = null;
                    if (controller) controller.abort();
                    reject(new Error('timeout'));
                }, POLL_TIMEOUT_MS);
            });

            Promise.race([fetchPromise, timeoutPromise])
                .then((response) => {
                    if (!response || !response.ok) throw new Error('http');
                    const jsonPromise = Promise.resolve(response.json());
                    jsonPromise.catch(() => {});
                    return Promise.race([jsonPromise, timeoutPromise]);
                })
                .then((data) => {
                    if (stopped || !isValidStatusPayload(data)) return;
                    applyStatus(data);
                })
                .catch(() => {})
                .finally(() => {
                    if (abortTimer !== null) {
                        clearTimeout(abortTimer);
                        abortTimer = null;
                    }
                    inFlight = false;
                    if (!stopped) scheduleNext(POLL_INTERVAL_MS);
                });
        }

        scheduleNext(INITIAL_DELAY_MS);
    }

    function initPanels(ajaxUrl) {
        document.querySelectorAll('.ca_payment-panel').forEach((panel) => {
            const uiController = initUi(panel);
            if (typeof ajaxUrl === 'string' && ajaxUrl !== '') {
                startPolling(panel, ajaxUrl, uiController);
            }
        });
    }

    function init(ajaxUrl) {
        const run = () => initPanels(ajaxUrl);
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run, { once: true });
        else run();
    }

    window.cryptapiReceipt = { init };

    const bootstrap = () => {
        let queuedUrl = null;
        if (typeof window.__cryptapiReceiptUrl === 'string' && window.__cryptapiReceiptUrl !== '') {
            queuedUrl = window.__cryptapiReceiptUrl;
            delete window.__cryptapiReceiptUrl;
        }
        initPanels(queuedUrl);
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bootstrap, { once: true });
    else bootstrap();
})();
