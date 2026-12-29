<p align="center"><img src="https://raw.githubusercontent.com/nagorikpay/nagorikpay/main/assets/logo.png" alt="NagorikPay" width="340" /></p>

# NagorikPay for Easy Digital Downloads

Accept payments in your Easy Digital Downloads store through [NagorikPay](https://nagorikpay.com) — bKash, Nagad, Rocket, Upay and bank.

## Requirements

- WordPress with Easy Digital Downloads installed and active
- PHP 7.2 or later
- A NagorikPay merchant account and brand API key

## Installation

1. Download this repository as a ZIP.
2. In WordPress Admin, go to **Plugins > Add New > Upload Plugin** and upload the ZIP.
3. Activate **NagorikPay for Easy Digital Downloads**.

## Configuration

1. Go to **Downloads > Settings > Payments**.
2. Enable **NagorikPay** in the payment gateways list.
3. Open the **NagorikPay** settings section and enter:
   - **API Key** — your NagorikPay brand API key
   - **Webhook Secret** — webhook signing secret from NagorikPay (leave empty to sign with the API key)
   - **Currency Rate to BDT** — conversion rate used when the store currency is not BDT (e.g. `110` for USD)

## How it works

- The customer chooses NagorikPay at checkout and is redirected to the NagorikPay payment page to pay with bKash, Nagad, Rocket, Upay or bank.
- NagorikPay sends a signed webhook to `/?edd-listener=nagorikpay` on your site.
- The plugin verifies the webhook HMAC signature, verifies the transaction server-to-server with NagorikPay, and checks that the payment reference and paid BDT amount match before marking the payment complete. Already-complete payments are never processed twice.

## Support

- Website: https://nagorikpay.com
- Email: support@nagorikpay.com
- Developer docs: https://nagorikpay.com/developers
