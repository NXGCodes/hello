# Hello

Digital business cards on your own server, in **one PHP file**, by [NXG Codes](https://nxgcodes.com).

![A Hello business card](docs/card.png)

PHP 7.4 or newer. No database, Composer or outside services.

## Install

1. Open `hello.php` and set the password near the top.
2. Upload it and open it over HTTPS.
3. Make a card, then share its link or print its QR code.

## What it does

- As many cards as you need, each at a readable link such as `hello.php?asha-mir`
- **Save contact** adds you to the visitor's phone, photo included
- Call, WhatsApp and email buttons
- Website, address and social links
- A QR code on each card, and as an SVG file for printing
- Light or dark card

Anyone with the link can see a card, so only put on it what you would print.

On nginx, block `/hello-data/`.

## Test

```sh
python3 tests/test.py
python3 tests/qr.py    # needs python3-opencv
```

## Licence and disclaimer

MIT, see [LICENSE](LICENSE). Provided as is, without warranty. You use it at your own risk and are responsible for how you use it: read the [disclaimer](DISCLAIMER.md).
