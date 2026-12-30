[<img src="https://i.imgur.com/IfMAa7E.png" width="300"/>](image.png)

# CryptAPI – Crypto Payment Gateway for WooCommerce
Accept Bitcoin, Ethereum, USDT, USDC, Solana and other cryptocurrency payments in WooCommerce. No sign-up: funds go straight to your wallet.

### Requirements:

```
PHP >= 7.4
WordPress >= 7.0
WooCommerce >= 11.2
```

### Description

Accept payments in Bitcoin, Ethereum, Bitcoin Cash, Litecoin, BNB, USDT, SHIB, DOGE and many more directly to your crypto wallet, without any sign-ups or lengthy processes.
All you need is to provide your crypto address and verify your domain once.

#### Allow users to pay with crypto directly on your store

The CryptAPI plugin extends WooCommerce, allowing you to get paid in crypto directly on your store, with a simple setup and no sign-ups required.

#### Accepted cryptocurrencies & tokens include:

* (BTC) Bitcoin
* (ETH) Ethereum
* (BCH) Bitcoin Cash
* (LTC) Litecoin
* (TRX) Tron
* (BNB) Binance Coin
* (USDT) USDT
* (USDC) USDC
* (SHIB) Shiba Inu
* (DOGE) Dogecoin
* (POL) Polygon
* (SOL) Solana

among many others, for a full list of the supported cryptocurrencies and tokens, check [this page](https://cryptapi.io/cryptocurrencies/).

Stablecoins include USDT on TRC20 (Tron), ERC20, BEP20, Polygon, Solana, Base and TON, and USDC on ERC20, BEP20, Polygon, Solana, Base and Arbitrum.

#### Features

* Works with both the WooCommerce block checkout and the classic checkout
* Supports WooCommerce Subscriptions
* Supports WooCommerce HPOS (High-Performance Order Storage)
* QR codes with or without the amount
* Handles partial payments and shows a payment history on the order page
* Payment tolerance for small underpayments
* Cancels unpaid orders after a time you choose
* Can add service and blockchain fees at checkout
* Light and dark color schemes
* Translated into German, Spanish, French, Italian, Portuguese, Russian, Ukrainian and Chinese

#### Auto-value conversion

CryptAPI plugin will attempt to automatically convert the value you set on your store to the cryptocurrency your customer chose.
Exchange rates are fetched every 5 minutes.

Supported currencies for automatic exchange rates are:

* (USD) United States Dollar
* (EUR) Euro
* (GBP) Great Britain Pound
* (CAD) Canadian Dollar
* (JPY) Japanese Yen
* (AED) UAE Dollar
* (MYR) Malaysian Ringgit
* (IDR) Indonesian Rupiah
* (THB) Thai Baht
* (CHF) Swiss Franc
* (COP) Colombian Peso
* (SGD) Singapore Dollar
* (RUB) Russian Ruble
* (ZAR) South African Rand
* (TRY) Turkish Lira
* (LKR) Sri Lankan Rupee
* (XAF) CFA Franc
* (RON) Romanian Leu
* (BGN) Bulgarian Lev
* (HUF) Hungarian Forint
* (CZK) Czech Koruna
* (PHP) Philippine Peso
* (PLN) Poland Zloti
* (UGX) Uganda Shillings
* (MXN) Mexican Peso
* (INR) Indian Rupee
* (HKD) Hong Kong Dollar
* (CNY) Chinese Yuan
* (BRL) Brazilian Real
* (DKK) Danish Krone

If your WooCommerce's currency is none of the above, the exchange rates will default to USD.
If you're using WooCommerce in a different currency not listed here and need support, please [contact us](https://cryptapi.io) via our live chat.

**Note:** CryptAPI will not exchange your crypto for FIAT or other crypto, just convert the value.

#### Why choose CryptAPI?

CryptAPI has no setup fees, no monthly fees, no hidden costs, and you don't even need to sign-up!
Simply set your crypto addresses, verify your domain and you're ready to go. As soon as your customers pay we forward your earnings directly to your own wallet.

CryptAPI has a low 1% fee on the transactions processed. No hidden costs.
For more info on our fees [click here](https://cryptapi.io/fees/).

### Installation

#### Using The WordPress Dashboard

1. Go to Plugins > Add New Plugin in the WordPress dashboard
2. Search for 'CryptAPI Crypto Payment Gateway for WooCommerce'
3. Click 'Install Now'
4. Activate the plugin on the Plugin dashboard

#### Uploading in WordPress Dashboard

1. Go to Plugins > Add New Plugin in the WordPress dashboard
2. Click 'Upload Plugin'
3. Select `woocommerce-cryptapi.zip` from your computer
4. Click 'Install Now'
5. Activate the plugin in the Plugin dashboard

#### Using FTP

1. Download `woocommerce-cryptapi.zip`
2. Extract the `woocommerce-cryptapi` directory to your computer
3. Upload the `woocommerce-cryptapi` directory to the `/wp-content/plugins/` directory
4. Activate the plugin in the Plugin dashboard

#### Updating

Automatic updates should work like a charm; as always though, ensure you backup your site just in case.

### Configuration

1. Go to WooCommerce settings
2. Select the "Payments" tab
3. Activate the payment method (if inactive)
4. Set the name you wish to show your users on Checkout (for example: "Cryptocurrency")
5. Fill the payment method's description (for example: "Pay with cryptocurrency")
6. Select which cryptocurrencies you wish to accept (control + click to select many)
7. Input your addresses to the cryptocurrencies you selected. This is where your funds will be sent to, so make sure the addresses are correct.
8. Click "Save Changes"
9. Verify your store's domain at [cryptapi.io/verify_domain](https://cryptapi.io/verify_domain/), with a DNS TXT record or an HTTPS file. You only need to do this once, but customers can't pay with CryptAPI until you do. When you're done, click "I've verified my domain, hide this notice" on the settings page.
10. All done!

### Frequently Asked Questions

#### Do I need an API key?

No. You just need to insert your crypto address of the cryptocurrencies you wish to accept and verify your domain once (see below). Whenever a customer pays, the money will be automatically and instantly forwarded to your address.

#### Do I need to verify my domain?

Yes. CryptAPI only creates payment addresses for verified domains, so customers can't pay until you verify the domain your store runs on. You only need to do it once, at [cryptapi.io/verify_domain](https://cryptapi.io/verify_domain/), with a DNS TXT record or an HTTPS file. You don't need an account.

A DNS record also covers your subdomains. An HTTPS file covers only the exact host, so `www.example.com` and `example.com` count as two domains. Payment addresses you already created keep working. Our [step-by-step guide](https://docs.cryptapi.io/kb/developers/how-to-verify-your-callback-domain) shows how.

#### How long do payments take before they're confirmed?

This depends on the cryptocurrency you're using. Bitcoin usually takes up to 11 minutes, Ethereum usually takes less than a minute.

#### Is there a minimum for a payment?

Yes, the minimums change according to the chosen cryptocurrency and can be checked [here](https://cryptapi.io/cryptocurrencies/).
If the WooCommerce order total is below the chosen cryptocurrency's minimum, an error is raised to the user.

#### Where can I find more documentation on your service?

You can find more documentation about our service on our [get started](https://cryptapi.io/get-started) page, our [technical documentation](https://docs.cryptapi.io/) page or our [eCommerce](https://cryptapi.io/ecommerce/) page.
If there's anything else you need that is not covered on those pages, please get in touch with us, we're here to help you!

#### Where can I get support? 

The easiest and fastest way is via our live chat on our [website](https://cryptapi.io) or via our [contact form](https://cryptapi.io/contacts/).

### Screenshots

1. Payment page with the amount and Bitcoin address
2. Choosing a cryptocurrency at checkout
3. QR codes with and without the amount on mobile
4. Partial payment and remaining balance
5. Waiting for network confirmation
6. Payment confirmed
7. QR code, color scheme and order settings

### Changelog 

#### 1.0
* Initial release.

#### 2.0
* New coins
* Updated codebase
* New API URL

#### 3.0
* UI Improvements
* Minor Bug Fixes

#### 3.0.2
* New setting to show QR Code by default
* UI Improvements
* Minor Bug Fixes

#### 3.1
* Add support for WooCommerce Subscriptions plugin
* Add new feature to refresh values based on store owner preferences
* Add new feature to cancel orders if they take more than selected time to pay

#### 3.2
* Add support for WooCommerce Subscriptions plugin
* Add new feature to refresh values based on store owner preferences
* Add new feature to cancel orders if they take more than selected time to pay

#### 3.2.1
* Add translations for multiple languages

#### 4.0
* New settings and color schemes to fit dark mode
* New settings to add CryptAPI's services fees to the checkout
* New settings to add blockchain fees to the checkout
* Upgrade the settings
* UI Improvements
* Minor fixes

#### 4.0.1
* Minor fixes

#### 4.0.2
* Minor fixes

#### 4.0.3
* Minor fixes

#### 4.0.4
* Minor fixes

#### 4.0.5
* UI Improvements

#### 4.0.6
* Disable QR Code with value in certain currencies due to some wallets not supporting it

#### 4.0.7
* Minor fixes

#### 4.1
* Added a history of transactions to the order payment page
* Better handling of partial payments
* Minor fixes
* UI Improvements

#### 4.2
* Improved algorithm
* Minor fixes
* UI Improvements

#### 4.2.1
* Minor fixes

#### 4.2.2
* Minor fixes

#### 4.2.3
* Minor fixes

#### 4.2.4
* Minor fixes

#### 4.3
* Improve calculations
* Minor fixes

#### 4.3.1
* Minor fixes

#### 4.3.2
* Minor fixes

#### 4.3.3
* Minor fixes

#### 4.3.4
* Feature to enable marking virtual products order as completed instead of processing
* Minor fixes

#### 4.4
* Support CryptAPI Pro
* Minor fixes

#### 4.4.1
* Minor fixes

#### 4.4.2
* Minor fixes

#### 4.4.3
* Minor fixes

#### 4.4.3
* Minor fixes
* Improved algorithm

#### 4.5.0
* Minor fixes
* Improved algorithm
* Added cryptocurrencies logos to the checkout

#### 4.5.1
* Minor fixes

#### 4.5.2
* Minor fixes

#### 4.6.0
* New BlockBee API Url
* Minor fixes

#### 4.6.1
* Minor fixes

#### 4.6.2
* New mechanisms to detect callbacks even if they fail
* Minor fixes
* Added new languages

#### 4.6.3
* Minor fixes

#### 4.6.4
* Minor fixes

#### 4.6.5
* Added option to check for failed callbacks
* Minor fixes

#### 4.6.6
* Minor fixes

#### 4.6.7
* Minor fixes

#### 4.6.8
* Minor fixes

#### 4.6.9
* Minor fixes

#### 4.7.0
* Minor fixes
* Improvements on the callback processing algorithm

#### 4.7.1
* Minor fixes
* Improvements on the callback processing algorithm

#### 4.7.2
* Minor fixes

#### 4.7.3
* Minor fixes

#### 4.7.4
* Minor fixes

#### 4.7.5
* Minor fixes

#### 4.7.6
* Performance improvements
* Minor fixes

#### 4.7.7
* Minor fixes

#### 4.7.8
* Minor fixes

#### 4.7.9
* Support for WooCommerce HPOS.
* Minor fixes

#### 4.7.10
* Add new choices for order cancellation.

#### 4.7.11
* Minor fixes and improvements

#### 4.7.12
* Minor fixes and improvements

#### 4.8.0
* Support for new languages: German, French, Ukrainian, Russian and Chinese.

#### 4.8.1
* Minor fixes and improvements

#### 4.8.2
* Minor fixes and improvements

#### 4.8.3
* Minor improvements

#### 4.8.4
* Minor improvements

#### 4.8.5
* Minor improvements

#### 4.8.6
* Minor improvements

#### 4.8.7
* Minor fixes
* Minor improvements

#### 4.8.8
* Minor fixes
* Minor improvements

#### 5.0.0
* Now supports WordPress Blocks.
* Bug fixes.

#### 5.0.1
* Bug fixes.

#### 5.0.2
* Bug fixes.

#### 5.1.0
* Callback improvements
* Minor bugfixes

#### 5.1.1
* Callback improvements

#### 5.1.2
* Minor bugfixes

#### 5.1.3
* Minor bugfixes

#### 5.1.4
* Minor bugfixes
* Add a refresh coins option

#### 5.1.5
* Added payment tolerance option to handle minor payment discrepancies
* Minor bugfixes

#### 5.1.6
* Show minimum transaction amount on the payment page
* Translation fixes
* Minor bugfixes

#### 5.2.0
* Bugfixes and security hardening

#### 5.2.1
* Version bump

#### 5.2.2
* Minor improvements

#### 5.2.3
* Version bump

#### 5.2.4
* Minor improvements

#### 5.2.5
* Domain verification notice
* New plugin name
* Translation updates

#### 5.2.6
* Button to hide the domain verification notice

#### 5.2.7
* Bugfixes

#### 5.2.8
* Bugfixes

#### 6.0.0
* Redesigned payment page
* Payment details now appear before the order details
* QR codes now appear automatically
* Improved the cryptocurrency selector at checkout
* Improved payment status and transaction history updates
* Improved stylesheet loading on the payment page
* Removed the plugin’s dependency on jQuery
* Translation updates
* Minor bugfixes

#### 6.0.1
* New installs now cancel unpaid orders after 1 hour by default. Your saved setting does not change
* Partly paid orders now wait for your review when the time to pay runs out
* Payments that are too large, or arrive late, twice or to an old address, are now noted on the order
* Payments that arrive within 5 minutes of a price update are now accepted at the previous price
* If you change the total of an unpaid order, the amount to pay now changes with it
* Fixed orders that stayed unpaid after a second payment attempt or a price update
* Fixed "Check for Callbacks" in stores that use a BlockBee API key
* The payment details of an order are now read-only on the order page
* Paid orders that you put on hold now stay on hold until you change them
* Fixed payments that could be lost when the shop updated an order page opened before the payment
* The first quote now always uses the order's currency
* The block checkout now accepts orders worth exactly the minimum
* Closed orders no longer show the payment details
* Translation updates
* Minor bugfixes

### Upgrade Notice

#### 6.0.1
* New installs now cancel unpaid orders after 1 hour by default; your saved setting does not change. Partly paid orders now wait for your review when the time to pay runs out.

#### 6.0.0
* Redesigned payment page. The “QR Code by default” setting was removed. Available QR codes now appear automatically while payment is due.

#### 4.3
* Please be sure to enable the PHP extension BCMath before upgrading to this version.
