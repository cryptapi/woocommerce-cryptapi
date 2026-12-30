(() => {
    const settings = wc.wcSettings.getSetting('cryptapi_data', {});
    const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
    const { createElement, useState, useEffect } = window.wp.element;
    const { decodeEntities } = window.wp.htmlEntities;
    const { useSelect, useDispatch } = window.wp.data;
    const supports = { features: settings.supports };
    const name = decodeEntities(settings.name || '');
    const label = decodeEntities(settings.label || '');
    const button = decodeEntities(settings.button || '');
    const apiFetch = window.wp.apiFetch;

    const isSafeLogoUrl = (raw) => {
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
    };

    window.blockbeeCryptapiQueue = window.blockbeeCryptapiQueue || Promise.resolve();

    const updateCoin = (coin, selected = false) => {
        // Share one queue across BlockBee and CryptAPI so switching between
        // them cannot finish out of order, and refresh the cart only after the
        // last queued request so an earlier refresh cannot overwrite the
        // session while another update is running.
        const run = async () => {
            try {
                await apiFetch({
                    path: '/cryptapi/v1/update-coin',
                    method: 'POST',
                    headers: {
                        'X-WP-Nonce': cryptapiData.nonce,
                    },
                    data: {
                        coin: coin,
                        selected: selected
                    },
                });
            } catch (e) {
                //
            }
        };

        const next = window.blockbeeCryptapiQueue.then(run).then(() => window.blockbeeCryptapiQueue === next);
        window.blockbeeCryptapiQueue = next;
        return next;
    };

    const Content = ({ eventRegistration, emitResponse }) => {
        const { invalidateResolutionForStore} = useDispatch('wc/store/cart');

        useEffect(() => {
            updateCoin('none', true).then((isLast) => {
                if (isLast) {
                    invalidateResolutionForStore('getCart');
                }
            })

            return () => {
                updateCoin('none', false).then((isLast) => {
                    if (isLast) {
                        invalidateResolutionForStore('getCart');
                    }
                })
            };
        }, [])

        const { onPaymentSetup } = eventRegistration;
        const [selectedCoin, setSelectedCoin] = useState('none');
        const [failedLogoCoin, setFailedLogoCoin] = useState(null);

        useEffect(() => {
            if (selectedCoin) {
                updateCoin(selectedCoin, true).then((isLast) => {
                    if (isLast) {
                        invalidateResolutionForStore('getCart');
                    }
                }).catch((error) => {
                    console.error('Failed to update session:', error);
                })
            }
        }, [selectedCoin]);

        const cartTotals = useSelect((select) => {
            const store = select('wc/store/cart');
            return store ? store.getCartTotals() : null;
        }, []);

        useEffect(() => {
            const unsubscribeSetup = onPaymentSetup(async () => {
                if (selectedCoin !== 'none') {
                    try {
                        const data = await apiFetch({
                            path: '/cryptapi/v1/get-minimum',
                            method: 'POST',
                            headers: {
                                'X-WP-Nonce': cryptapiData.nonce,
                            },
                            data: {
                                coin: selectedCoin,
                                fiat: wcSettings.currency.code.toLowerCase(),
                                value: cartTotals.total_price / Math.pow(10, cartTotals.currency_minor_unit),
                            },
                        });

                        if (data.status === 'error') {
                            return {
                                type: emitResponse.responseTypes.ERROR,
                                message: settings.translations.cart_must_be_higher,
                            };
                        }

                        return {
                            type: emitResponse.responseTypes.SUCCESS,
                            meta: {
                                paymentMethodData: {
                                    cryptapi_coin: selectedCoin,
                                },
                            },
                        };
                    } catch (error) {
                        return {
                            type: emitResponse.responseTypes.ERROR,
                            message: settings.translations.error_ocurred,
                        };
                    }
                }

                return {
                    type: emitResponse.responseTypes.ERROR,
                    message: settings.translations.please_select_cryptocurrency,
                };
            });

            return () => {
                unsubscribeSetup();
            };
        }, [selectedCoin, emitResponse.responseTypes, cartTotals]);

        const coins = Array.isArray(settings.coins) ? settings.coins : [];
        const showLogos = Boolean(settings.show_crypto_logos);
        const selectedCoinObj = showLogos && selectedCoin !== 'none'
            ? coins.find((val) => val && val.ticker === selectedCoin)
            : null;
        const selectedLogoUrl = selectedCoinObj && isSafeLogoUrl(selectedCoinObj.logo)
            ? selectedCoinObj.logo.trim()
            : '';
        const showSelectedLogo = Boolean(selectedLogoUrl) && failedLogoCoin !== selectedCoin;

        const options = coins.map((val) => {
            const img = showLogos && isSafeLogoUrl(val.logo) ? val.logo.trim() : undefined;
            const crypto_name = val.name;
            return createElement(
                'option',
                {
                    value: val.ticker,
                    'data-image': img,
                    key: val.ticker,
                },
                crypto_name
            );
        });

        const wrapClasses = 'cryptapi-coin-select-wrap'
            + (showLogos ? ' has-logos' : '')
            + (showSelectedLogo ? ' has-selected-logo' : '');

        const previewNode = showLogos
            ? createElement(
                'span',
                {
                    className: 'cryptapi-coin-preview',
                    'aria-hidden': 'true',
                    hidden: !showSelectedLogo,
                },
                showSelectedLogo
                    ? createElement('img', {
                        className: 'cryptapi-coin-preview-img',
                        src: selectedLogoUrl,
                        alt: '',
                        width: 20,
                        height: 20,
                        onError: () => setFailedLogoCoin(selectedCoin),
                    })
                    : null
            )
            : null;

        return createElement('div', { className: 'form-row form-row-wide cryptapi-payment-selection' },
            createElement('p', { className: 'cryptapi-picker-description' }, settings.description),
            createElement('ul', { className: 'cryptapi-coin-list' },
                createElement('li', null,
                    createElement('label', {
                        className: 'cryptapi-sr-only',
                        htmlFor: 'cryptapi_coin',
                    }, settings.translations.please_select_cryptocurrency),
                    createElement('div', {
                        className: wrapClasses,
                        'data-show-logos': showLogos ? '1' : undefined,
                    },
                        previewNode,
                        createElement('select', {
                                name: 'cryptapi_coin',
                                id: 'cryptapi_coin',
                                className: 'input-control cryptapi-coin-select',
                                value: selectedCoin,
                                onChange: (e) => {
                                    setFailedLogoCoin(null);
                                    setSelectedCoin(e.target.value);
                                },
                            },
                            createElement('option', { value: 'none' }, settings.translations.please_select_cryptocurrency),
                            ...options
                        )
                    )
                )
            )
        );
    };

    const ReactElement = (type, props = {}, ...childs) => {
        return createElement(type, props, ...childs);
    };

    const Label = ({ components }) => {
        const { PaymentMethodLabel, PaymentMethodIcons } = components;
        const { invalidateResolutionForStore } = useDispatch('wc/store/cart');

        useEffect(() => {
            updateCoin('none', false).then((isLast) => {
                if (isLast) {
                    invalidateResolutionForStore('getCart');
                }
            })
        }, [])

        const labelComp = ReactElement(PaymentMethodLabel, {
            text: label,
        });

        const iconsComp = ReactElement(PaymentMethodIcons, {
            icons: settings.icons,
        });

        return React.createElement(
            'div',
            {
                className: name + '-payment-gateway cryptapi-payment-selection',
            },
            iconsComp,
            labelComp
        );
    };

    registerPaymentMethod({
        name,
        supports,
        ariaLabel: label,
        paymentMethodId: name,
        canMakePayment: () => true,
        label: ReactElement(Label),
        edit: createElement(Content),
        content: createElement(Content),
        placeOrderButtonLabel: button,
    });
})();
