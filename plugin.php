<?php
//Square for Pouch: shoppers pay on a Square payment link (Square's own checkout
//page). The order is marked paid when they come back to the store, or when
//Square's signed webhook says so; links nobody paid are deleted after a day,
//which cancels the order and frees its stock. Refunds go back through Square's
//Refunds API. Card details never reach the store.
//https://developer.squareup.com/docs/checkout-api
final class SquarePlugin extends PouchPlugin{
	public function settingsFields(){
		return array(
			'environment' => array('label' => 'Environment', 'type' => 'select', 'required' => true, 'default' => 'sandbox', 'options' => array(
				'sandbox' => 'Sandbox (for testing)',
				'production' => 'Production',
			), 'hint' => 'Use the access token and location from the same environment.'),
			'access_token' => array('label' => 'Access token', 'type' => 'secret', 'required' => true, 'max' => 200,
				'hint' => 'From your application\'s Credentials page in the Square Developer Console.'),
			'location_id' => array('label' => 'Location ID', 'required' => true, 'max' => 50,
				'hint' => 'The Square location that takes the payments, from the Locations page in the Developer Console.'),
			'signature_key' => array('label' => 'Webhook signature key', 'type' => 'secret', 'required' => true, 'max' => 200,
				'hint' => 'Shown on your webhook subscription in the Developer Console, once you\'ve added it (see the steps).'),
		);
	}

	public function validateSettings(array $settings){
		if(preg_match('/^[A-Za-z0-9_-]+$/', (string)($settings['location_id'] ?? '')) !== 1){
			return array('location_id' => 'A location ID is letters and digits, such as L88917AVBK2S5.');
		}
		return array();
	}

	public function paymentProviders(PouchPluginContext $context){
		return array($this->square($context));
	}

	public function adminDetails(PouchPluginContext $context){
		return array(
			array('label' => 'Webhook URL', 'value' => SquarePayments::webhookUrl(), 'copy' => true,
				'hint' => 'Add a webhook subscription with this URL for the payment.created, payment.updated, refund.created and refund.updated events.'),
			array('label' => 'Mode', 'value' => $this->setting('environment') === 'production' ? 'Production' : 'Sandbox: no real money moves'),
		);
	}

	public function setupSteps(PouchPluginContext $context){
		return array(
			'In the Square Developer Console (developer.squareup.com), open your application, or create one.',
			'Choose Sandbox or Production at the top. Copy the access token from Credentials and the location ID from Locations, and paste them here with the same environment.',
			'Open Webhooks → Subscriptions, add a subscription with the webhook URL below and the payment.created, payment.updated, refund.created and refund.updated events, and paste its signature key here.',
			'Save, then choose Turn on.',
			'Open Settings → Payment, turn on Square and save. Checkout now offers it.',
		);
	}

	private function square(PouchPluginContext $context){
		return new SquarePayments(
			(string)$this->setting('access_token'),
			(string)$this->setting('location_id'),
			(string)$this->setting('signature_key'),
			$this->setting('environment') === 'production',
			self::storeTag($context)
		);
	}

	//This store, among any others that share the Square account: made once and
	//kept, so it stays the same if the store's address changes
	private static function storeTag(PouchPluginContext $context){
		$tag = $context->state()['store_tag'] ?? null;
		if(!is_string($tag) || preg_match('/^[a-f0-9]{16}$/', $tag) !== 1){
			$tag = bin2hex(random_bytes(8));
			$context->saveState(array('store_tag' => $tag));
		}
		return $tag;
	}
}

final class SquarePayments implements PouchPaymentProvider, PouchRefundingProvider, PouchCapturingProvider{
	const PRODUCTION = 'https://connect.squareup.com';
	const SANDBOX = 'https://connect.squareupsandbox.com';
	//The Square API version this plugin was written for
	const VERSION = '2026-11-18';
	//A payment link is offered again for this long, then replaced, so the daily
	//check never deletes a link a shopper was just sent back to
	const REUSE_HOURS = 12;
	//A Square order made for a payment link, before it's paid
	const UNPAID_STATES = array('DRAFT', 'OPEN');

	//$store_tag: this store, among any others that share the Square account. Square
	//orders are tagged with it, so one store never acts on another's.
	public function __construct(private string $token, private string $location, private string $signature_key, private bool $production, private string $store_tag){
	}

	//Square signs each webhook with the address it was sent to
	public static function webhookUrl(){
		return appUrl('/payments/webhook/square');
	}

	public function storeTag(){
		return $this->store_tag;
	}

	public function id(): string{
		return 'square';
	}

	public function name(): string{
		return 'Square';
	}

	public function isConfigured(): bool{
		return $this->token !== '' && $this->location !== '' && $this->signature_key !== '';
	}

	public function testMode(){
		return !$this->production;
	}

	public function checkoutHint(){
		return 'Pay with a card on Square\'s secure page.';
	}

	//A payment link for what's due, as one line: Square then charges exactly the
	//amount Pouch worked out, whatever the discounts, gift cards, shipping and tax.
	//The reference is the link's id. The last attempt's link is offered again while
	//it's unpaid, recent and for the same amount; otherwise it's deleted first, and
	//a new one is only made once Square confirms the old one can't be paid. (A link
	//Square can't find is taken as deleted: keep the same Square account while
	//orders are waiting for payment.) Two starts at once for the same attempt send the
	//same idempotency key, so Square makes one link for both.
	public function start(array $order, array $items, array $settings, string $return_url, string $cancel_url, ?string $previous): array{
		$due = PouchOrders::due($order);
		if($previous !== null && self::isId($previous)){
			$old = $this->link($previous);
			$old_order = $old === null ? null : $this->squareOrder($old['order_id'] ?? null);
			if($old !== null && $old_order === null){
				throw new PouchPaymentException('Square couldn\'t find the order for this order\'s last payment link.');
			}
			if($old_order !== null){
				$payment = $this->paymentOn($old_order);
				if($payment === 'processing'){
					throw new PouchPaymentException('Square is still processing a payment for this order. It shows here once Square confirms it.');
				}
				if($payment !== null){
					throw new PouchPaymentException('Square has a payment for this order already. It shows here once Square confirms it.');
				}
				$created = strtotime((string)($old['created_at'] ?? ''));
				if(in_array($old_order['state'] ?? '', self::UNPAID_STATES, true) && (int)($old_order['total_money']['amount'] ?? -1) === $due
					&& is_string($old['url'] ?? null) && $created !== false && $created > time() - self::REUSE_HOURS * 3600){
					return array('url' => $old['url'], 'reference' => $previous);
				}
			}
			if($old !== null && $this->deleteLink($previous) !== ($old_order['id'] ?? null)){
				throw new PouchPaymentException('Square didn\'t confirm that this order\'s last payment link was cancelled.');
			}
		}
		$list = implode(', ', array_map(function($item){
			return $item['quantity'].' × '.$item['name'].($item['variant_name'] ? ' ('.$item['variant_name'].')' : '');
		}, $items));
		list($status, $answer) = $this->request('POST', '/v2/online-checkout/payment-links', array(
			'idempotency_key' => 'pouch-'.$this->store_tag.'-'.$order['id'].'-'.substr(hash('sha256', ($previous ?? '').'|'.$due.'|'.$order['currency'].'|'.intdiv(time(), 600)), 0, 16),
			'order' => array(
				'location_id' => $this->location,
				'reference_id' => (string)$order['id'],
				'metadata' => array('pouch_store' => $this->store_tag, 'pouch_order_id' => (string)$order['id'], 'pouch_order_number' => (string)$order['number']),
				'line_items' => array(array(
					'name' => mb_substr($settings['store_name'].' order '.$order['number'], 0, 500),
					'quantity' => '1',
					'note' => mb_substr($list, 0, 2000),
					'base_price_money' => array('amount' => $due, 'currency' => $order['currency']),
				)),
			),
			'checkout_options' => array('redirect_url' => $return_url),
			'pre_populated_data' => array('buyer_email' => $order['email']),
		));
		$link = $answer['payment_link'] ?? array();
		if($status !== 200 || !is_string($link['url'] ?? null) || !self::isId($link['id'] ?? null)){
			throw new PouchPaymentException('Square couldn\'t start the payment: '.$this->problem($answer));
		}
		$total = $answer['related_resources']['orders'][0]['total_money']['amount'] ?? null;
		if($total !== null && (int)$total !== $due){
			//Never send a shopper to pay a different amount than the order says
			$this->deleteLink($link['id']);
			throw new PouchPaymentException('Square calculated '.$total.' for '.$due.' due on the order.');
		}
		return array('url' => $link['url'], 'reference' => $link['id']);
	}

	//The shopper is back from Square's page, which takes the payment itself:
	//reports it, or null while Square is still processing it
	public function capture(string $reference): ?array{
		$link = $this->link($reference);
		$order = $link === null ? null : $this->squareOrder($link['order_id'] ?? null);
		$payment = $order === null ? null : $this->paymentOn($order);
		return is_array($payment) ? $payment : null;
	}

	//For attempts unpaid after a day: a payment Square has, or else the link is
	//deleted, which cancels its Square order so it can't be paid later, and the
	//store's order is cancelled. Anything less certain (a payment still
	//processing, a link this account can't find, a deletion Square didn't
	//confirm) is left for later, or for the merchant.
	public function check(string $reference): ?array{
		$link = $this->link($reference);
		$order = $link === null ? null : $this->squareOrder($link['order_id'] ?? null);
		if($order === null){
			return null;
		}
		$payment = $this->paymentOn($order);
		if($payment !== null){
			return is_array($payment) ? $payment : null;
		}
		if(($order['state'] ?? '') === 'CANCELED'){
			return array('type' => 'expired');
		}
		if(!in_array($order['state'] ?? '', self::UNPAID_STATES, true)){
			return null;
		}
		return $this->deleteLink($reference) === ($order['id'] ?? null) ? array('type' => 'expired') : null;
	}

	public function readWebhook(string $payload, array $server): ?array{
		$signature = (string)($server['HTTP_X_SQUARE_HMACSHA256_SIGNATURE'] ?? '');
		$expected = base64_encode(hash_hmac('sha256', self::webhookUrl().$payload, $this->signature_key, true));
		if($this->signature_key === '' || $signature === '' || !hash_equals($expected, $signature)){
			throw new PouchPaymentException('Square webhook rejected: the signature doesn\'t match. Check the signature key, and that the subscription\'s URL is exactly '.self::webhookUrl().'.');
		}
		$event = json_decode($payload, true);
		$type = is_array($event) ? (string)($event['type'] ?? '') : '';

		if($type === 'payment.created' || $type === 'payment.updated'){
			$payment = $event['data']['object']['payment'] ?? null;
			//A declined card is shown to the shopper on Square's page, where they can try again
			if(($payment['status'] ?? '') !== 'COMPLETED' || !self::isId($payment['order_id'] ?? null) || !self::isId($payment['id'] ?? null)){
				return null;
			}
			//Which store order it's for: Square keeps that on its order, not the payment.
			//Payments at the counter, from other apps or for other stores are left alone.
			$order_id = $this->storeOrderOf($payment['order_id']);
			if($order_id === null){
				return null;
			}
			return array('type' => 'paid', 'order_id' => $order_id, 'reference' => $payment['order_id']) + self::paidEvent($payment);
		}

		if($type === 'refund.created' || $type === 'refund.updated'){
			$refund = $event['data']['object']['refund'] ?? null;
			$status = (string)($refund['status'] ?? '');
			if(!in_array($status, array('COMPLETED', 'REJECTED', 'FAILED'), true) || !self::isId($refund['payment_id'] ?? null) || !self::isId($refund['id'] ?? null)){
				return null;
			}
			$payment = $this->payment($refund['payment_id']);
			if($payment === null || $this->storeOrderOf($payment['order_id'] ?? null) === null){
				return null;
			}
			if($status !== 'COMPLETED'){
				return array('type' => 'refund_failed', 'payment_reference' => $refund['payment_id'], 'reference' => $refund['id']);
			}
			//Matched by its id: refunds Pouch sent are marked done, others are added
			return array('type' => 'refunded', 'payment_reference' => $refund['payment_id'], 'reference' => $refund['id'],
				'refund_cents' => (int)($refund['amount_money']['amount'] ?? 0),
				'refunded_cents' => (int)($payment['refunded_money']['amount'] ?? 0), 'for_store' => true);
		}
		return null;
	}

	public function refund(string $payment_reference, int $amount_cents, string $idempotency_key): array{
		if(!self::isId($payment_reference)){
			throw new PouchPaymentException('This order has no Square payment to refund.');
		}
		//The refund must be in the payment's own currency. Nothing is sent yet, so
		//any failure here means the refund wasn't made.
		try{
			$payment = $this->payment($payment_reference);
		}catch(PouchPaymentUnknownException $e){
			throw new PouchPaymentException('Couldn\'t look up the payment in Square, so the refund wasn\'t sent ('.$e->getMessage().').');
		}
		if($payment === null){
			throw new PouchPaymentException('Square doesn\'t know this payment.');
		}
		list($status, $answer) = $this->request('POST', '/v2/refunds', array(
			'idempotency_key' => $idempotency_key,
			'payment_id' => $payment_reference,
			'amount_money' => array('amount' => $amount_cents, 'currency' => (string)($payment['amount_money']['currency'] ?? '')),
		));
		if($status >= 500 || $status === 429){
			throw new PouchPaymentUnknownException('Square: '.$this->problem($answer));
		}
		$refund = $answer['refund'] ?? null;
		if($status === 200 && (!is_array($refund) || !self::isId($refund['id'] ?? null))){
			//It may have been made: sent again later with the same key
			throw new PouchPaymentUnknownException('Square\'s answer didn\'t include the refund.');
		}
		if($status !== 200){
			throw new PouchPaymentException($this->problem($answer));
		}
		if(in_array($refund['status'] ?? '', array('REJECTED', 'FAILED'), true)){
			throw new PouchPaymentException('Square says the refund was '.strtolower($refund['status']).'.');
		}
		return array('reference' => $refund['id'], 'status' => ($refund['status'] ?? '') === 'COMPLETED' ? 'succeeded' : 'pending');
	}

	//Square's dashboard doesn't have a stable address for one payment
	public function dashboardUrl(string $payment_reference): ?string{
		return null;
	}

	//The store order a Square order was made for, or null when it isn't this store's
	private function storeOrderOf($square_order_id){
		$order = $this->squareOrder($square_order_id) ?? array();
		$id = (string)($order['metadata']['pouch_order_id'] ?? '');
		if(preg_match('/^\d+$/', $id) !== 1 || (string)($order['reference_id'] ?? '') !== $id
			|| ($order['metadata']['pouch_store'] ?? null) !== $this->store_tag || ($order['location_id'] ?? null) !== $this->location){
			return null;
		}
		return (int)$id;
	}

	//What's been paid on a Square order: a paid event for a completed payment,
	//'processing' while one is underway (or can't be seen), or null for none
	private function paymentOn(array $order){
		$processing = false;
		foreach(is_array($order['tenders'] ?? null) ? $order['tenders'] : array() as $tender){
			$payment = self::isId($tender['payment_id'] ?? null) ? $this->payment($tender['payment_id']) : null;
			$status = $payment['status'] ?? '';
			if($status === 'COMPLETED' && self::isId($payment['id'] ?? null)){
				return array('type' => 'paid') + self::paidEvent($payment);
			}
			if(!in_array($status, array('FAILED', 'CANCELED'), true)){
				$processing = true;
			}
		}
		return $processing ? 'processing' : null;
	}

	private static function paidEvent(array $payment){
		return array(
			'payment_reference' => $payment['id'],
			'amount_cents' => (int)($payment['amount_money']['amount'] ?? 0),
			'currency' => strtoupper((string)($payment['amount_money']['currency'] ?? '')),
		);
	}

	//GETs return null for 404; other failures throw, so the caller tries again later
	private function get($path, $key){
		list($status, $answer) = $this->request('GET', $path);
		if($status === 404){
			return null;
		}
		if($status !== 200 || !is_array($answer[$key] ?? null)){
			throw new PouchPaymentUnknownException('Square: '.$this->problem($answer));
		}
		return $answer[$key];
	}

	private function link($link_id){
		return self::isId($link_id) ? $this->get('/v2/online-checkout/payment-links/'.$link_id, 'payment_link') : null;
	}

	private function squareOrder($order_id){
		return self::isId($order_id) ? $this->get('/v2/orders/'.$order_id, 'order') : null;
	}

	private function payment($payment_id){
		return self::isId($payment_id) ? $this->get('/v2/payments/'.$payment_id, 'payment') : null;
	}

	//Deleting a link cancels its Square order
	//(https://developer.squareup.com/docs/checkout-api/manage-checkout). Returns
	//the cancelled order's id, or null when the link was already gone.
	private function deleteLink($link_id){
		list($status, $answer) = $this->request('DELETE', '/v2/online-checkout/payment-links/'.$link_id);
		if($status === 404){
			return null;
		}
		if($status !== 200){
			throw new PouchPaymentException('Square couldn\'t delete the old payment link: '.$this->problem($answer));
		}
		return is_string($answer['cancelled_order_id'] ?? null) ? $answer['cancelled_order_id'] : null;
	}

	private static function isId($id){
		return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,192}$/', $id) === 1;
	}

	//Square's error, briefly
	private function problem(array $answer){
		$error = $answer['errors'][0] ?? null;
		if(!is_array($error)){
			return 'no answer.';
		}
		return rtrim((string)($error['detail'] ?? $error['code'] ?? 'an unknown error'), '.').(isset($error['code']) ? ' ('.$error['code'].')' : '').'.';
	}

	//Returns array(status, decoded JSON answer)
	private function request($method, $path, ?array $body = null){
		$options = array('headers' => array(
			'Authorization' => 'Bearer '.$this->token,
			'Square-Version' => self::VERSION,
			'Accept' => 'application/json',
		), 'https_only' => true, 'connect_timeout' => 10, 'timeout' => 30);
		if($body !== null){
			$options['json'] = $body;
		}
		try{
			$response = PoochHttp::request($method, ($this->production ? self::PRODUCTION : self::SANDBOX).$path, $options);
		}catch(PoochHttpException $e){
			throw new PouchPaymentUnknownException('Couldn\'t reach Square: '.$e->getMessage());
		}
		$answer = json_decode($response->body, true);
		return array($response->status, is_array($answer) ? $answer : array());
	}
}
