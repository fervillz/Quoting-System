<?php
/**
 * Delivery Fee field and manual office pricing overrides for Quotes.
 *
 * The Quote System already uses _shipping in qs_calculate_total(). This file
 * exposes that existing adjustment as the office-facing "Delivery Fee" field
 * instead of introducing a second source of truth for the same charge.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replace the original Pricing & Workflow box with the same content plus the
 * Delivery Fee immediately after Additional Charges.
 */
function qs_register_delivery_fee_metabox() {
	remove_meta_box( 'qs_pricing_workflow', 'quote', 'side' );

	add_meta_box(
		'qs_pricing_workflow',
		'Pricing & Workflow',
		'qs_pricing_workflow_with_delivery_metabox',
		'quote',
		'side',
		'high'
	);
}
add_action( 'add_meta_boxes', 'qs_register_delivery_fee_metabox', 20 );

function qs_pricing_workflow_with_delivery_metabox( $post ) {
	$delivery_fee = (float) get_post_meta( $post->ID, '_shipping', true );

	ob_start();
	if ( function_exists( 'qs_pricing_workflow_with_estimated_lead_time_metabox' ) ) {
		qs_pricing_workflow_with_estimated_lead_time_metabox( $post );
	} else {
		qs_pricing_workflow_metabox( $post );
	}
	$pricing_html = ob_get_clean();

	ob_start();
	wp_nonce_field( 'qs_save_delivery_fee_' . $post->ID, 'qs_delivery_fee_nonce' );
	?>
	<p class="qs-delivery-fee-field">
		<label for="qs_delivery_fee_amount"><strong>Delivery Fee</strong></label>
		<input
			type="number"
			min="0"
			step="0.01"
			id="qs_delivery_fee_amount"
			name="qs_delivery_fee_amount"
			value="<?php echo esc_attr( $delivery_fee ); ?>"
			class="widefat"
		/>
		<span class="description">Added to the quote total and included in deposit/final-balance calculations.</span>
	</p>
	<?php
	$delivery_html = ob_get_clean();

	$pattern = '/(<p>\s*<label for="additional_charges"><strong>Additional Charges<\/strong><\/label>.*?<\/p>)/s';
	if ( preg_match( $pattern, $pricing_html ) ) {
		$pricing_html = preg_replace( $pattern, '$1' . $delivery_html, $pricing_html, 1 );
	} else {
		$pricing_html .= $delivery_html;
	}

	echo $pricing_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Original metabox HTML plus escaped local field markup.
}

function qs_save_delivery_fee( $post_id ) {
	if (
		empty( $_POST['qs_delivery_fee_nonce'] ) ||
		! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['qs_delivery_fee_nonce'] ) ),
			'qs_save_delivery_fee_' . $post_id
		)
	) {
		return;
	}

	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}

	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$delivery_fee = isset( $_POST['qs_delivery_fee_amount'] )
		? max( 0, (float) wp_unslash( $_POST['qs_delivery_fee_amount'] ) )
		: 0;

	update_post_meta( $post_id, '_shipping', $delivery_fee );

	if ( isset( $GLOBALS['qs_admin_pricing_before_save'][ $post_id ] ) ) {
		return; // Finalised after all admin pricing fields are saved.
	}

	// Keep the legacy display-only amount fields in sync for administrators.
	update_post_meta( $post_id, '_total', qs_calculate_total( $post_id ) );
	update_post_meta( $post_id, '_deposit_amount', qs_calculate_deposit( $post_id ) );
	update_post_meta( $post_id, '_balance_amount', qs_calculate_balance( $post_id ) );
}
add_action( 'save_post_quote', 'qs_save_delivery_fee', 40 );

/** Capture the item pricing inputs, ignoring non-pricing notes. */
function qs_admin_pricing_basis( $post_id ) {
	$basis = array();
	foreach ( array_keys( qs_component_definitions() ) as $component ) {
		$rows = qs_component_rows( $post_id, $component );
		foreach ( $rows as &$row ) {
			unset( $row['notes'] );
		}
		unset( $row );
		$basis[ $component ] = $rows;
	}
	foreach ( array( '_pricing_type', '_door_profile', '_timber', '_handle_profile', '_finish', '_paint_colour' ) as $key ) {
		$basis[ $key ] = get_post_meta( $post_id, $key, true );
	}
	return $basis;
}

/** Effective pricing inputs used by the customer total and payment orders. */
function qs_admin_pricing_amounts( $post_id ) {
	return array(
		'subtotal'           => round( (float) get_post_meta( $post_id, '_subtotal', true ), 2 ),
		'discount'           => qs_discount_value( $post_id ),
		'discount_type'      => qs_discount_type( $post_id ),
		'additional_charges' => (float) get_post_meta( $post_id, '_additional_charges', true ),
		'shipping'           => (float) get_post_meta( $post_id, '_shipping', true ),
	);
}

/** Capture the stored values before the main quote metabox save changes them. */
function qs_capture_admin_pricing_before_save( $post_id ) {
	if (
		! is_admin() ||
		! isset( $_POST['subtotal'] ) ||
		! is_scalar( $_POST['subtotal'] ) ||
		( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ||
		wp_is_post_revision( $post_id ) ||
		! current_user_can( 'edit_post', $post_id ) ||
		empty( $_POST['qs_project_details_nonce'] ) ||
		! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['qs_project_details_nonce'] ) ),
			'qs_save_project_details'
		)
	) {
		return;
	}

	$GLOBALS['qs_admin_pricing_before_save'][ $post_id ] = array(
		'basis'      => qs_admin_pricing_basis( $post_id ),
		'amounts'    => qs_admin_pricing_amounts( $post_id ),
		'subtotal'   => get_post_meta( $post_id, '_subtotal', true ),
		'calculated' => get_post_meta( $post_id, '_calculated_subtotal', true ),
	);
}
add_action( 'save_post_quote', 'qs_capture_admin_pricing_before_save', 1 );

/** Finalise pricing after rows, pricing type, discounts and delivery are saved. */
function qs_restore_admin_manual_subtotal( $post_id ) {
	if ( ! isset( $GLOBALS['qs_admin_pricing_before_save'][ $post_id ] ) ) {
		return;
	}

	$before = $GLOBALS['qs_admin_pricing_before_save'][ $post_id ];
	$posted = trim( (string) wp_unslash( $_POST['subtotal'] ) );
	$old_subtotal = round( (float) $before['subtotal'], 2 );
	$manual_changed = is_numeric( $posted ) && (
		'' === $before['subtotal'] || round( (float) $posted, 2 ) !== $old_subtotal
	);
	$basis_changed = $before['basis'] !== qs_admin_pricing_basis( $post_id );
	$had_override = '' !== $before['subtotal'] && (
		'' === $before['calculated'] || $old_subtotal !== round( (float) $before['calculated'], 2 )
	);

	// The row calculator already handles profile-end-panel corrections.
	$sync_was_active = ! empty( $GLOBALS['qs_item_config_pricing_sync'] );
	$GLOBALS['qs_item_config_pricing_sync'] = true;
	try {
		if ( $basis_changed || ( isset( $_POST['components'] ) && is_array( $_POST['components'] ) ) ) {
			qs_recalculate_quote_pricing( $post_id );
		}

		if ( $manual_changed ) {
			update_post_meta( $post_id, '_subtotal', round( (float) $posted, 2 ) );
		} elseif ( $had_override && ! $basis_changed ) {
			// Preserve a negotiated subtotal on unrelated admin edits.
			update_post_meta( $post_id, '_subtotal', $old_subtotal );
		}
	} finally {
		$GLOBALS['qs_item_config_pricing_sync'] = $sync_was_active;
		unset( $GLOBALS['qs_admin_pricing_before_save'][ $post_id ] );
	}

	// Synchronise open orders using only the final, effective pricing.
	if ( $before['amounts'] !== qs_admin_pricing_amounts( $post_id ) ) {
		qs_sync_open_payment_orders_on_price_change( 0, $post_id, '_subtotal', get_post_meta( $post_id, '_subtotal', true ) );
	}

	update_post_meta( $post_id, '_total', qs_calculate_total( $post_id ) );
	update_post_meta( $post_id, '_deposit_amount', qs_calculate_deposit( $post_id ) );
	update_post_meta( $post_id, '_balance_amount', qs_calculate_balance( $post_id ) );
}
add_action( 'save_post_quote', 'qs_restore_admin_manual_subtotal', 50 );
