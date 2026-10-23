<?php
defined('ABSPATH') || exit;

/**
 * Webhook Handler Class
 */
class Wompi_Portal_Pagos_Webhook_Handler {


	/**
	 * Constructor
	 */
	public function __construct() {
		add_action('woocommerce_api_wc_wompi', array($this, 'check_for_webhook'));
	}

	/**
	 * Check incoming requests for Wompi Webhook data and process them
	 */
	public function check_for_webhook() {

		// Verify if the request is from Wompi's webhook
		if ( ! Wompi_Portal_Pagos_Helper::is_webhook( true ) ) {
			return false;
		}

		// Read the input from php://input
		$input = sanitize_text_field(wp_unslash(file_get_contents('php://input')));

		// Validate if the input is not empty
		if ( empty( $input ) ) {
			WompiPortalPagos_Logger::log('Empty webhook payload');
			status_header(400); // Respond with 400 Bad Request status
			return;
		}

		// Try to decode the JSON input safely
		$response = json_decode( $input, false );

		// Validate that the JSON is correctly decoded and is an object
		if ( json_last_error() === JSON_ERROR_NONE && is_object( $response ) ) {

			// Process only the necessary fields from the webhook response
			if ( isset( $response->data->transaction ) && isset( $response->event ) ) {

				// Log only the event here. The transaction is NOT logged before the
				// checksum is validated, and it is masked when logged (see mask_transaction).
				WompiPortalPagos_Logger::log('Webhook event: ' . wp_json_encode( $response->event ));

				// Process the webhook with the specific data
				$this->process_webhook( $response, $response->event );

			} else {
				// Log if the structure of the webhook is invalid
				WompiPortalPagos_Logger::log('Invalid webhook structure');
				status_header(400); // Respond with 400 Bad Request status
			}

		} else {
			// Log the error if JSON is invalid
			WompiPortalPagos_Logger::log('Invalid JSON webhook response: ' . json_last_error_msg());
			status_header(400); // Respond with 400 Bad Request status
		}
	}


	/**
	 * Processes the incoming webhook
	 */
	public function process_webhook($response, $event) {
		switch ($event) {
			case Wompi_Portal_Pagos_API::EVENT_TRANSACTION_UPDATED:
				$this->process_webhook_payment($response);
				break;
			default:
				WompiPortalPagos_Logger::log('TRANSACTION Event Not Found');
				status_header(400);
		}
	}

	/**
	 * Process the payment
	 */
	public function process_webhook_payment($response) {
		$data = $response->data;
		// Validate response checksum. A malformed payload (e.g. missing signature)
		// makes is_valid_checksum throw; handle it as an invalid request (400)
		// instead of letting it become an unhandled fatal error.
		try {
			$checksum_valid = $this->is_valid_checksum($response);
		} catch (\Throwable $e) {
			WompiPortalPagos_Logger::log('TRANSACTION Invalid checksum (malformed payload)');
			status_header(400);
			return;
		}

		if ($checksum_valid) {
			// Validate transaction response
			if (isset($data->transaction)) {
				$transaction = $data->transaction;
				// Log the transaction only after the checksum is valid, and masked to
				// avoid storing sensitive card data (bin, last_four, exp_month, exp_year).
				WompiPortalPagos_Logger::log('Webhook transaction: ' . wp_json_encode($this->mask_transaction($transaction)));
				$order       = new WC_Order($transaction->reference);
				if ($this->is_payment_valid($order, $transaction)) {
					// Update order data
					$this->update_order_data($order, $transaction);
					$this->apply_status($order, $transaction);
					status_header(200);
				} else {
					$this->update_transaction_status($order, __('Wompi payment validation is invalid. TRANSACTION ID: ', 'wompi-portal-de-pagos') . ' (' . $transaction->id . ')', 'failed');
					status_header(400);
				}
			} else {
				WompiPortalPagos_Logger::log('TRANSACTION Response Not Found');
				status_header(400);
			}
		} else {
			WompiPortalPagos_Logger::log('TRANSACTION Invalid checksum');
			status_header(500);
		}
	}

	/**
	 * Validate transaction response
	 */
	protected function is_payment_valid($order, $transaction) {
		if (false === $order) {
			WompiPortalPagos_Logger::log('Order Not Found TRANSACTION ID: ' . $transaction->id);
			return false;
		}

		$order_id = method_exists($order, 'get_id') ? $order->get_id() : $order->id;

		if ('wompi' !== $order->get_payment_method()) {
			WompiPortalPagos_Logger::log('Payment method incorrect TRANSACTION ID: ' . $transaction->id . ' ORDER ID: ' . $order_id . ' PAYMENT METHOD: ' . $order->get_payment_method());
			return false;
		}

		$amount = Wompi_Portal_Pagos_Helper::get_amount_in_cents($order->get_total());
		if ($transaction->amount_in_cents !== $amount) {
			WompiPortalPagos_Logger::log('Amount incorrect  TRANSACTION ID: ' . $transaction->id . ' ORDER ID: ' . $order_id . ' AMOUNT: ' . $amount);
			return false;
		}

		return true;
	}

	/**
	 * Apply transaction status
	 */
	public function apply_status($order, $transaction) {
		switch ($transaction->status) {
			case Wompi_Portal_Pagos_API::STATUS_APPROVED:
				$order->payment_complete($transaction->id);
				$this->update_transaction_status($order, __('Wompi payment APPROVED. TRANSACTION ID: ', 'wompi-portal-de-pagos') . ' (' . $transaction->id . ')', 'processing');
				break;
			case Wompi_Portal_Pagos_API::STATUS_VOIDED:
				WompiPortalPagos_Gateway::process_void($order);
				$this->update_transaction_status($order, __('Wompi payment VOIDED. TRANSACTION ID: ', 'wompi-portal-de-pagos') . ' (' . $transaction->id . ')', 'voided');
				break;
			case Wompi_Portal_Pagos_API::STATUS_DECLINED:
				$this->update_transaction_status($order, __('Wompi payment DECLINED. TRANSACTION ID: ', 'wompi-portal-de-pagos') . ' (' . $transaction->id . ')', 'cancelled');
				break;
			default: // ERROR
				$this->update_transaction_status($order, __('Wompi payment ERROR. TRANSACTION ID: ', 'wompi-portal-de-pagos') . ' (' . $transaction->id . ')', 'failed');
		}
	}

	/**
	 * Update order data
	 */
	public function update_order_data($order, $transaction) {
		$order_id = method_exists($order, 'get_id') ? $order->get_id() : $order->id;
		// Check if order data was set
		if (!$order->get_transaction_id()) {
			// Set transaction id
			update_post_meta($order_id, '_transaction_id', $transaction->id);
			// Set payment method type
			update_post_meta($order_id, Wompi_Portal_Pagos_Main::FIELD_PAYMENT_METHOD_TYPE, $transaction->payment_method_type);
			// Set customer email
			if (!$order->get_billing_email()) {
				update_post_meta($order_id, '_billing_email', $transaction->customer_email);
				update_post_meta($order_id, '_billing_address_index', $transaction->customer_email);
			}
			// Set first name
			if (!$order->get_billing_first_name() && property_exists($transaction, 'customer_data') && property_exists($transaction->customer_data, 'full_name')) {
				update_post_meta($order_id, '_billing_first_name', $transaction->customer_data->full_name);
			}
			// Set last name
			if (!$order->get_billing_last_name()) {
				update_post_meta($order_id, '_billing_last_name', '');
			}
			// Set phone number
			if (!$order->get_billing_phone() && property_exists($transaction, 'customer_data') && property_exists($transaction->customer_data, 'phone_number')) {
				update_post_meta($order_id, '_billing_phone', $transaction->customer_data->phone_number);
			}
		}
	}

	/**
	 * Update transaction status
	 */
	public function update_transaction_status($order, $note, $status) {
		$order->add_order_note($note);
		$status = apply_filters('wc_wompi_order_status', $status, $order);
		if ($status) {
			$order->update_status($status);
		}
	}

	/**
	 * Return a masked copy of the transaction safe for logging.
	 *
	 * Sensitive card data (BIN, last four, expiration) must never reach the logs.
	 * A deep copy is returned so the original transaction object is left untouched
	 * for the downstream payment validation and order update logic.
	 *
	 * @param  object $transaction
	 * @return object
	 */
	private function mask_transaction($transaction) {
		// Deep copy to avoid mutating the original object.
		$encoded = wp_json_encode($transaction);

		// If encoding failed, do not silently return null (which would discard the
		// log entry). Log the failure and return an explicit error indicator.
		if (false === $encoded) {
			WompiPortalPagos_Logger::log('Could not encode transaction for masked logging');
			return (object) array('masking_error' => 'transaction could not be encoded');
		}

		$masked = json_decode($encoded);

		if (!is_object($masked)) {
			return (object) array('masking_error' => 'transaction could not be decoded');
		}

		$sensitive_keys = array('bin', 'last_four', 'exp_month', 'exp_year', 'name', 'card_holder');

		// Card data typically lives under payment_method.extra, but we also scrub
		// the top level defensively in case the structure changes.
		$targets = array($masked);
		if (isset($masked->payment_method) && is_object($masked->payment_method)) {
			$targets[] = $masked->payment_method;
			if (isset($masked->payment_method->extra) && is_object($masked->payment_method->extra)) {
				$targets[] = $masked->payment_method->extra;
			}
		}

		foreach ($targets as $target) {
			foreach ($sensitive_keys as $key) {
				if (isset($target->{$key})) {
					$target->{$key} = '***';
				}
			}
		}

		return $masked;
	}

	/**
	 * Validate response checksum according with https://docs.wompi.co/docs/en/eventos#seguridad
	 *
	 * @param  $response
	 * @return bool
	 * @throws Exception
	 */
	private function is_valid_checksum($response) {
		try {
			// Guard the expected structure before touching it. A malformed payload
			// (missing signature, properties not iterable, no checksum) is simply an
			// invalid checksum, not a fatal condition.
			if (!isset($response->signature)
				|| !is_object($response->signature)
				|| !isset($response->signature->properties)
				|| !is_array($response->signature->properties)
				|| !isset($response->signature->checksum)
				|| !isset($response->data)) {
				WompiPortalPagos_Logger::log('Invalid webhook signature structure');
				return false;
			}

			$toHash = '';
			//concatenate properties
			$properties = $response->signature->properties;
			foreach ($properties as $property) {
				$keys = explode('.', $property);

				$result = $response->data;
				foreach ($keys as $key) {
					$result = $result->{$key};
				}
				$toHash .= $result;
			}
			//concatenate timestamp
			$toHash .= $response->timestamp;
			//concatenate event private key
			if ('yes' === Wompi_Portal_Pagos_Main::get_setting('testmode')) {
				$toHash .= Wompi_Portal_Pagos_Main::get_setting('test_event_secret_key', '');
			} else {
				$toHash .= Wompi_Portal_Pagos_Main::get_setting('event_secret_key', '');
			}
			return hash_equals(hash('sha256', $toHash), (string) $response->signature->checksum);
		} catch (\Throwable $e) {
			// Catch both Exception and Error (PHP 8: accessing a property on a
			// missing/absent signature throws an Error, not an Exception).
			WompiPortalPagos_Logger::log('Exception while validating checksum: ' . $e->getMessage());
			throw $e;
		}
	}
}

new Wompi_Portal_Pagos_Webhook_Handler();
