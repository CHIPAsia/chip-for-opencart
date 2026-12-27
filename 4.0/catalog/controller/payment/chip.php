<?php
namespace Opencart\Catalog\Controller\Extension\Chip\Payment;
// Version reported to the gateway. Keep in step with install.json.
if (!defined('CHIP_OPENCART_VERSION')) {
	define('CHIP_OPENCART_VERSION', '1.4.3');
}

class Chip extends \Opencart\System\Engine\Controller {
	/**
	 * @return string
	 */
	public function index(): string {
		$this->load->language('extension/chip/payment/chip');

		$data['payment_chip_allow_instruction'] = $this->config->get('payment_chip_allow_instruction');
		$data['payment_chip_instruction'] = nl2br($this->config->get('payment_chip_instruction_' . $this->config->get('config_language_id')));

		// If there is any other chip session data, clear it.
		unset($this->session->data['chip']);

		// Card storage: stored token or new card.
		/*
		 * Core stores this two different ways, so read both.
		 *
		 * 4.0.0.0 - 4.0.1.1 (catalog/model/checkout/payment_method.php, the save
		 * path) store the BARE CODE, a plain string:
		 *
		 *   $session->data['payment_method'] = $request->post['payment_method'];
		 *
		 * 4.0.2.0 and later (payment_method.php, getMethods() branch) store the
		 * option ARRAY that carries code and name:
		 *
		 *   $session->data['payment_method'] = [...]['option'][...];
		 *
		 * Reading ['code'] straight off the string form is a TypeError on PHP 8
		 * ("Cannot access offset of type string on string"). It is raised while the
		 * checkout renders the payment form, so the customer sees HTTP 500 and the
		 * module never reaches the gateway - on 4.0.0.0/4.0.1.1 the store simply
		 * cannot be paid through CHIP. Lines 50 and 295 already guard for this; the
		 * index() reads here did not.
		 */
		if (isset($this->session->data['payment_method'])) {
			$session_payment_method = $this->session->data['payment_method'];

			if (is_array($session_payment_method)) {
				$payment_code = (string)$session_payment_method['code'];
				$payment_name = $session_payment_method['name'];
			} else {
				$payment_code = (string)$session_payment_method;
				$payment_name = $this->language->get('payment_method');
			}

			if (strpos($payment_code, 'chip.') === 0 && $payment_code != 'chip.chip') {
				$data['text_title'] = $payment_name;

				return $this->load->view('extension/chip/payment/stored', $data);
			}
		}

		return $this->load->view('extension/chip/payment/chip', $data);
	}

	/**
	 * @return void
	 */
	public function create_purchase() {
		$this->load->language('extension/chip/payment/chip');

		$json = [];

		if (!isset($this->session->data['order_id'])) {
			$json['error'] = $this->language->get('error_order_id');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		if (!isset($this->session->data['payment_method']) || (is_array($this->session->data['payment_method']) ? (strpos((string)$this->session->data['payment_method']['code'], 'chip') !== 0) : ($this->session->data['payment_method'] != 'chip'))) {
			$json['error'] = $this->language->get('error_payment_method');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		$this->load->model('extension/chip/payment/chip');
		$this->load->model('checkout/order');

		$order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);
		$products = $this->model_checkout_order->getProducts($this->session->data['order_id']);

		// Reject if MYR currency is not set up.
		if (!$this->currency->has('MYR')) {
			$json['error'] = $this->language->get('pending_myr_setup');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		$total_override = $order_info['total'];

		if ($this->config->get('payment_chip_convert_to_processing') == 0 && $this->config->get('config_currency') != 'MYR') {
			$json['error'] = $this->language->get('convert_to_processing_disabled');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		if ($this->config->get('config_currency') != 'MYR') {
			$total_override = $this->currency->convert($order_info['total'], $this->config->get('config_currency'), 'MYR');
		}

		$params = [
			'success_callback' => $this->url->link('extension/chip/payment/chip|success_callback'),
			'success_redirect' => $this->url->link('extension/chip/payment/chip|success_redirect', 'order_id=' . (int)$this->session->data['order_id'], true),
			'failure_redirect' => $this->url->link('checkout/checkout', 'language=' . $this->config->get('config_language')),
			'cancel_redirect'  => $this->url->link('checkout/cart', 'language=' . $this->config->get('config_language')),
			'creator_agent'    => 'OC40: ' . CHIP_OPENCART_VERSION,
			'reference'        => $this->session->data['order_id'],
			'platform'         => 'opencart',
			'due'              => time() + (abs((int)$this->config->get('payment_chip_due_strict_timing')) * 60),
			'brand_id'         => $this->config->get('payment_chip_brand_id'),
			'client'           => [],
			'purchase'         => [
				'total_override' => round($total_override * 100),
				'timezone'       => $this->config->get('payment_chip_time_zone'),
				'currency'       => 'MYR',
				'due_strict'     => $this->config->get('payment_chip_due_strict'),
				'products'       => []
			]
		];

		$payment_method_whitelist = $this->config->get('payment_chip_payment_method_whitelist');

		if (is_array($payment_method_whitelist) && sizeof($payment_method_whitelist) > 0) {
			$params['payment_method_whitelist'] = $this->model_extension_chip_payment_chip->resolve_payment_method_whitelist(
				$payment_method_whitelist,
				'MYR',
				$params['purchase']['total_override']
			);
		}

		/*
		 * Subscription cart: ask CHIP for a recurring token, card only.
		 *
		 * Deliberately overrides the merchant whitelist above - CHIP issues
		 * recurring tokens for card payments only, and leaving a non-card
		 * method in the list would let the customer pick a method that cannot
		 * be charged on a cycle later.
		 */
		foreach ($this->model_extension_chip_payment_chip->recurringPurchaseParams() as $recurring_key => $recurring_value) {
			$params[$recurring_key] = $recurring_value;
		}

		if ($this->config->get('payment_chip_disable_success_redirect')) {
			unset($params['success_redirect']);
		}

		if ($this->config->get('payment_chip_disable_success_callback')) {
			unset($params['success_callback']);
		}

		if ($this->config->get('payment_chip_canceled_behavior') == 'cancel_order') {
			$params['cancel_redirect'] = $this->url->link('extension/chip/payment/chip|cancel_redirect', 'order_id=' . (int)$this->session->data['order_id'], true);
		}

		if ($this->config->get('payment_chip_failed_behavior') == 'fail_order') {
			$params['failure_redirect'] = $this->url->link('extension/chip/payment/chip|failure_redirect', 'order_id=' . (int)$this->session->data['order_id'], true);
		}

		foreach ($products as $product) {
			$product_price = $this->currency->convert($product['price'], $this->config->get('config_currency'), 'MYR');

			$params['purchase']['products'][] = [
				'name'     => substr($product['name'], 0, 256),
				'quantity' => $product['quantity'],
				'price'    => round($product_price * 100),
				'category' => $product['product_id']
			];
		}

		if (!empty($order_info['comment'])) {
			$params['purchase']['notes'] = substr($order_info['comment'], 0, 10000);
		}

		if (!empty($order_info['email'])) {
			$params['client']['email'] = $order_info['email'];
		}

		if (!empty($order_info['telephone'])) {
			$params['client']['phone'] = $order_info['telephone'];
		}

		$params_client_full_name = [];

		if ($order_info['payment_firstname']) {
			$params_client_full_name[] = $order_info['payment_firstname'];
		}

		if ($order_info['payment_lastname']) {
			$params_client_full_name[] = ' ' . $order_info['payment_lastname'];
		}

		if (!empty(trim(implode($params_client_full_name)))) {
			$params['client']['full_name'] = substr(implode($params_client_full_name), 0, 30);
		}

		// Start of payment information.
		$params_client_street_address = [];

		if (!empty($order_info['payment_address_1'])) {
			$params_client_street_address[] = $order_info['payment_address_1'];
		}

		if (!empty($order_info['payment_address_2'])) {
			$params_client_street_address[] = $order_info['payment_address_2'];
		}

		if (!empty($params_client_street_address)) {
			$params['client']['street_address'] = substr(implode($params_client_street_address), 0, 128);
		}

		if (!empty($order_info['payment_postcode'])) {
			$params['client']['zip_code'] = substr($order_info['payment_postcode'], 0, 32);
		}

		if (!empty($order_info['payment_city'])) {
			$params['client']['city'] = substr($order_info['payment_city'], 0, 128);
		}

		if (!empty($order_info['payment_iso_code_2'])) {
			$params['client']['country'] = $order_info['payment_iso_code_2'];
		}

		// End of payment information.
		// Start of shipping information.
		$params_client_shipping_street_address = [];

		if (!empty($order_info['shipping_address_1'])) {
			$params_client_shipping_street_address[] = $order_info['shipping_address_1'];
		}

		if (!empty($order_info['shipping_address_2'])) {
			$params_client_shipping_street_address[] = ' ' . $order_info['shipping_address_2'];
		}

		if (!empty($params_client_shipping_street_address)) {
			$params['client']['shipping_street_address'] = substr(implode($params_client_shipping_street_address), 0, 128);
		}

		if (!empty($order_info['shipping_postcode'])) {
			$params['client']['shipping_zip_code'] = substr($order_info['shipping_postcode'], 0, 32);
		}

		if (!empty($order_info['shipping_city'])) {
			$params['client']['shipping_city'] = substr($order_info['shipping_city'], 0, 128);
		}

		if (!empty($order_info['shipping_iso_code_2'])) {
			$params['client']['shipping_country'] = $order_info['shipping_iso_code_2'];
		}

		// End of shipping information.
		$this->model_extension_chip_payment_chip->set_keys($this->config->get('payment_chip_secret_key'), 'brand-id');

		$purchase = $this->model_extension_chip_payment_chip->create_purchase($params);

		if ( !is_array($purchase) || !array_key_exists('id', $purchase) ) {
			$json['error'] = print_r($purchase, true);

			if ($this->config->get('payment_chip_debug')) {
				$this->log->write('CHIP API /purchase/ failed for order #' . $this->session->data['order_id'] . '. Response Body: ' . json_encode($purchase));
			}

			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		// Persist any subscription plan before the customer leaves for CHIP.
		// The cart is gone by the time the callback fires.
		$this->saveSubscriptionPlan((int)$this->session->data['order_id']);

		// Save to chip_report table.
		$customer_id = $order_info['customer_id'];
		$chip_id = $purchase['id'];
		$order_id = $order_info['order_id'];
		$status = isset($purchase['status']) ? $purchase['status'] : 'pending';
		$amount = $params['purchase']['total_override'] / 100;
		$environment_type = isset($purchase['is_test']) && $purchase['is_test'] ? 'staging' : 'production';

		$this->model_extension_chip_payment_chip->addReport([
			'customer_id'      => $customer_id,
			'chip_id'          => $chip_id,
			'order_id'         => $order_id,
			'status'           => $status,
			'amount'           => $amount,
			'environment_type' => $environment_type
		]);

		$this->session->data['chip'] = $purchase;

		$json['redirect'] = $purchase['checkout_url'];

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * @return void
	 */
	public function create_purchase_stored() {
		$this->load->language('extension/chip/payment/chip');

		$json = [];

		if (!isset($this->session->data['order_id'])) {
			$json['error'] = $this->language->get('error_order_id');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		if (!isset($this->session->data['payment_method']) || !is_array($this->session->data['payment_method']) || strpos((string)$this->session->data['payment_method']['code'], 'chip.') !== 0) {
			$json['error'] = $this->language->get('error_payment_method');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		// Extract chip_token_id from payment method code (e.g. 'chip.123' -> '123').
		$chip_token_id = str_replace('chip.', '', $this->session->data['payment_method']['code']);

		if ($chip_token_id == 'chip' || empty($chip_token_id)) {
			$json['error'] = $this->language->get('error_payment_method');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		$this->load->model('extension/chip/payment/chip');
		$this->load->model('checkout/order');

		$order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);
		$products = $this->model_checkout_order->getProducts($this->session->data['order_id']);

		// Get token data from database, restricted to the order's customer.
		$customer_id = (int)$order_info['customer_id'];
		$token_data = ($customer_id > 0 && (int)$this->customer->getId() === $customer_id)
			? $this->model_extension_chip_payment_chip->getToken($customer_id, (int)$chip_token_id)
			: null;

		if (!$token_data || !isset($token_data['token_id'])) {
			$json['error'] = $this->language->get('error_invalid_token');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		// Reject if MYR currency is not set up.
		if (!$this->currency->has('MYR')) {
			$json['error'] = $this->language->get('pending_myr_setup');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		$total_override = $order_info['total'];

		if ($this->config->get('payment_chip_convert_to_processing') == 0 && $this->config->get('config_currency') != 'MYR') {
			$json['error'] = $this->language->get('convert_to_processing_disabled');
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		if ($this->config->get('config_currency') != 'MYR') {
			$total_override = $this->currency->convert($order_info['total'], $this->config->get('config_currency'), 'MYR');
		}

		$params = [
			'success_callback' => $this->url->link('extension/chip/payment/chip|success_callback'),
			'success_redirect' => $this->url->link('extension/chip/payment/chip|success_redirect', 'order_id=' . (int)$this->session->data['order_id'], true),
			'failure_redirect' => $this->url->link('checkout/checkout', 'language=' . $this->config->get('config_language')),
			'cancel_redirect'  => $this->url->link('checkout/cart', 'language=' . $this->config->get('config_language')),
			'creator_agent'    => 'OC40: ' . CHIP_OPENCART_VERSION,
			'reference'        => $this->session->data['order_id'],
			'platform'         => 'opencart',
			'due'              => time() + (abs((int)$this->config->get('payment_chip_due_strict_timing')) * 60),
			'brand_id'         => $this->config->get('payment_chip_brand_id'),
			'client'           => [],
			'purchase'         => [
				'total_override' => round($total_override * 100),
				'timezone'       => $this->config->get('payment_chip_time_zone'),
				'currency'       => 'MYR',
				'due_strict'     => $this->config->get('payment_chip_due_strict'),
				'products'       => []
			]
		];

		$payment_method_whitelist = $this->config->get('payment_chip_payment_method_whitelist');

		if (is_array($payment_method_whitelist) && sizeof($payment_method_whitelist) > 0) {
			$params['payment_method_whitelist'] = $this->model_extension_chip_payment_chip->resolve_payment_method_whitelist(
				$payment_method_whitelist,
				'MYR',
				$params['purchase']['total_override']
			);
		}

		/*
		 * Subscription cart: ask CHIP for a recurring token, card only.
		 *
		 * Deliberately overrides the merchant whitelist above - CHIP issues
		 * recurring tokens for card payments only, and leaving a non-card
		 * method in the list would let the customer pick a method that cannot
		 * be charged on a cycle later.
		 */
		foreach ($this->model_extension_chip_payment_chip->recurringPurchaseParams() as $recurring_key => $recurring_value) {
			$params[$recurring_key] = $recurring_value;
		}

		if ($this->config->get('payment_chip_disable_success_redirect')) {
			unset($params['success_redirect']);
		}

		if ($this->config->get('payment_chip_disable_success_callback')) {
			unset($params['success_callback']);
		}

		if ($this->config->get('payment_chip_canceled_behavior') == 'cancel_order') {
			$params['cancel_redirect'] = $this->url->link('extension/chip/payment/chip|cancel_redirect', 'order_id=' . (int)$this->session->data['order_id'], true);
		}

		if ($this->config->get('payment_chip_failed_behavior') == 'fail_order') {
			$params['failure_redirect'] = $this->url->link('extension/chip/payment/chip|failure_redirect', 'order_id=' . (int)$this->session->data['order_id'], true);
		}

		foreach ($products as $product) {
			$product_price = $this->currency->convert($product['price'], $this->config->get('config_currency'), 'MYR');

			$params['purchase']['products'][] = [
				'name'     => substr($product['name'], 0, 256),
				'quantity' => $product['quantity'],
				'price'    => round($product_price * 100),
				'category' => $product['product_id']
			];
		}

		if (!empty($order_info['comment'])) {
			$params['purchase']['notes'] = substr($order_info['comment'], 0, 10000);
		}

		if (!empty($order_info['email'])) {
			$params['client']['email'] = $order_info['email'];
		}

		if (!empty($order_info['telephone'])) {
			$params['client']['phone'] = $order_info['telephone'];
		}

		$params_client_full_name = [];

		if ($order_info['payment_firstname']) {
			$params_client_full_name[] = $order_info['payment_firstname'];
		}

		if ($order_info['payment_lastname']) {
			$params_client_full_name[] = ' ' . $order_info['payment_lastname'];
		}

		if (!empty(trim(implode($params_client_full_name)))) {
			$params['client']['full_name'] = substr(implode($params_client_full_name), 0, 30);
		}

		// Start of payment information.
		$params_client_street_address = [];

		if (!empty($order_info['payment_address_1'])) {
			$params_client_street_address[] = $order_info['payment_address_1'];
		}

		if (!empty($order_info['payment_address_2'])) {
			$params_client_street_address[] = $order_info['payment_address_2'];
		}

		if (!empty($params_client_street_address)) {
			$params['client']['street_address'] = substr(implode($params_client_street_address), 0, 128);
		}

		if (!empty($order_info['payment_postcode'])) {
			$params['client']['zip_code'] = substr($order_info['payment_postcode'], 0, 32);
		}

		if (!empty($order_info['payment_city'])) {
			$params['client']['city'] = substr($order_info['payment_city'], 0, 128);
		}

		if (!empty($order_info['payment_iso_code_2'])) {
			$params['client']['country'] = $order_info['payment_iso_code_2'];
		}

		// End of payment information.
		// Start of shipping information.
		$params_client_shipping_street_address = [];

		if (!empty($order_info['shipping_address_1'])) {
			$params_client_shipping_street_address[] = $order_info['shipping_address_1'];
		}

		if (!empty($order_info['shipping_address_2'])) {
			$params_client_shipping_street_address[] = ' ' . $order_info['shipping_address_2'];
		}

		if (!empty($params_client_shipping_street_address)) {
			$params['client']['shipping_street_address'] = substr(implode($params_client_shipping_street_address), 0, 128);
		}

		if (!empty($order_info['shipping_postcode'])) {
			$params['client']['shipping_zip_code'] = substr($order_info['shipping_postcode'], 0, 32);
		}

		if (!empty($order_info['shipping_city'])) {
			$params['client']['shipping_city'] = substr($order_info['shipping_city'], 0, 128);
		}

		if (!empty($order_info['shipping_iso_code_2'])) {
			$params['client']['shipping_country'] = $order_info['shipping_iso_code_2'];
		}

		// End of shipping information.
		$this->model_extension_chip_payment_chip->set_keys($this->config->get('payment_chip_secret_key'), 'brand-id');

		$purchase = $this->model_extension_chip_payment_chip->create_purchase($params);

		if ( !is_array($purchase) || !array_key_exists('id', $purchase) ) {
			$json['error'] = print_r($purchase, true);

			if ($this->config->get('payment_chip_debug')) {
				$this->log->write('CHIP API /purchase/ failed for order #' . $this->session->data['order_id'] . '. Response Body: ' . json_encode($purchase));
			}

			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return;
		}

		// Persist any subscription plan before the customer leaves for CHIP.
		// The cart is gone by the time the callback fires.
		$this->saveSubscriptionPlan((int)$this->session->data['order_id']);

		// Save to chip_report table.
		$customer_id = $order_info['customer_id'];
		$chip_id = $purchase['id'];
		$order_id = $order_info['order_id'];
		$status = isset($purchase['status']) ? $purchase['status'] : 'pending';
		$amount = $params['purchase']['total_override'] / 100;
		$environment_type = isset($purchase['is_test']) && $purchase['is_test'] ? 'staging' : 'production';

		$this->model_extension_chip_payment_chip->addReport([
			'customer_id'      => $customer_id,
			'chip_id'          => $chip_id,
			'order_id'         => $order_id,
			'status'           => $status,
			'amount'           => $amount,
			'environment_type' => $environment_type
		]);

		// Charge the stored token.
		$this->model_extension_chip_payment_chip->chargeToken($chip_id, $token_data['token_id']);

		$this->session->data['chip'] = $purchase;

		$json['redirect'] = $purchase['checkout_url'];

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}


	/**
	 * @return void
	 */
	public function success_callback() {
		$this->load->model('extension/chip/payment/chip');
		$this->load->model('checkout/order');
		$this->language->load('extension/chip/payment/chip');

		$public_key = $this->config->get('payment_chip_general_public_key');

		if (!isset($this->request->server['HTTP_X_SIGNATURE'])) {
			exit('No HTTP_X_SIGNATURE detected');
		}

		$HTTP_X_SIGNATURE = $this->request->server['HTTP_X_SIGNATURE'];

		$purchase_json = file_get_contents('php://input');

		if (openssl_verify($purchase_json, base64_decode($HTTP_X_SIGNATURE), $public_key, 'sha256WithRSAEncryption') != 1) {
			/*
			 * Answer with a REAL status. The previous shape,
			 * `addHeader($this->request->server['SERVER_PROTOCOL'] . '/1.1 401
			 * Unauthorized')`, never reached the client: Response::addHeader()
			 * only QUEUES a header, and Response::output() is what sends it -
			 * the exit() below returns before that, so nothing was flushed and a
			 * forged callback was answered 200.
			 *
			 * Note the malformed spelling is NOT the cause. Measured on PHP 7.4
			 * and 8.2: header("HTTP/1.1/1.1 403 Forbidden") is REPAIRED by PHP
			 * into a correct 403, and a controller that returns (so output()
			 * runs) sends it correctly. Only the queued-then-exit shape loses the
			 * status, which is why this sends it directly instead. A forged callback therefore answered 200, which tells the
			 * gateway the delivery succeeded and stops it retrying.
			 */
			if (!headers_sent()) {
				header('HTTP/1.1 401 Unauthorized', true, 401);
			}

			exit('Unauthorized');
		}

		$purchase = json_decode($purchase_json, true);

		if ($purchase['status'] != 'paid') {
			exit;
		}

		$purchase_id = $purchase['id'];
		$order_id = (int)$purchase['reference'];

		if ($order_id <= 0) {
			exit;
		}

		$this->acquireOrderLock($order_id);

		$order_info = $this->model_checkout_order->getOrder($order_id);

		if (!$order_info || !$this->orderUsesChipPayment($order_info)) {
			$this->releaseOrderLock($order_id);

			exit;
		}

		if ($order_info['order_status_id'] != $this->config->get('payment_chip_paid_order_status_id')) {
			$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('payment_successful') . ' ' . $purchase_id, true);
			$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('payment_method') . strtoupper($purchase['transaction_data']['payment_method']));

			if ($purchase['is_test'] == true) {
				$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('test_mode_disclaimer'));
			}
		}

		// Update chip_report status to paid.
		$this->model_extension_chip_payment_chip->updateReportStatus($purchase_id, 'paid');

		// Save token if is_recurring_token is true.
		if (isset($purchase['is_recurring_token']) && $purchase['is_recurring_token'] === true) {
			$this->saveToken($purchase, $order_info['customer_id']);
		}

		// Attach the recurring token so the renewal cron can charge it.
		$this->attachSubscriptionToken($purchase, $order_info, $this->model_extension_chip_payment_chip);

		$this->releaseOrderLock($order_id);

		exit;
	}

	/**
	 * Whether the requested order belongs to this session or logged-in customer.
	 *
	 * @param int $order_id
	 *
	 * @return bool
	 */
	private function orderBelongsToCurrentCustomer(int $order_id): bool {
		if (isset($this->session->data['order_id']) && (int)$this->session->data['order_id'] === $order_id) {
			return true;
		}

		if ($this->customer->isLogged()) {
			$this->load->model('checkout/order');
			$order_info = $this->model_checkout_order->getOrder($order_id);

			if ($order_info && isset($order_info['customer_id']) && (int)$order_info['customer_id'] === (int)$this->customer->getId()) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the order was placed with this payment extension.
	 *
	 * @param array $order_info
	 *
	 * @return bool
	 */
	private function orderUsesChipPayment(array $order_info): bool {
		if (!isset($order_info['payment_method'])) {
			return false;
		}

		$payment_method = $order_info['payment_method'];

		if (is_string($payment_method)) {
			$decoded = json_decode($payment_method, true);

			$payment_method = is_array($decoded) ? $decoded : ['code' => $payment_method];
		}

		if (!is_array($payment_method) || empty($payment_method['code'])) {
			return false;
		}

		$code = (string)$payment_method['code'];

		return $code === 'chip' || strpos($code, 'chip.') === 0;
	}

	/**
	 * Whether the order is already paid or has moved past payment.
	 *
	 * A cancel or failure redirect must not change an order that is already
	 * paid, settled (processing/complete), or whose chip_report says paid:
	 * OpenCart restocks products and reverses coupons when such an order
	 * leaves those statuses.
	 *
	 * @param array $order_info
	 * @param array $report
	 *
	 * @return bool
	 */
	private function orderIsPaidOrSettled(array $order_info, array $report): bool {
		if (isset($report['status']) && strtolower(trim((string)$report['status'])) === 'paid') {
			return true;
		}

		$order_status_id = isset($order_info['order_status_id']) ? (int)$order_info['order_status_id'] : 0;

		if (!$order_status_id) {
			return false;
		}

		if ($order_status_id === (int)$this->config->get('payment_chip_paid_order_status_id')) {
			return true;
		}

		$settled_status_ids = array_map('intval', array_merge(
			(array)$this->config->get('config_processing_status'),
			(array)$this->config->get('config_complete_status')
		));

		return in_array($order_status_id, $settled_status_ids, true);
	}

	/**
	 * Whether the gateway reports a final non-paid purchase state.
	 *
	 * Cancel and failure redirects are state-changing GET requests, so they
	 * must only act when CHIP confirms the purchase has already ended. CHIP
	 * leaves a declined or failed attempt in `error` and ends a purchase as
	 * `expired`, `blocked` or `cancelled`; `failed`, `declined` and
	 * `canceled` are not CHIP statuses, and `overdue` is still payable. A
	 * pending, paid, refund or dispute status leaves the order untouched.
	 *
	 * @param mixed $purchase
	 *
	 * @return bool
	 */
	private function purchaseIsFinalFailure($purchase): bool {
		if (!is_array($purchase) || empty($purchase['status'])) {
			return false;
		}

		return in_array(strtolower(trim((string)$purchase['status'])), [
			'error',
			'expired',
			'blocked',
			'cancelled'
		], true);
	}

	/**
	 * Normalised gateway status string for a purchase payload.
	 *
	 * @param mixed $purchase
	 *
	 * @return string
	 */
	private function purchaseStatus($purchase): string {
		if (!is_array($purchase) || !isset($purchase['status'])) {
			return '';
		}

		return strtolower(trim((string)$purchase['status']));
	}

	/**
	 * Whether the gateway reports the purchase as paid or already settled.
	 *
	 * @param mixed $purchase
	 *
	 * @return bool
	 */
	private function purchaseIsPaid($purchase): bool {
		if (!is_array($purchase) || empty($purchase['status'])) {
			return false;
		}

		return in_array(strtolower(trim((string)$purchase['status'])), [
			'paid',
			'cleared',
			'settled',
			'pending_refund',
			'partially_refunded',
			'refunded',
			'chargeback',
			'chargeback_reversed',
			'preauthorized',
			'hold'
		], true);
	}

	/**
	 * Serialize state changes per order across callback and redirect handlers.
	 *
	 * An order can have several purchase attempts, so a purchase-id lock lets a
	 * callback for an earlier attempt race a redirect for the latest one.
	 *
	 * @param int $order_id
	 *
	 * @return void
	 */
	private function acquireOrderLock(int $order_id): void {
		$this->db->query("SELECT GET_LOCK('payment_chip_order_$order_id', 15);");
	}

	/**
	 * @param int $order_id
	 *
	 * @return void
	 */
	private function releaseOrderLock(int $order_id): void {
		$this->db->query("SELECT RELEASE_LOCK('payment_chip_order_$order_id');");
	}

	/**
	 * @return void
	 */
	public function success_redirect() {
		$this->language->load('extension/chip/payment/chip');

		// Get order_id from request parameter.
		if (!isset($this->request->get['order_id'])) {
			exit($this->language->get('invalid_redirect'));
		}

		$order_id = (int)$this->request->get['order_id'];

		if (!$this->orderBelongsToCurrentCustomer($order_id)) {
			exit($this->language->get('invalid_redirect'));
		}

		// Load model and get report data.
		$this->load->model('extension/chip/payment/chip');
		$this->load->model('checkout/order');

		$this->model_extension_chip_payment_chip->set_keys($this->config->get('payment_chip_secret_key'), '');
		$this->acquireOrderLock($order_id);

		$report = $this->model_extension_chip_payment_chip->getReportByOrderId($order_id);

		if (!$report) {
			$this->releaseOrderLock($order_id);

			exit($this->language->get('invalid_redirect'));
		}

		$purchase_id = $report['chip_id'];

		$order_info = $this->model_checkout_order->getOrder($order_id);

		if (!$order_info || !$this->orderUsesChipPayment($order_info)) {
			$this->releaseOrderLock($order_id);

			exit($this->language->get('invalid_redirect'));
		}

		$purchase = $this->model_extension_chip_payment_chip->get_purchase($purchase_id);

		if ( !is_array($purchase) || !array_key_exists('id', $purchase) ) {
			$json['error'] = print_r($purchase, true);

			if ($this->config->get('payment_chip_debug')) {
				$this->log->write('CHIP API /purchase/' . $purchase_id . '/ failed for order #' . $order_id . '. Response Body: ' . json_encode($purchase));
			}

			$this->releaseOrderLock($order_id);
			$this->response->redirect($this->url->link('checkout/failure'));

			return;
		}

		if (!in_array($this->purchaseStatus($purchase), ['paid', 'cleared', 'settled'], true)) {
			$this->releaseOrderLock($order_id);

			$this->response->redirect($this->url->link('checkout/failure'));

			return;
		}

		unset($this->session->data['chip']);

		if ($order_info['order_status_id'] != $this->config->get('payment_chip_paid_order_status_id')) {
			$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('payment_successful') . ' ' . $purchase_id, true);
			$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('payment_method') . strtoupper($purchase['transaction_data']['payment_method']));

			if ($purchase['is_test'] == true) {
				$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_paid_order_status_id'), $this->language->get('test_mode_disclaimer'));
			}
		}

		// Update chip_report status to paid.
		$this->model_extension_chip_payment_chip->updateReportStatus($purchase_id, 'paid');

		// Save token if is_recurring_token is true.
		if (isset($purchase['is_recurring_token']) && $purchase['is_recurring_token'] === true) {
			$this->saveToken($purchase, $order_info['customer_id']);
		}

		// Attach the recurring token so the renewal cron can charge it.
		$this->attachSubscriptionToken($purchase, $order_info, $this->model_extension_chip_payment_chip);

		$this->releaseOrderLock($order_id);

		$this->response->redirect($this->url->link('checkout/success'));
	}

	/**
	 * Leave the order and report unchanged when a redirect cannot be verified.
	 *
	 * @param int    $order_id
	 * @param mixed  $purchase
	 * @param string $default_route
	 *
	 * @return void
	 */
	private function redirectUnchangedOnVerifiedPurchase(int $order_id, $order_info, $purchase, string $default_route): void {
		if (!$this->purchaseIsPaid($purchase)) {
			$this->releaseOrderLock($order_id);
			$this->response->redirect($this->url->link($default_route));

			return;
		}

		if (in_array($this->purchaseStatus($purchase), ['paid', 'cleared', 'settled'], true)) {
			$this->releaseOrderLock($order_id);
			$this->response->redirect($this->url->link('extension/chip/payment/chip|success_redirect', 'order_id=' . $order_id, true));

			return;
		}

		// hold/preauthorized and refund/chargeback states must still surface the
		// order to the merchant and record the gateway state on the order.
		$status = $this->purchaseStatus($purchase);
		$this->recordUnchangedPurchaseHistory($order_id, $order_info, $purchase);

		// OpenCart 4.0's Response::redirect() exits the script, so the lock must
		// be released here before redirecting rather than in the caller.
		$this->releaseOrderLock($order_id);

		// Only a hold/preauthorization is an awaiting-capture state that can show
		// the success page; refunded and disputed orders go to the failure page.
		if (in_array($status, ['hold', 'preauthorized'], true)) {
			$this->response->redirect($this->url->link('checkout/success'));

			return;
		}

		$this->response->redirect($this->url->link($default_route));
	}

	/**
	 * Record a history entry (and a non-zero status) when the gateway reports
	 * an authorised, refunded or chargeback state without a paid transition.
	 *
	 * @param int    $order_id
	 * @param array  $order_info
	 * @param mixed  $purchase
	 *
	 * @return void
	 */
	private function recordUnchangedPurchaseHistory(int $order_id, array $order_info, $purchase): void {
		$status = $this->purchaseStatus($purchase);
		$purchase_id = isset($purchase['id']) ? (string)$purchase['id'] : '';
		$current_status_id = isset($order_info['order_status_id']) ? (int)$order_info['order_status_id'] : 0;

		// A partial refund leaves the order partly paid: record the history
		// entry without changing the status to the full-refund state. When the
		// paid callback never landed the order is still at status 0, so fall
		// back to the paid status to surface it to the merchant.
		if ($status === 'partially_refunded') {
			$history_status_id = ($current_status_id > 0)
				? $current_status_id
				: (int)$this->config->get('payment_chip_paid_order_status_id');

			if ($history_status_id <= 0) {
				$history_status_id = (int)$this->config->get('config_order_status_id');
			}

			if ($history_status_id <= 0) {
				return;
			}

			$this->load->model('checkout/order');
			$comment = $this->language->get('payment_refunded') . ' ' . strtoupper($status) . ' ' . $purchase_id;
			$this->model_checkout_order->addHistory($order_id, $history_status_id, trim($comment), false);

			return;
		}

		if ($status === 'chargeback_reversed') {
			// The merchant keeps the funds, so the order is paid again.
			$order_status_id = (int)$this->config->get('payment_chip_paid_order_status_id');
			$comment = $this->language->get('payment_chargeback');
		} elseif ($status === 'chargeback') {
			$order_status_id = (int)$this->config->get('payment_chip_refunded_order_status_id');
			$comment = $this->language->get('payment_chargeback');
		} elseif (in_array($status, ['pending_refund', 'refunded'], true)) {
			$order_status_id = (int)$this->config->get('payment_chip_refunded_order_status_id');
			$comment = $this->language->get('payment_refunded');
		} else {
			// hold / preauthorized: keep the order in a pending, non-paid state.
			$order_status_id = (int)$this->config->get('config_order_status_id');
			$comment = $this->language->get('payment_pending');
		}

		if ($order_status_id <= 0) {
			$order_status_id = (int)$this->config->get('config_order_status_id');
		}

		if ($order_status_id <= 0) {
			return;
		}

		if ($current_status_id === $order_status_id) {
			return;
		}

		$this->load->model('checkout/order');
		$this->model_checkout_order->addHistory($order_id, $order_status_id, trim($comment . ' ' . strtoupper($status) . ' ' . $purchase_id), false);
	}

	/**
	 * @return void
	 */
	public function cancel_redirect() {
		$this->load->language('extension/chip/payment/chip');

		// Get order_id from request parameter.
		if (!isset($this->request->get['order_id'])) {
			exit($this->language->get('invalid_redirect'));
		}

		$order_id = (int)$this->request->get['order_id'];

		if (!$this->orderBelongsToCurrentCustomer($order_id)) {
			exit($this->language->get('invalid_redirect'));
		}

		// Load model and get report data.
		$this->load->model('extension/chip/payment/chip');
		$this->load->model('checkout/order');

		$this->model_extension_chip_payment_chip->set_keys($this->config->get('payment_chip_secret_key'), '');
		$this->acquireOrderLock($order_id);

		$report = $this->model_extension_chip_payment_chip->getReportByOrderId($order_id);

		if (!$report) {
			$this->releaseOrderLock($order_id);

			exit($this->language->get('invalid_redirect'));
		}

		$purchase_id = $report['chip_id'];

		$order_info = $this->model_checkout_order->getOrder($order_id);

		if (!$order_info || !$this->orderUsesChipPayment($order_info)) {
			$this->releaseOrderLock($order_id);

			exit($this->language->get('invalid_redirect'));
		}

		if ($this->orderIsPaidOrSettled($order_info, $report)) {
			$this->releaseOrderLock($order_id);

			$this->response->redirect($this->url->link('checkout/success'));

			return;
		}

		$purchase = $this->model_extension_chip_payment_chip->get_purchase($purchase_id);
		$purchase_status = $this->purchaseStatus($purchase);

		// Check the pre-payment status list first: CHIP still treats an
		// `error` purchase (a declined attempt) as payable, even though
		// purchaseIsFinalFailure() also matches it for local cancel. Cancel
		// at the gateway while the purchase is still open; only expired,
		// blocked and cancelled fall through to a local cancel without a
		// gateway call. Never cancel pending_*, hold or paid.
		if (in_array($purchase_status, ['created', 'sent', 'viewed', 'error', 'overdue'], true)) {
			// CHIP marks the purchase cancelled only through this endpoint, so
			// an abandoned purchase stays payable until it is called. Cancel
			// the order locally only when the gateway confirms cancellation.
			$cancel_result = $this->model_extension_chip_payment_chip->cancel_purchase($purchase_id);

			if ($this->purchaseStatus($cancel_result) !== 'cancelled') {
				$this->redirectUnchangedOnVerifiedPurchase($order_id, $order_info, $purchase, 'checkout/failure');

				return;
			}

			$purchase = $cancel_result;
		} elseif (!$this->purchaseIsFinalFailure($purchase)) {
			$this->redirectUnchangedOnVerifiedPurchase($order_id, $order_info, $purchase, 'checkout/failure');

			return;
		}

		// Only act when CHIP confirms a final non-paid state. This also makes a
		// cross-site GET harmless: it can only change an order whose purchase
		// the gateway has already ended.
		if (!$this->purchaseIsFinalFailure($purchase)) {
			$this->redirectUnchangedOnVerifiedPurchase($order_id, $order_info, $purchase, 'checkout/failure');

			return;
		}

		if ((int)$order_info['order_status_id'] !== (int)$this->config->get('payment_chip_canceled_order_status_id')) {
			$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_canceled_order_status_id'), $this->language->get('payment_canceled') . ' ' . $purchase_id, true);
		}

		// Update chip_report status to canceled.
		$this->model_extension_chip_payment_chip->updateReportStatus($purchase_id, 'canceled');

		$this->releaseOrderLock($order_id);

		$this->response->redirect($this->url->link('checkout/failure'));
	}

	/**
	 * @return void
	 */
	public function failure_redirect() {
		$this->load->language('extension/chip/payment/chip');

		// Get order_id from request parameter.
		if (!isset($this->request->get['order_id'])) {
			exit($this->language->get('invalid_redirect'));
		}

		$order_id = (int)$this->request->get['order_id'];

		if (!$this->orderBelongsToCurrentCustomer($order_id)) {
			exit($this->language->get('invalid_redirect'));
		}

		// Load model and get report data.
		$this->load->model('extension/chip/payment/chip');
		$this->load->model('checkout/order');

		$this->model_extension_chip_payment_chip->set_keys($this->config->get('payment_chip_secret_key'), '');
		$this->acquireOrderLock($order_id);

		$report = $this->model_extension_chip_payment_chip->getReportByOrderId($order_id);

		if (!$report) {
			$this->releaseOrderLock($order_id);

			exit($this->language->get('invalid_redirect'));
		}

		$purchase_id = $report['chip_id'];

		$order_info = $this->model_checkout_order->getOrder($order_id);

		if (!$order_info || !$this->orderUsesChipPayment($order_info)) {
			$this->releaseOrderLock($order_id);

			exit($this->language->get('invalid_redirect'));
		}

		if ($this->orderIsPaidOrSettled($order_info, $report)) {
			$this->releaseOrderLock($order_id);

			$this->response->redirect($this->url->link('checkout/success'));

			return;
		}

		$purchase = $this->model_extension_chip_payment_chip->get_purchase($purchase_id);

		if (!$this->purchaseIsFinalFailure($purchase)) {
			$this->redirectUnchangedOnVerifiedPurchase($order_id, $order_info, $purchase, 'checkout/failure');

			return;
		}

		if ((int)$order_info['order_status_id'] !== (int)$this->config->get('payment_chip_failed_order_status_id')) {
			$this->model_checkout_order->addHistory($order_id, $this->config->get('payment_chip_failed_order_status_id'), $this->language->get('payment_failed') . ' ' . $purchase_id, true);
		}

		// Update chip_report status to failed.
		$this->model_extension_chip_payment_chip->updateReportStatus($purchase_id, 'failed');

		$this->releaseOrderLock($order_id);

		$this->response->redirect($this->url->link('checkout/failure'));
	}

	/**
	 * @param array $purchase
	 * @param int   $customer_id
	 *
	 * @return void
	 */
	private function saveToken(array $purchase, int $customer_id): void {
		if (!isset($purchase['transaction_data']['extra'])) {
			return;
		}

		$extra = $purchase['transaction_data']['extra'];

		// Check if required fields exist.
		if (!isset($extra['card_type']) || !isset($extra['masked_pan']) || !isset($extra['expiry_month']) || !isset($extra['expiry_year'])) {
			return;
		}

		$token_data = [
			'customer_id'       => $customer_id,
			'token_id'          => $purchase['id'],
			'type'              => $extra['card_brand'],
			'card_name'         => isset($extra['cardholder_name']) ? $extra['cardholder_name'] : '',
			'card_number'       => $extra['masked_pan'],
			'card_expire_month' => $extra['expiry_month'],
			'card_expire_year'  => $extra['expiry_year']
		];

		$this->model_extension_chip_payment_chip->addToken($token_data);
	}

	/**
	 * Record the subscription plans in the cart before the customer is sent to CHIP.
	 *
	 * The cart is gone by the time the callback fires, so the plan has to be
	 * persisted here. The row starts as `pending` and only becomes `active`
	 * once a recurring token exists - a pending row is never charged.
	 *
	 * @param int $order_id
	 *
	 * @return void
	 */
	private function saveSubscriptionPlan(int $order_id): void {
		$this->load->model('extension/chip/payment/chip');

		if (!$this->model_extension_chip_payment_chip->cartHasSubscription()) {
			return;
		}

		$order_info = $this->model_checkout_order->getOrder($order_id);

		if (!$order_info) {
			return;
		}

		foreach ($this->cart->getProducts() as $product) {
			if (empty($product['subscription'])) {
				continue;
			}

			$this->saveSubscriptionPlanForProduct($order_info, $product['subscription'], $product);
		}
	}

	/**
	 * Persist one cart line's subscription plan.
	 *
	 * @param array $order_info
	 * @param array $plan      The cart line's `subscription` array.
	 * @param array $product   The cart line.
	 *
	 * @return void
	 */
	private function saveSubscriptionPlanForProduct(array $order_info, array $plan, array $product): void {
		$duration  = (int)$plan['duration'];
		$trial     = (int)$plan['trial_status'];
		$trial_len = (int)$plan['trial_duration'];

		/*
		 * The first cycle follows the trial schedule when the plan has a trial,
		 * otherwise the normal recurring schedule.
		 */
		if ($trial === 1 && $trial_len > 0) {
			$first_frequency = (string)$plan['trial_frequency'];
			$first_cycle     = (int)$plan['trial_cycle'];
		} else {
			$first_frequency = (string)$plan['frequency'];
			$first_cycle     = (int)$plan['cycle'];
		}

		$next = $this->model_extension_chip_payment_chip->nextCycleDate(date('Y-m-d H:i:s'), $first_frequency, $first_cycle);

		if ($next === null) {
			return;
		}

		$this->model_extension_chip_payment_chip->addSubscription([
			'order_id'            => (int)$order_info['order_id'],
			'order_recurring_id'  => (int)$plan['subscription_plan_id'],
			'customer_id'         => (int)$order_info['customer_id'],
			'customer_email'      => (string)$order_info['email'],
			'chip_token_id'       => 0,
			'recurring_token'     => '',
			'product_name'        => (string)$product['name'],
			'product_quantity'    => (int)$product['quantity'],
			'recurring_frequency' => (string)$plan['frequency'],
			'recurring_cycle'     => (int)$plan['cycle'],
			'recurring_duration'  => $duration,
			'recurring_price'     => (float)$plan['price'],
			'trial_price'         => (float)$plan['trial_price'],
			'trial_cycle'         => (int)$plan['trial_cycle'],
			'trial_frequency'     => (string)$plan['trial_frequency'],
			'trial_duration'      => $trial_len,
			'remaining'           => $duration,
			'trial_remaining'     => ($trial === 1 ? $trial_len : 0),
			'status'              => 'pending',
			'date_next'           => $next,
			'date_last_charge'    => '0000-00-00 00:00:00',
			'retry_count'         => 0
		]);
	}

	/**
	 * The next charge date for a subscription that is being re-armed.
	 *
	 * Mirrors the cron's own step choice: while trial cycles remain the plan
	 * advances by the trial schedule, otherwise by the recurring one. Computing
	 * this anywhere else would let the two drift, and a plan that re-arms onto
	 * the wrong cadence bills the customer on a schedule they never agreed to.
	 *
	 * @param array $subscription chip_subscription row.
	 * @param mixed $model        Loaded CHIP payment model. Required: PHP cannot
	 *                           see a caller's variable inside a helper, so the
	 *                           model must be threaded in explicitly.
	 *
	 * @return string Date, or '' when the schedule is unusable.
	 */
	private function rearmDate($subscription, $model) {
		if ((int)$subscription['trial_remaining'] > 0) {
			$frequency = (string)$subscription['trial_frequency'];
			$cycle     = (int)$subscription['trial_cycle'];
		} else {
			$frequency = (string)$subscription['recurring_frequency'];
			$cycle     = (int)$subscription['recurring_cycle'];
		}

		$next = $model->nextCycleDate(date('Y-m-d H:i:s'), $frequency, $cycle);

		return ($next === null) ? '' : $next;
	}

	/**
	 * Attach the recurring token once a recurring purchase is paid.
	 *
	 * The token is the purchase id. Until this runs the subscription stays
	 * `pending` and the cron ignores it, so a plan that never completed payment
	 * can never be charged.
	 *
	 * @param array $purchase   Paid CHIP purchase.
	 * @param array $order_info Order row.
	 * @param mixed $model      Loaded CHIP payment model.
	 *
	 * @return void
	 */
	private function attachSubscriptionToken(array $purchase, array $order_info, $model): void {
		if (!isset($purchase['is_recurring_token']) || $purchase['is_recurring_token'] !== true) {
			return;
		}

		$subscriptions = $model->getSubscriptionsByOrderId((int)$order_info['order_id']);

		if (!$subscriptions) {
			return;
		}

		foreach ($subscriptions as $subscription) {
			/*
			 * Re-arm a suspended row in the same call.
			 *
			 * Suspension zeroes date_next and leaves the retry ladder spent, so
			 * activating without restoring the schedule leaves a row that
			 * getDueSubscriptions() can never select again - the subscription
			 * reads as active and is never billed.
			 *
			 * A `pending` row is a plan that has never been paid; its schedule
			 * was just written by the checkout, so it is left alone.
			 */
			$rearm = ($subscription['status'] === 'suspended')
				? $this->rearmDate($subscription, $model)
				: '';

			$model->activateSubscription(
				(int)$subscription['chip_subscription_id'],
				(string)$purchase['id'],
				$model->findTokenIdByPurchase((string)$purchase['id']),
				$rearm
			);
		}
	}
}
