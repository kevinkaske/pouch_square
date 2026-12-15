<?php
require_once ROOT.'/tests/Integration/DatabaseTestCase.php';

//The Square plugin against a pretend Square API: each request is answered by the
//first route whose "METHOD path" pattern matches, and remembered
final class SquareTest extends DatabaseTestCase{
	const KEY = 'signature-key-1';
	const LOCATION = 'LOC123';

	private array $requests = array();
	private array $routes = array();
	private $address;
	private SquarePayments $square;

	protected function setUp(): void{
		global $config;
		parent::setUp();
		$this->address = $config['address'] ?? null;
		$config['address'] = 'https://shop.example.com';
		$this->requests = array();
		$this->routes = array();
		PoochHttp::fake(function($sent){
			$path = parse_url($sent['url'], PHP_URL_PATH);
			$this->requests[] = $sent + array('path' => $path, 'json' => json_decode((string)$sent['body'], true));
			foreach($this->routes as $pattern => $answer){
				if(preg_match('#^'.$pattern.'$#', $sent['method'].' '.$path) === 1){
					return array($answer[0], json_encode($answer[1]));
				}
			}
			return array(404, json_encode(array('errors' => array(array('category' => 'INVALID_REQUEST_ERROR', 'code' => 'NOT_FOUND', 'detail' => 'Not found.')))));
		});
		PouchPlugins::forget();
		PouchPayments::$db = $this->db;
		PouchPlugins::saveSettings($this->db, 'square', array('environment' => 'sandbox', 'access_token' => 'EAAA-token', 'location_id' => self::LOCATION, 'signature_key' => self::KEY));
		PouchPlugins::setEnabled($this->db, 'square', true);
		$this->square = PouchPayments::provider('square', array());
	}

	protected function tearDown(): void{
		global $config;
		$config['address'] = $this->address;
		PoochHttp::fake(null);
		PouchPlugins::forget();
		PouchPayments::$db = null;
	}

	//2 × $25 + $5 shipping = $55, paid with Square
	private function order(): array{
		$items = array($this->product(array('price_cents' => 2500, 'inventory' => 5)) => 2);
		$placed = PouchOrders::place($this->db, new PouchCart($items), $this->customer(), PouchSettings::DEFAULTS, 'square');
		return $this->reload($placed['id']);
	}

	private function reload(int $id): array{
		$this->db->where('id', $id);
		return $this->db->getOne('orders');
	}

	private function sent(string $method, string $path): array{
		foreach(array_reverse($this->requests) as $request){
			if($request['method'] === $method && $request['path'] === $path){
				return $request;
			}
		}
		$this->fail('No '.$method.' '.$path);
	}

	private function linked(int $amount, string $order_id = 'SQORDER1'): array{
		return array(200, array(
			'payment_link' => array('id' => 'LINK1', 'version' => 1, 'order_id' => $order_id, 'url' => 'https://sandbox.square.link/u/LINK1'),
			'related_resources' => array('orders' => array(array('id' => $order_id, 'total_money' => array('amount' => $amount, 'currency' => 'USD')))),
		));
	}

	//Square makes a payment link's order as a draft
	private function squareOrder(array $order, string $id = 'SQORDER1', string $location = self::LOCATION, array $extra = array()): void{
		$this->routes['GET /v2/orders/'.$id] = array(200, array('order' => $extra + array('id' => $id, 'location_id' => $location, 'reference_id' => (string)$order['id'],
			'metadata' => array('pouch_store' => $this->square->storeTag(), 'pouch_order_id' => (string)$order['id'], 'pouch_order_number' => (string)$order['number']), 'state' => 'DRAFT',
			'total_money' => array('amount' => 5500, 'currency' => 'USD'))));
	}

	private function link(string $id = 'LINK1', string $order_id = 'SQORDER1'): void{
		$this->routes['GET /v2/online-checkout/payment-links/'.$id] = array(200, array('payment_link' => array('id' => $id, 'version' => 1, 'order_id' => $order_id, 'url' => 'https://sandbox.square.link/u/'.$id, 'created_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 600))));
	}

	private function payment(string $status = 'COMPLETED', int $amount = 5500): void{
		$this->routes['GET /v2/payments/PAY1'] = array(200, array('payment' => array('id' => 'PAY1', 'status' => $status, 'order_id' => 'SQORDER1',
			'amount_money' => array('amount' => $amount, 'currency' => 'USD'), 'refunded_money' => array('amount' => 0, 'currency' => 'USD'))));
	}

	private function refundEvent(string $id, string $status, int $amount = 1000, string $type = 'refund.updated'): array{
		return array('type' => $type, 'data' => array('object' => array('refund' => array('id' => $id, 'status' => $status, 'payment_id' => 'PAY1',
			'amount_money' => array('amount' => $amount, 'currency' => 'USD')))));
	}

	//An order whose shopper is on Square's page
	private function started(): array{
		$order = $this->order();
		$this->routes['POST /v2/online-checkout/payment-links'] = $this->linked(5500);
		PouchPayments::start($this->db, $this->square, $order, PouchSettings::DEFAULTS);
		unset($this->routes['POST /v2/online-checkout/payment-links']);
		$this->link();
		$this->squareOrder($order);
		return $this->reload($order['id']);
	}

	private function tendered(array $order): void{
		$this->squareOrder($order, 'SQORDER1', self::LOCATION, array('tenders' => array(array('id' => 'T1', 'type' => 'CARD', 'payment_id' => 'PAY1'))));
	}

	public function testComingBackFromSquareMarksTheOrderPaid(): void{
		$order = $this->started();
		//Not paid yet
		$this->assertSame(array('pending', null), PouchPayments::complete($this->db, $this->square, $order, ''));
		$this->tendered($order);
		$this->payment('APPROVED');
		$this->assertSame(array('pending', null), PouchPayments::complete($this->db, $this->square, $order, ''));
		$this->payment();
		$this->assertSame(array('paid', (int)$order['id']), PouchPayments::complete($this->db, $this->square, $order, ''));
		$paid = $this->reload($order['id']);
		$this->assertSame(array('paid', 'PAY1'), array($paid['status'], $paid['payment_reference']));
	}

	public function testALinkNobodyPaidIsDeletedAndTheOrderCancelled(): void{
		$order = $this->started();
		$this->routes['DELETE /v2/online-checkout/payment-links/LINK1'] = array(200, array('id' => 'LINK1', 'cancelled_order_id' => 'SQORDER1'));
		$this->assertSame(array(), PouchPayments::checkStale($this->db, array(), time() + 25 * 3600));
		$this->sent('DELETE', '/v2/online-checkout/payment-links/LINK1');
		$this->assertSame('cancelled', $this->reload($order['id'])['status']);
	}

	public function testALinkPaidAfterAllIsMarkedPaidInsteadOfCancelled(): void{
		$order = $this->started();
		$this->tendered($order);
		$this->payment();
		$this->assertSame(array((int)$order['id']), PouchPayments::checkStale($this->db, array(), time() + 25 * 3600));
		$this->assertSame('paid', $this->reload($order['id'])['status']);
		foreach($this->requests as $request){
			$this->assertNotSame('DELETE', $request['method']);
		}
	}

	public function testALinkSquareCantBeAskedAboutIsLeftForLater(): void{
		$order = $this->started();
		$this->routes['GET /v2/online-checkout/payment-links/LINK1'] = array(503, array());
		PouchPayments::checkStale($this->db, array(), time() + 25 * 3600);
		$this->assertSame('pending', $this->reload($order['id'])['status']);
	}

	public function testPayingAgainReusesTheOpenLinkOrReplacesIt(): void{
		$order = $this->started();
		$this->assertSame('https://sandbox.square.link/u/LINK1', PouchPayments::start($this->db, $this->square, $order, PouchSettings::DEFAULTS));
		$this->assertCount(0, array_filter($this->requests, function($r){ return $r['method'] !== 'GET' && $r['path'] !== '/v2/online-checkout/payment-links'; }));

		//The amount changed: the old link is deleted, so it can't be paid as well
		$this->routes['GET /v2/orders/SQORDER1'][1]['order']['total_money']['amount'] = 9900;
		$this->routes['DELETE /v2/online-checkout/payment-links/LINK1'] = array(200, array('id' => 'LINK1', 'cancelled_order_id' => 'SQORDER1'));
		$this->routes['POST /v2/online-checkout/payment-links'] = $this->linked(5500, 'SQORDER2');
		$this->routes['POST /v2/online-checkout/payment-links'][1]['payment_link']['id'] = 'LINK2';
		PouchPayments::start($this->db, $this->square, $order, PouchSettings::DEFAULTS);
		$this->sent('DELETE', '/v2/online-checkout/payment-links/LINK1');
		$this->assertSame('LINK2', $this->reload($order['id'])['payment_reference']);
	}

	public function testPayingAgainAfterSquareTookThePaymentIsRefused(): void{
		$order = $this->started();
		$this->tendered($order);
		$this->payment();
		$this->expectExceptionMessage('Square has a payment for this order already');
		PouchPayments::start($this->db, $this->square, $order, PouchSettings::DEFAULTS);
	}

	private function webhook(array $event, ?string $signature = null): ?array{
		$payload = json_encode($event);
		$signature ??= base64_encode(hash_hmac('sha256', 'https://shop.example.com/payments/webhook/square'.$payload, self::KEY, true));
		return $this->square->readWebhook($payload, array('HTTP_X_SQUARE_HMACSHA256_SIGNATURE' => $signature));
	}

	private function paymentEvent(string $status, int $amount = 5500, string $order_id = 'SQORDER1', string $type = 'payment.updated'): array{
		return array('merchant_id' => 'M1', 'type' => $type, 'event_id' => 'E'.random_int(1, 99999), 'data' => array('type' => 'payment', 'id' => 'PAY1', 'object' => array('payment' => array(
			'id' => 'PAY1', 'status' => $status, 'order_id' => $order_id, 'location_id' => self::LOCATION,
			'amount_money' => array('amount' => $amount, 'currency' => 'USD'), 'total_money' => array('amount' => $amount, 'currency' => 'USD'),
		))));
	}

	public function testTheProviderComesFromThePlugin(): void{
		$this->assertInstanceOf(SquarePayments::class, $this->square);
		$this->assertTrue($this->square->isConfigured());
		$this->assertTrue($this->square->testMode());
		$this->assertSame('square', PouchPayments::pluginOf('square', array()));
		$this->assertSame(array('square' => 'Square'), PouchPayments::available(array()));

		PouchPlugins::setEnabled($this->db, 'square', false);
		$this->assertNull(PouchPayments::provider('square', array()));
	}

	public function testTheSettingsAreChecked(): void{
		$plugin = PouchPlugins::load($this->db, 'square');
		list(, $errors) = PouchPlugins::validateSettings($plugin, array('environment' => 'production', 'access_token' => 'x', 'location_id' => 'not a location', 'signature_key' => 'y'), array());
		$this->assertArrayHasKey('location_id', $errors);
		list($clean, $errors) = PouchPlugins::validateSettings($plugin, array('environment' => 'production', 'access_token' => 'x', 'location_id' => 'L88917AVBK2S5', 'signature_key' => 'y'), array());
		$this->assertSame(array(), $errors);
		$this->assertSame('production', $clean['environment']);
	}

	public function testStartMakesAPaymentLinkForWhatsDue(): void{
		$order = $this->order();
		$this->routes['POST /v2/online-checkout/payment-links'] = $this->linked(5500);
		$url = PouchPayments::start($this->db, $this->square, $order, PouchSettings::DEFAULTS);
		$this->assertSame('https://sandbox.square.link/u/LINK1', $url);
		$this->assertSame('LINK1', $this->reload($order['id'])['payment_reference']);

		$sent = $this->sent('POST', '/v2/online-checkout/payment-links');
		$this->assertStringStartsWith('https://connect.squareupsandbox.com/', $sent['url']);
		$this->assertSame('Bearer EAAA-token', $sent['headers']['Authorization']);
		$this->assertSame(SquarePayments::VERSION, $sent['headers']['Square-Version']);
		$body = $sent['json'];
		$this->assertStringStartsWith('pouch-'.$this->square->storeTag().'-'.$order['id'].'-', $body['idempotency_key']);
		$this->assertSame($this->square->storeTag(), $body['order']['metadata']['pouch_store']);
		$this->assertSame(self::LOCATION, $body['order']['location_id']);
		$this->assertSame((string)$order['id'], $body['order']['reference_id']);
		$this->assertSame((string)$order['id'], $body['order']['metadata']['pouch_order_id']);
		$this->assertSame(array('amount' => 5500, 'currency' => 'USD'), $body['order']['line_items'][0]['base_price_money']);
		$this->assertSame('1', $body['order']['line_items'][0]['quantity']);
		$this->assertStringContainsString('2 × ', $body['order']['line_items'][0]['note']);
		$this->assertSame(appUrl('/payments/complete/square?order='.$order['access_token']), $body['checkout_options']['redirect_url']);
		$this->assertSame($order['email'], $body['pre_populated_data']['buyer_email']);
	}

	public function testStartRefusesADifferentAmountOrAnError(): void{
		$order = $this->order();
		$this->routes['POST /v2/online-checkout/payment-links'] = $this->linked(5400);
		try{
			$this->square->start($order, array(), PouchSettings::DEFAULTS, 'https://shop.example.com/r', 'https://shop.example.com/c', null);
			$this->fail('a different amount is refused');
		}catch(PouchPaymentException $e){
			$this->assertStringContainsString('5400', $e->getMessage());
		}
		$this->routes['POST /v2/online-checkout/payment-links'] = array(400, array('errors' => array(array('category' => 'INVALID_REQUEST_ERROR', 'code' => 'INVALID_VALUE', 'detail' => 'Currency must match the location\'s currency.'))));
		$this->expectExceptionMessage('Currency must match the location\'s currency (INVALID_VALUE).');
		$this->square->start($order, array(), PouchSettings::DEFAULTS, 'https://shop.example.com/r', 'https://shop.example.com/c', null);
	}

	public function testAPaidWebhookMarksTheOrderPaid(): void{
		$order = $this->order();
		$this->db->where('id', $order['id']);
		$this->db->update('orders', array('payment_reference' => 'LINK1'));
		$this->squareOrder($order);

		$this->assertNull($this->webhook($this->paymentEvent('APPROVED')), 'not paid yet');
		$this->assertCount(0, $this->requests, 'without asking Square');

		$event = $this->webhook($this->paymentEvent('COMPLETED'));
		$this->assertSame(array('type' => 'paid', 'order_id' => (int)$order['id'], 'reference' => 'SQORDER1', 'payment_reference' => 'PAY1', 'amount_cents' => 5500, 'currency' => 'USD'), $event);
		$this->assertSame((int)$order['id'], PouchPayments::handle($this->db, $this->square, $event));
		$paid = $this->reload($order['id']);
		$this->assertSame('paid', $paid['status']);
		$this->assertSame('PAY1', $paid['payment_reference']);

		//payment.created and payment.updated both say so: once is enough
		$this->assertNull(PouchPayments::handle($this->db, $this->square, $this->webhook($this->paymentEvent('COMPLETED', 5500, 'SQORDER1', 'payment.created'))));
		$this->db->where('order_id', $order['id']);
		$this->db->where('message', '%already%', 'LIKE');
		$this->assertSame(0, (int)$this->db->getValue('order_events', 'COUNT(*)'));
	}

	public function testAWrongAmountIsntMarkedPaid(): void{
		$order = $this->order();
		$this->squareOrder($order);
		PouchPayments::handle($this->db, $this->square, $this->webhook($this->paymentEvent('COMPLETED', 100)));
		$this->assertSame('pending', $this->reload($order['id'])['status']);
	}

	public function testOtherPaymentsAreLeftAlone(): void{
		$order = $this->order();
		//Rung up at the counter: no store order behind it
		$this->routes['GET /v2/orders/POS1'] = array(200, array('order' => array('id' => 'POS1', 'location_id' => self::LOCATION, 'state' => 'COMPLETED')));
		$this->assertNull($this->webhook($this->paymentEvent('COMPLETED', 5500, 'POS1')));
		//Another location's order that claims to be one of the store's
		$this->squareOrder($order, 'OTHER1', 'LOC999');
		$this->assertNull($this->webhook($this->paymentEvent('COMPLETED', 5500, 'OTHER1')));
		//Square doesn't know it
		$this->assertNull($this->webhook($this->paymentEvent('COMPLETED', 5500, 'GONE1')));
	}

	public function testUntrustedWebhooksAreRefused(): void{
		foreach(array('', 'bm90IHRoZSBzaWduYXR1cmU=') as $signature){
			try{
				$this->webhook($this->paymentEvent('COMPLETED'), $signature);
				$this->fail('refused');
			}catch(PouchPaymentException $e){
				$this->assertStringContainsString('https://shop.example.com/payments/webhook/square', $e->getMessage());
			}
		}
		$this->assertCount(0, $this->requests);
	}

	public function testWhenSquareCantBeAskedTheWebhookIsTriedAgain(): void{
		$this->routes['GET /v2/orders/SQORDER1'] = array(500, array('errors' => array(array('code' => 'INTERNAL_SERVER_ERROR', 'detail' => 'Oops'))));
		$this->expectException(PouchPaymentUnknownException::class);
		$this->webhook($this->paymentEvent('COMPLETED'));
	}

	private function paidOrder(): array{
		$order = $this->order();
		$this->squareOrder($order);
		PouchPayments::handle($this->db, $this->square, $this->webhook($this->paymentEvent('COMPLETED')));
		$this->payment();
		return $this->reload($order['id']);
	}

	private function refund(array $order, int $cents): array{
		list($clean) = PouchRefunds::validate($this->db, $order, array('amount' => PouchMoney::toDecimalString($cents)));
		return PouchRefunds::create($this->db, $order, $clean, null, $this->square);
	}

	public function testRefundsGoBackThroughSquare(): void{
		$order = $this->paidOrder();
		$this->routes['POST /v2/refunds'] = array(200, array('refund' => array('id' => 'REF1', 'status' => 'PENDING', 'payment_id' => 'PAY1', 'amount_money' => array('amount' => 1000, 'currency' => 'USD'))));
		list($refund_id, $error) = $this->refund($order, 1000);
		$this->assertNull($error);
		$sent = $this->sent('POST', '/v2/refunds')['json'];
		$this->assertSame(array('idempotency_key' => 'pouch-refund-'.$refund_id, 'payment_id' => 'PAY1', 'amount_money' => array('amount' => 1000, 'currency' => 'USD')), $sent);
		$this->db->where('id', $refund_id);
		$refund = $this->db->getOne('refunds');
		$this->assertSame(array('pending', 'REF1'), array($refund['status'], $refund['provider_reference']));
		$this->assertSame(1000, (int)$this->reload($order['id'])['refunded_cents']);

		//Square finishes it: Pouch already counts it, so nothing new is added
		$this->routes['GET /v2/payments/PAY1'][1]['payment']['refunded_money']['amount'] = 1000;
		PouchPayments::handle($this->db, $this->square, $this->webhook($this->refundEvent('REF1', 'COMPLETED')));
		$this->assertCount(1, PouchRefunds::forOrder($this->db, $order['id']));
		$this->db->where('id', $refund_id);
		$this->assertSame('succeeded', $this->db->getValue('refunds', 'status'));
		$this->assertSame(1000, (int)$this->reload($order['id'])['refunded_cents']);
	}

	public function testARefundMadeInSquaresDashboardIsRecorded(): void{
		$order = $this->paidOrder();
		$this->assertNull($this->webhook($this->refundEvent('REF9', 'PENDING', 2000, 'refund.created')));
		$this->routes['GET /v2/payments/PAY1'][1]['payment']['refunded_money']['amount'] = 2000;
		$event = $this->webhook($this->refundEvent('REF9', 'COMPLETED', 2000));
		$this->assertSame(array('type' => 'refunded', 'payment_reference' => 'PAY1', 'reference' => 'REF9', 'refund_cents' => 2000, 'refunded_cents' => 2000, 'for_store' => true), $event);
		PouchPayments::handle($this->db, $this->square, $event);
		PouchPayments::handle($this->db, $this->square, $event);
		$this->assertSame(2000, (int)$this->reload($order['id'])['refunded_cents'], 'once');
	}

	public function testARefusedRefundIsntCounted(): void{
		$order = $this->paidOrder();
		$this->routes['POST /v2/refunds'] = array(400, array('errors' => array(array('code' => 'INSUFFICIENT_FUNDS', 'detail' => 'Not enough funds to refund.'))));
		list($refund_id, $error) = $this->refund($order, 1000);
		$this->assertNull($refund_id);
		$this->assertSame('Square couldn\'t make the refund: Not enough funds to refund (INSUFFICIENT_FUNDS).', $error);
		$this->assertSame(0, (int)$this->reload($order['id'])['refunded_cents']);

		$this->routes['POST /v2/refunds'] = array(200, array('refund' => array('id' => 'REF2', 'status' => 'REJECTED')));
		list($refund_id, $error) = $this->refund($order, 1000);
		$this->assertStringContainsString('rejected', (string)$error);
	}

	public function testARefundWithoutAnAnswerIsKeptAside(): void{
		$order = $this->paidOrder();
		$this->routes['POST /v2/refunds'] = array(503, array());
		list($refund_id, $error) = $this->refund($order, 1000);
		$this->assertNull($error);
		$this->db->where('id', $refund_id);
		$refund = $this->db->getOne('refunds');
		$this->assertTrue(PouchRefunds::awaitingProvider($refund), 'sent again later with the same key');
		$this->assertSame(1000, (int)$this->reload($order['id'])['refunded_cents']);

		foreach(array(array(), array('refund' => array('status' => 'COMPLETED'))) as $answer){
			$this->routes['POST /v2/refunds'] = array(200, $answer);
			try{
				$this->square->refund('PAY1', 1000, 'pouch-refund-'.$refund_id);
				$this->fail('an answer without the refund may still have been made');
			}catch(PouchPaymentUnknownException $e){
				$this->assertStringContainsString('didn\'t include the refund', $e->getMessage());
			}
		}
	}

	public function testAPaymentStillProcessingIsntCancelledOrPaidAgain(): void{
		$order = $this->started();
		$this->tendered($order);
		$this->payment('PENDING');
		$this->assertSame(array('pending', null), PouchPayments::complete($this->db, $this->square, $order, ''));
		PouchPayments::checkStale($this->db, array(), time() + 25 * 3600);
		$this->assertSame('pending', $this->reload($order['id'])['status']);
		foreach($this->requests as $request){
			$this->assertNotSame('DELETE', $request['method']);
		}
		$this->expectExceptionMessage('still processing a payment');
		PouchPayments::start($this->db, $this->square, $this->reload($order['id']), PouchSettings::DEFAULTS);
	}

	public function testAnAttemptSquareCantConfirmIsLeftAlone(): void{
		$order = $this->started();
		//Not found: another Square account, say, after the keys were changed
		unset($this->routes['GET /v2/online-checkout/payment-links/LINK1']);
		PouchPayments::checkStale($this->db, array(), time() + 25 * 3600);
		$this->assertSame('pending', $this->reload($order['id'])['status']);

		//Deleted, but Square didn't say it cancelled this order
		$this->link();
		$this->routes['DELETE /v2/online-checkout/payment-links/LINK1'] = array(404, array());
		PouchPayments::checkStale($this->db, array(), time() + 50 * 3600);
		$this->assertSame('pending', $this->reload($order['id'])['status']);
	}

	public function testTheStoreTagIsKeptWhenTheAddressChanges(): void{
		global $config;
		$tag = $this->square->storeTag();
		$this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $tag);
		$config['address'] = 'https://new-domain.example.com';
		PouchPlugins::forget();
		$this->assertSame($tag, PouchPayments::provider('square', array())->storeTag());
	}

	public function testAnOldLinkSquareDoesntConfirmCancellingIsntReplaced(): void{
		$order = $this->started();
		$this->routes['GET /v2/orders/SQORDER1'][1]['order']['total_money']['amount'] = 9900;
		$this->routes['POST /v2/online-checkout/payment-links'] = $this->linked(5500, 'SQORDER2');
		foreach(array(array(404, array()), array(200, array('id' => 'LINK1', 'cancelled_order_id' => 'SOMETHING_ELSE'))) as $answer){
			$this->routes['DELETE /v2/online-checkout/payment-links/LINK1'] = $answer;
			try{
				PouchPayments::start($this->db, $this->square, $order, PouchSettings::DEFAULTS);
				$this->fail('not replaced');
			}catch(PouchPaymentException $e){
				$this->assertStringContainsString('didn\'t confirm', $e->getMessage());
			}
		}
		unset($this->routes['GET /v2/orders/SQORDER1']);
		$this->expectExceptionMessage('couldn\'t find the order');
		PouchPayments::start($this->db, $this->square, $order, PouchSettings::DEFAULTS);
	}

	public function testAnOrderCancelledWhileStartingIsntPaid(): void{
		$order = $this->order();
		$this->routes['POST /v2/online-checkout/payment-links'] = $this->linked(5500);
		$stale = $order;
		PouchOrders::changeStatus($this->db, $order, 'cancelled', null, array(), 'Cancelled.');
		$this->expectExceptionMessage('can no longer be paid');
		PouchPayments::start($this->db, $this->square, $stale, PouchSettings::DEFAULTS);
	}

	public function testACheckThatRacesANewAttemptDoesntCancelIt(): void{
		$order = $this->started();
		//The check read the order with LINK1; the shopper has since started LINK2
		$this->db->where('id', $order['id']);
		$this->db->update('orders', array('payment_reference' => 'LINK2'));
		$this->assertNull(PouchPayments::handle($this->db, $this->square, array('type' => 'expired', 'order_id' => (int)$order['id'], 'reference' => 'LINK1')));
		$this->assertSame('pending', $this->reload($order['id'])['status']);
		$this->assertFalse(PouchOrders::changeStatus($this->db, $order, 'cancelled', null, array(), null, array(), array('payment_reference')));
		$this->assertSame('pending', $this->reload($order['id'])['status']);
	}

	public function testAFailedRefundsItemsStayReturned(): void{
		$order = $this->paidOrder();
		$this->db->where('order_id', $order['id']);
		$item = $this->db->getOne('order_items');
		$this->db->where('id', $item['product_id']);
		$stock = (int)$this->db->getValue('products', 'inventory');
		$this->routes['POST /v2/refunds'] = array(200, array('refund' => array('id' => 'REF1', 'status' => 'PENDING')));
		list($clean) = PouchRefunds::validate($this->db, $order, array('amount' => '25.00', 'quantity' => array($item['id'] => '1'), 'restock' => '1'));
		list($refund_id) = PouchRefunds::create($this->db, $order, $clean, null, $this->square);
		$this->assertNotNull($refund_id);
		PouchPayments::handle($this->db, $this->square, $this->webhook($this->refundEvent('REF1', 'FAILED', 2500)));
		$this->db->where('id', $item['product_id']);
		$this->assertSame($stock + 1, (int)$this->db->getValue('products', 'inventory'), 'back in stock once');
		$this->assertSame(1, PouchRefunds::returnable($this->db, $order['id'])[$item['id']], 'still returned');
		$this->assertSame(0, (int)$this->reload($order['id'])['refunded_cents']);
	}

	public function testARefundFailingBeforeItsAnswerIsSavedIsHeardAgain(): void{
		$order = $this->paidOrder();
		$this->routes['POST /v2/refunds'] = array(503, array());
		$this->refund($order, 1000);
		$this->expectException(PouchPaymentUnknownException::class);
		PouchPayments::handle($this->db, $this->square, $this->webhook($this->refundEvent('REF1', 'FAILED')));
	}

	public function testADashboardRefundThatDoesntFitBesideAPendingOneWaits(): void{
		$order = $this->paidOrder();
		$this->routes['POST /v2/refunds'] = array(200, array('refund' => array('id' => 'REF1', 'status' => 'PENDING')));
		$this->refund($order, 2500);
		$event = $this->webhook($this->refundEvent('REF9', 'COMPLETED', 4000));
		try{
			PouchPayments::handle($this->db, $this->square, $event);
			$this->fail('waits for the pending one');
		}catch(PouchPaymentUnknownException $e){
		}
		PouchPayments::handle($this->db, $this->square, $this->webhook($this->refundEvent('REF1', 'REJECTED', 2500)));
		PouchPayments::handle($this->db, $this->square, $event);
		$this->assertSame(4000, (int)$this->reload($order['id'])['refunded_cents']);
	}

	public function testAnOldLinkIsReplacedNotReused(): void{
		$order = $this->started();
		$this->routes['GET /v2/online-checkout/payment-links/LINK1'][1]['payment_link']['created_at'] = gmdate('Y-m-d\TH:i:s\Z', time() - 13 * 3600);
		$this->routes['DELETE /v2/online-checkout/payment-links/LINK1'] = array(200, array('id' => 'LINK1', 'cancelled_order_id' => 'SQORDER1'));
		$this->routes['POST /v2/online-checkout/payment-links'] = $this->linked(5500, 'SQORDER2');
		$this->routes['POST /v2/online-checkout/payment-links'][1]['payment_link']['id'] = 'LINK2';
		PouchPayments::start($this->db, $this->square, $order, PouchSettings::DEFAULTS);
		$this->assertSame('LINK2', $this->reload($order['id'])['payment_reference']);
	}

	public function testTwoStartsAtOnceAskForTheSameLink(): void{
		$order = $this->order();
		$this->routes['POST /v2/online-checkout/payment-links'] = $this->linked(5500);
		$this->square->start($order, array(), PouchSettings::DEFAULTS, 'https://shop.example.com/r', 'https://shop.example.com/c', null);
		$this->square->start($order, array(), PouchSettings::DEFAULTS, 'https://shop.example.com/r', 'https://shop.example.com/c', null);
		$keys = array_map(function($r){ return $r['json']['idempotency_key']; }, $this->requests);
		$this->assertCount(2, $keys);
		$this->assertSame($keys[0], $keys[1]);
		$this->assertStringStartsWith('pouch-'.$this->square->storeTag().'-'.$order['id'].'-', $keys[0]);
		$this->assertLessThanOrEqual(192, strlen($keys[0]));
	}

	public function testAnotherStoresOrderIsLeftAlone(): void{
		$order = $this->order();
		$this->squareOrder($order);
		$this->routes['GET /v2/orders/SQORDER1'][1]['order']['metadata']['pouch_store'] = 'another-store';
		$this->assertNull($this->webhook($this->paymentEvent('COMPLETED')));
	}

	public function testARefundSquareTurnsDownLaterStopsCounting(): void{
		$order = $this->paidOrder();
		$this->routes['POST /v2/refunds'] = array(200, array('refund' => array('id' => 'REF1', 'status' => 'PENDING')));
		list($refund_id) = $this->refund($order, 1000);
		$event = $this->webhook($this->refundEvent('REF1', 'REJECTED'));
		$this->assertSame(array('type' => 'refund_failed', 'payment_reference' => 'PAY1', 'reference' => 'REF1'), $event);
		PouchPayments::handle($this->db, $this->square, $event);
		PouchPayments::handle($this->db, $this->square, $event);
		$this->db->where('id', $refund_id);
		$this->assertSame('failed', $this->db->getValue('refunds', 'status'));
		$this->assertSame(0, (int)$this->reload($order['id'])['refunded_cents']);
		$this->db->where('order_id', $order['id']);
		$this->db->where('message', '%didn\'t go through%', 'LIKE');
		$this->assertSame(1, (int)$this->db->getValue('order_events', 'COUNT(*)'), 'noted once');
	}

	public function testADashboardRefundIsCountedBesideAPendingOne(): void{
		$order = $this->paidOrder();
		$this->routes['POST /v2/refunds'] = array(200, array('refund' => array('id' => 'REF1', 'status' => 'PENDING')));
		$this->refund($order, 1000);
		//Square's total only has the completed one
		$this->routes['GET /v2/payments/PAY1'][1]['payment']['refunded_money']['amount'] = 500;
		PouchPayments::handle($this->db, $this->square, $this->webhook($this->refundEvent('REF9', 'COMPLETED', 500)));
		$this->assertSame(1500, (int)$this->reload($order['id'])['refunded_cents']);
	}

	public function testARefundWebhookBeforeThePaymentsIsSentAgainLater(): void{
		$order = $this->order();
		$this->tendered($order);
		$this->payment();
		$event = $this->webhook($this->refundEvent('REF9', 'COMPLETED', 2000));
		try{
			PouchPayments::handle($this->db, $this->square, $event);
			$this->fail('asks Square to send it again');
		}catch(PouchPaymentUnknownException $e){
		}
		PouchPayments::handle($this->db, $this->square, $this->webhook($this->paymentEvent('COMPLETED')));
		PouchPayments::handle($this->db, $this->square, $event);
		$this->assertSame(2000, (int)$this->reload($order['id'])['refunded_cents']);
	}

	public function testARefundWhileOneIsBeingSentWaits(): void{
		$order = $this->paidOrder();
		$this->routes['POST /v2/refunds'] = array(503, array());
		$this->refund($order, 1000);
		$this->expectException(PouchPaymentUnknownException::class);
		PouchPayments::handle($this->db, $this->square, $this->webhook($this->refundEvent('REF9', 'COMPLETED', 500)));
	}

	public function testARefundThatCantLookUpThePaymentIsntSent(): void{
		$order = $this->paidOrder();
		$this->routes['GET /v2/payments/PAY1'] = array(401, array('errors' => array(array('code' => 'UNAUTHORIZED', 'detail' => 'This request could not be authorized.'))));
		list($refund_id, $error) = $this->refund($order, 1000);
		$this->assertNull($refund_id);
		$this->assertStringContainsString('the refund wasn\'t sent', (string)$error);
		$this->assertSame(0, (int)$this->reload($order['id'])['refunded_cents']);
		foreach($this->requests as $request){
			$this->assertNotSame('/v2/refunds', $request['path']);
		}
	}

	public function testTheAdminPageShowsTheWebhookAddress(): void{
		$plugin = PouchPlugins::enabledPlugin($this->db, 'square');
		$context = new PouchPluginContext($this->db, 'square', PouchSettings::all($this->db), array());
		$details = $plugin->adminDetails($context);
		$this->assertSame('https://shop.example.com/payments/webhook/square', $details[0]['value']);
		$this->assertCount(5, $plugin->setupSteps($context));
	}
}
