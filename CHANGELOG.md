# Changelog

## 1.1.0

- Fixes from a review: links are made as drafts by Square, and are now reused and expired as such; a payment still
  processing is never cancelled or paid twice; an order is only cancelled once Square confirms the link's deletion;
  two starts at once share one link; orders are tagged with the store, so stores sharing a Square account don't
  mix them up; refunds are matched by Square's refund id, a refund Square turns down later stops counting, and a
  refund webhook that arrives before the payment's is asked for again; a refund whose payment can't be looked up
  isn't reported as sent; an answer without the refund is treated as unknown and sent again with the same key.
  The store tag is now an id kept in the plugin's state, so it survives an address change; a link is only replaced
  once Square confirms the old one was cancelled; a refund Square turns down leaves its returned items returned.
  Needs the Pouch version that adds `refund_cents` and `refund_failed` payment events.

## 1.0.0

- First release: customers pay on Square's checkout page; orders are marked paid when they come back or when Square's
  webhook arrives; refunds from Pouch go back through Square, and refunds made in Square are recorded; links nobody
  paid are deleted after a day and their orders cancelled.
