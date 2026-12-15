# Square for Pouch

A [Pouch](https://github.com/kevinkaske/pouch) plugin that lets customers pay with [Square](https://squareup.com):

- At checkout, customers choose **Square** and pay on Square's own secure checkout page (a Square payment link).
  Card details never reach your store.
- The order is marked paid as soon as they come back to the store, or when Square's webhook says it was paid,
  whichever is first. The usual confirmation emails go out.
- Refund from the order page in Pouch, in full or in part: the money goes back through Square. Refunds you make in
  Square's own dashboard are recorded on the order too.
- If a customer doesn't pay within a day, the payment link is deleted (so it can't be paid later), and once Square
  confirms that, the order is cancelled, which puts its stock back.

Needs a version of Pouch whose plugins can add payment providers. See Pouch's
[docs/PLUGINS.md](https://github.com/kevinkaske/pouch/blob/main/docs/PLUGINS.md).

## Install

Clone this repository into your Pouch's `plugins` folder **as `square`**. Pouch knows a plugin by its folder's name,
so the folder must be called `square`, not `pouch_square`:

```sh
cd /var/www/pouch
git clone https://github.com/kevinkaske/pouch_square.git plugins/square
```

To update it later, run `git pull` in `plugins/square`.

## Set up

1. In the [Square Developer Console](https://developer.squareup.com/apps), open your application, or create one.
2. Choose **Sandbox** to test, or **Production** to take real payments, at the top of the page. Copy the **access
   token** from **Credentials** and the **location ID** from **Locations**.
3. In the Pouch admin, open **Plugins → Square**. Choose the same environment, paste the access token and location ID,
   and copy the **Webhook URL** shown on the page.
4. Back in the Developer Console, open **Webhooks → Subscriptions** and add a subscription with that URL and the
   events `payment.created`, `payment.updated`, `refund.created` and `refund.updated`. Copy its **signature key**.
5. In Pouch, paste the signature key, save, and choose **Turn on**.
6. Open **Settings → Payment**, turn on **Square** and save. Checkout now offers it.

Your store's currency must be the currency of the Square location. Square says so if it isn't, when a customer
tries to pay.

## Notes

- The store must be reachable from the internet over `https://`, so Square can send webhooks. Square signs each
  webhook with its URL, so the subscription's URL must be exactly the one on the plugin's page.
- Run Pouch's hourly `check_payments` job (see Pouch's README). It notices payments whose webhook was missed, deletes
  links nobody paid after a day, and resends refunds that got no answer.
- Square charges the amount Pouch works out (after discounts, gift cards, shipping and tax) as one line, named after
  the order, with the items listed in its note.
- Payments taken at your counter, by other apps, or by another store on the same Square account are left alone: the
  plugin only acts on Square orders it made for this store (tagged with an id the plugin keeps, so it survives a
  change of the store's address).
- A payment Square is still processing (a bank payment, say) keeps the order waiting: it isn't cancelled, and the
  customer isn't offered another way to pay until Square settles it.
- If the plugin can't confirm what became of an unpaid link (say the access token was changed to another Square
  account), the order is left waiting for you to check, rather than cancelled. Keep the same Square account while
  orders are waiting for payment.
- A refund Square accepts but turns down later stops counting, and the order's timeline says so, so you can refund
  again another way.
- Before turning the plugin off, turn Square off under **Settings → Payment** and let unpaid orders finish. While the
  plugin is off, its webhooks and refunds don't work.

## Development

The tests run inside a Pouch checkout, with Pouch's PHPUnit, against a pretend Square API. From `plugins/square`:

```sh
POUCH_TEST_DB=pouch_test ../../vendor/bin/phpunit
```

If this repository is checked out somewhere else, set `POUCH_DIR` to your Pouch folder and run that Pouch's
`vendor/bin/phpunit`. The tests use the same test database as Pouch's (never point it at one with data you want to
keep).

The plugin uses Square's REST API (version `2026-11-18`) with Pouch's HTTP client, so it needs no SDK.

## License

MIT. See [LICENSE](LICENSE).
