# VEX Pay for OpenCart

VEX Pay payment extension for OpenCart 4.0.2 or later and OpenCart 3.0.4 or later (PHP 8.1 or later).

[VEX Pay](https://vexpay.app) lets businesses in Venezuela get paid in bolívares and USDT. The extension adds **VEX Pay** as a payment method: the buyer pays on VEX Pay's hosted checkout, and the OpenCart order follows the payment on its own.

> Beta. Try it with a VEX Pay test API key before taking live payments.

## Requirements

- OpenCart 4.0.2+ or 3.0.4+, PHP 8.1 or later with cURL
- A store currency of USD or VES
- A VEX Pay account and an API key (create one at https://vexpay.app)

## Install

Download the build for your OpenCart from the [latest release](https://github.com/chuventures/vexpay-opencart/releases/latest):

- OpenCart 4: `vexpay.ocmod.zip` (keep the file name; OpenCart 4 needs it)
- OpenCart 3: `vexpay-oc3.ocmod.zip`

Then in the admin: **Extensions > Installer > Upload** the zip (on OpenCart 4, click **Install** next to it), and **Extensions > Extensions > Payments > VEX Pay > Install**, then **Edit** to paste your API key.

Full guide: https://docs.vexpay.app/opencart

## Source layout

`src/` holds the logic; `oc4/` and `oc3/` are thin shells for each OpenCart version. `bin/build.php` builds both zips.

## Support

Questions and bug reports: open an issue here, or write to hi@vexpay.app.

This repository is a read-only mirror of the extension's source; releases are published from VEX Pay's main repository with a `vX.Y.Z` tag and both zips attached.

## License

MIT. See [LICENSE](LICENSE).
