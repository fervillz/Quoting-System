<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Return true only on the production Loughlin Furniture hostname.
 * Staging/subdomains continue using their own WordPress admin email so testing
 * cannot accidentally send Quote System admin notifications to the live inbox.
 */
function qs_is_live_loughlin_site() {
	$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	$host = strtolower( preg_replace( '/^www\./', '', (string) $host ) );

	return 'loughlinfurniture.com.au' === $host;
}

/**
 * Return admin notification emails configured specifically for Quote System.
 *
 * The option is stored as an array, but string support keeps this resilient if
 * an older/manual value was ever saved.
 */
function qs_get_configured_admin_emails() {
	$value = get_option( 'qs_admin_notification_emails', array() );

	if ( is_string( $value ) ) {
		$value = preg_split( '/[\\s,;]+/', $value );
	}

	if ( ! is_array( $value ) ) {
		return array();
	}

	$emails = array();
	foreach ( $value as $email ) {
		$email = sanitize_email( (string) $email );
		if ( $email && is_email( $email ) ) {
			$emails[] = $email;
		}
	}

	return array_values( array_unique( $emails ) );
}

/**
 * Get all recipients for Quote System admin notifications.
 *
 * A configured list overrides the environment fallback. With no override the
 * existing behaviour remains unchanged: production goes to LF, while
 * staging/dev uses the WordPress Administration Email Address.
 */
function qs_get_admin_emails() {
	$configured = qs_get_configured_admin_emails();

	// On production, LF's main inbox must always receive admin notifications,
	// even when additional recipients (such as Drip Creative) are configured.
	if ( qs_is_live_loughlin_site() ) {
		$configured[] = 'info@loughlinfurniture.com.au';
		return array_values( array_unique( array_filter( $configured, 'is_email' ) ) );
	}

	if ( $configured ) {
		return $configured;
	}

	$fallback = sanitize_email( (string) get_option( 'admin_email' ) );
	return $fallback && is_email( $fallback ) ? array( $fallback ) : array();
}

/**
 * Backward-compatible display helper used by testing/logging screens.
 */
function qs_get_admin_email() {
	return implode( ', ', qs_get_admin_emails() );
}

/**
 * Core email sender.
 *
 * All Quote System emails should
 * pass through this function.
 */
function qs_send_email(
	$to,
	$subject,
	$message,
	$headers = array(),
	$attachments = array()
) {

	if ( empty( $headers ) ) {

		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
		);

	}

	return wp_mail(
		$to,
		$subject,
		$message,
		$headers,
		$attachments
	);

}

/**
 * Send email to admin.
 */
function qs_send_admin_email(
	$subject,
	$message,
	$attachments = array()
) {

	return qs_send_email(
		qs_get_admin_emails(),
		$subject,
		$message,
		array(),
		$attachments
	);

}

/**
 * Send email to customer.
 */
function qs_send_customer_email(
	$quote_id,
	$subject,
	$message,
	$attachments = array()
) {

	$email = get_post_meta(
		$quote_id,
		'_customer_email',
		true
	);

	if ( empty( $email ) ) {
		return false;
	}

	return qs_send_email(
		$email,
		$subject,
		$message,
		array(),
		$attachments
	);

}

/**
 * Render email template.
 */
function qs_render_email_template(
	$template,
	$data = array()
) {

	extract(
		$data
	);

	ob_start();

	include QS_PATH .
		'templates/' .
		$template;

	return ob_get_clean();

}

/**
 * Return local file paths for supporting documents uploaded against a quote.
 *
 * These are passed directly to wp_mail() when the quote is submitted so LF
 * admin receives the Joiner's JPG, PNG and PDF files with the notification.
 */
function qs_quote_supporting_document_attachments( $quote_id ) {
	$attachment_ids = get_post_meta( $quote_id, '_supporting_documents', true );
	if ( ! is_array( $attachment_ids ) ) {
		return array();
	}

	$attachments   = array();
	$allowed_mimes = array(
		'image/jpeg',
		'image/png',
		'application/pdf',
	);

	foreach ( array_unique( array_map( 'absint', $attachment_ids ) ) as $attachment_id ) {
		if ( ! $attachment_id || 'attachment' !== get_post_type( $attachment_id ) ) {
			continue;
		}

		$mime_type = get_post_mime_type( $attachment_id );
		if ( ! in_array( $mime_type, $allowed_mimes, true ) ) {
			continue;
		}

		$file_path = get_attached_file( $attachment_id );
		if ( ! $file_path || ! is_readable( $file_path ) ) {
			continue;
		}

		$attachments[] = $file_path;
	}

	return $attachments;
}

/**
 * Notify admin when quote submitted.
 */
function qs_email_quote_submitted(
	$quote_id
) {

	$quote_number = get_post_meta(
		$quote_id,
		'_quote_number',
		true
	);

	$subject = sprintf(
		'New Quote Submitted - %s',
		$quote_number
	);

	$message = qs_render_email_template(
		'email-admin.php',
		array(
			'quote_id' => $quote_id,
		)
	);

	$attachments = qs_quote_supporting_document_attachments( $quote_id );

	return qs_send_admin_email(
		$subject,
		$message,
		$attachments
	);

}

/**
 * Notify customer that quote
 * has been approved.
 */
function qs_email_quote_approved(
	$quote_id
) {

	$quote_number = get_post_meta(
		$quote_id,
		'_quote_number',
		true
	);

	$subject = sprintf(
		'Quote Approved - %s',
		$quote_number
	);

	$message = qs_render_email_template(
		'email-customer.php',
		array(
			'quote_id' => $quote_id,
		)
	);

	return qs_send_customer_email(
		$quote_id,
		$subject,
		$message
	);

}


/**
 * Build a temporary quotation PDF attachment with a friendly filename.
 *
 * The directory is unique to this send so simultaneous payment emails cannot
 * overwrite each other's files. The caller is responsible for cleanup.
 */
function qs_create_temporary_quotation_pdf_attachment( $quote_id ) {
	if ( ! function_exists( 'qs_generate_quotation_pdf' ) ) {
		return '';
	}

	$pdf_output = function_exists( 'qs_generate_quotation_pdf_output' )
		? qs_generate_quotation_pdf_output( $quote_id, true )
		: '';

	if ( is_wp_error( $pdf_output ) || '' === $pdf_output ) {
		$pdf = qs_generate_quotation_pdf( $quote_id );
		if ( ! $pdf || ! method_exists( $pdf, 'output' ) ) {
			return '';
		}
		$pdf_output = $pdf->output();
	}

	$quote_number = sanitize_file_name( get_post_meta( $quote_id, '_quote_number', true ) );
	$filename     = 'quotation-' . ( $quote_number ? $quote_number : $quote_id ) . '.pdf';
	$temp_dir     = trailingslashit( get_temp_dir() ) . 'quote-system-' . wp_generate_uuid4();

	if ( ! wp_mkdir_p( $temp_dir ) ) {
		return '';
	}

	$path  = trailingslashit( $temp_dir ) . $filename;
	$bytes = file_put_contents( $path, $pdf_output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	if ( false === $bytes ) {
		@rmdir( $temp_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return '';
	}

	return $path;
}

/**
 * Email the Joiner/customer a WooCommerce payment link for a quote.
 */
function qs_email_payment_request( $quote_id, $payment_type ) {
	if ( ! in_array( $payment_type, array( 'deposit', 'balance' ), true ) ) {
		return false;
	}

	$payment_url = qs_get_quote_payment_url( $quote_id, $payment_type );
	if ( ! $payment_url ) {
		return false;
	}

	$quote_number = get_post_meta( $quote_id, '_quote_number', true );
	$amount       = 'deposit' === $payment_type
		? qs_calculate_deposit( $quote_id )
		: qs_calculate_balance( $quote_id );

	$subject = sprintf(
		'%s - %s',
		'deposit' === $payment_type ? 'Deposit Payment Ready' : 'Final Payment Ready',
		$quote_number
	);

	$message = qs_render_email_template(
		'email-payment-request.php',
		array(
			'quote_id'       => $quote_id,
			'payment_type'   => $payment_type,
			'payment_url'    => $payment_url,
			'payment_amount' => $amount,
		)
	);

	$attachments = array();
	$temp_pdf    = '';

	if ( 'deposit' === $payment_type ) {
		$temp_pdf = qs_create_temporary_quotation_pdf_attachment( $quote_id );
		if ( $temp_pdf ) {
			$attachments[] = $temp_pdf;
		}
	}

	$sent = qs_send_customer_email(
		$quote_id,
		$subject,
		$message,
		$attachments
	);

	if ( $temp_pdf ) {
		$temp_dir = dirname( $temp_pdf );
		@unlink( $temp_pdf ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@rmdir( $temp_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	return $sent;
}

/**
 * Notify LF admin when WooCommerce confirms a quote payment.
 */
function qs_email_admin_payment_received( $quote_id, $payment_type, $order_id ) {
	if ( ! in_array( $payment_type, array( 'deposit', 'balance' ), true ) ) {
		return false;
	}

	$quote_number = get_post_meta( $quote_id, '_quote_number', true );
	$subject      = sprintf(
		'%s Received - %s',
		'deposit' === $payment_type ? 'Deposit Payment' : 'Final Payment',
		$quote_number
	);

	$message = qs_render_email_template(
		'email-payment-admin.php',
		array(
			'quote_id'     => $quote_id,
			'payment_type' => $payment_type,
			'order_id'     => $order_id,
		)
	);

	return qs_send_admin_email( $subject, $message );
}

/**
 * Confirm a received deposit to the Joiner/customer.
 *
 * The sent marker keeps this idempotent across WooCommerce payment hooks and
 * the manual "Mark Deposit Paid" action.
 */
function qs_email_deposit_received( $quote_id, $order_id = 0, $manual = false ) {
	$quote_id = absint( $quote_id );
	$order_id = absint( $order_id );
	if ( ! $quote_id ) {
		return false;
	}

	$sent_key = '_qs_deposit_customer_received_sent';
	if ( get_post_meta( $quote_id, $sent_key, true ) ) {
		return true;
	}

	$deposit_amount = qs_calculate_deposit( $quote_id );
	if ( $order_id && function_exists( 'wc_get_order' ) ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$deposit_amount = (float) $order->get_total();
		}
	}

	$total             = qs_calculate_total( $quote_id );
	$remaining_balance = max( 0, round( $total - $deposit_amount, 2 ) );
	$received_at       = current_time( 'timestamp' );
	$quote_number      = get_post_meta( $quote_id, '_quote_number', true );
	$subject           = sprintf( 'Deposit Received - %s', $quote_number );

	$message = qs_render_email_template(
		'email-deposit-received.php',
		array(
			'quote_id'          => $quote_id,
			'order_id'          => $order_id,
			'deposit_amount'     => $deposit_amount,
			'total_amount'       => $total,
			'remaining_balance'  => $remaining_balance,
			'received_at'        => $received_at,
			'manual'             => (bool) $manual,
		)
	);

	$sent = qs_send_customer_email( $quote_id, $subject, $message );
	if ( $sent ) {
		update_post_meta( $quote_id, $sent_key, current_time( 'mysql' ) );
	}

	return $sent;
}

/**
 * Confirm the completed quote workflow to the Joiner/customer after the
 * final WooCommerce payment has been confirmed.
 */
function qs_email_quote_paid_in_full( $quote_id ) {
	$quote_number = get_post_meta( $quote_id, '_quote_number', true );
	$subject      = sprintf( 'Payment Complete - %s', $quote_number );

	$message = qs_render_email_template(
		'email-payment-complete.php',
		array(
			'quote_id' => $quote_id,
		)
	);

	return qs_send_customer_email( $quote_id, $subject, $message );
}


/**
 * Return the Direct Bank Transfer accounts configured in WooCommerce.
 */
function qs_get_bacs_accounts() {
	$accounts = get_option( 'woocommerce_bacs_accounts', array() );
	return is_array( $accounts ) ? $accounts : array();
}

/**
 * Send Quote System-branded bank-transfer instructions after a Joiner chooses
 * BACS at WooCommerce checkout. This replaces WooCommerce's generic
 * customer_on_hold_order email for Quote System payment orders.
 */
function qs_email_quote_bacs_instructions( $quote_id, $payment_type, $order_id ) {
	if ( ! in_array( $payment_type, array( 'deposit', 'balance' ), true ) || ! function_exists( 'wc_get_order' ) ) {
		return false;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order || 'bacs' !== $order->get_payment_method() ) {
		return false;
	}

	$quote_number = get_post_meta( $quote_id, '_quote_number', true );
	$subject      = sprintf(
		'%s Bank Transfer Instructions - %s',
		'deposit' === $payment_type ? 'Deposit' : 'Final Balance',
		$quote_number
	);

	$gateway_instructions = '';
	if ( function_exists( 'WC' ) && WC() && WC()->payment_gateways() ) {
		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( isset( $gateways['bacs'] ) && is_object( $gateways['bacs'] ) && method_exists( $gateways['bacs'], 'get_option' ) ) {
			$gateway_instructions = (string) $gateways['bacs']->get_option( 'instructions', '' );
		}
	}

	$message = qs_render_email_template(
		'email-bank-transfer.php',
		array(
			'quote_id'            => $quote_id,
			'payment_type'        => $payment_type,
			'order_id'            => $order_id,
			'payment_amount'      => (float) $order->get_total(),
			'bank_accounts'       => qs_get_bacs_accounts(),
			'gateway_instructions'=> $gateway_instructions,
		)
	);

	return qs_send_customer_email( $quote_id, $subject, $message );
}
