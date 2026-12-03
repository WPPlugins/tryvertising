<?php
/**
 * Sample credit, order admin display, sample packs list, and the
 * sample-to-full conversion report.
 *
 * Credit rule, stated plainly: when a sample order completes, one
 * single-use coupon is created for the amount actually paid for the
 * sample lines (line totals, excluding tax and shipping), restricted
 * to the sampled product(s), expiring 30 days later. Free sample
 * orders pay nothing, so they create no credit, and credit can never
 * exceed the sample amount paid. A coupon is created once per order;
 * re-completing the same order does not create a second one.
 *
 * No payment, billing, or card code exists in this plugin. It uses
 * normal WooCommerce checkout, and the coupon is a normal WooCommerce
 * coupon.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function tryv_credit_report_init() {
	add_action( 'woocommerce_order_status_completed', 'tryv_maybe_generate_sample_credit' );
	add_action( 'woocommerce_order_status_refunded', 'tryv_maybe_revoke_sample_credit' );
	add_action( 'woocommerce_order_status_cancelled', 'tryv_maybe_revoke_sample_credit' );
	add_action( 'woocommerce_order_partially_refunded', 'tryv_maybe_reduce_sample_credit_on_partial_refund', 10, 2 );
	add_action( 'woocommerce_email_after_order_table', 'tryv_email_sample_credit', 10, 4 );

	// Admin order list column, HPOS and legacy.
	add_filter( 'manage_woocommerce_page_wc-orders_columns', 'tryv_add_order_column' );
	add_action( 'manage_woocommerce_page_wc-orders_custom_column', 'tryv_render_order_column', 10, 2 );
	add_filter( 'manage_edit-shop_order_columns', 'tryv_add_order_column' );
	add_action( 'manage_shop_order_posts_custom_column', 'tryv_render_legacy_order_column', 10, 2 );

	// D1: menu pages are NOT registered here. add_submenu_page()
	// is defined only in wp-admin includes, which are not loaded
	// at plugins_loaded, so registering menus here fatalled on a
	// stock install. They run on admin_menu instead.
	add_action( 'admin_menu', 'tryv_credit_report_menu' );

	// D2: cap sample credit to eligible lines. See
	// tryv_filter_sample_coupon_items() below.
	add_filter( 'woocommerce_coupon_get_items_to_apply', 'tryv_filter_sample_coupon_items', 10, 3 );
}

/**
 * Register the report and packs menu pages.
 * Runs on admin_menu only — never on plugins_loaded (D1).
 */
function tryv_credit_report_menu() {
	add_submenu_page(
		'woocommerce',
		__( 'Sample Conversion Report', 'tryvertising' ),
		__( 'Sample Conversion', 'tryvertising' ),
		'manage_woocommerce',
		'tryv-sample-report',
		'tryv_render_report_page'
	);
	add_submenu_page(
		'woocommerce',
		__( 'Sample Packs', 'tryvertising' ),
		__( 'Sample Packs', 'tryvertising' ),
		'manage_woocommerce',
		'tryv-sample-packs',
		'tryv_render_packs_page'
	);
}

/**
 * Is this coupon a sample credit coupon issued by this plugin?
 *
 * New coupons carry _tryv_sample_credit meta. Coupons issued before
 * the 1.0.3 rename (the v1.0.2 test build) carry _sc_sample_credit
 * meta and the SC- code prefix instead, so they are also recognised by their code prefix (TRYV- or SC-)
 * together with the sample-credit description, so the D2 cap applies
 * to already-issued coupons too, not just to new ones.
 *
 * @param WC_Coupon $coupon Coupon object.
 * @return bool
 */
function tryv_is_sample_credit_coupon( $coupon ) {
	if ( ! is_object( $coupon ) || ! method_exists( $coupon, 'get_meta' ) ) {
		return false;
	}
	if ( 'yes' === $coupon->get_meta( '_tryv_sample_credit', true ) ) {
		return true;
	}
	$code = method_exists( $coupon, 'get_code' ) ? (string) $coupon->get_code() : '';
	$description = method_exists( $coupon, 'get_description' ) ? (string) $coupon->get_description() : '';
	// Coupons issued before the 1.0.3 rename used the SC- code prefix.
	if ( ( 0 === strpos( $code, 'TRYV-' ) || 0 === strpos( $code, 'SC-' ) ) && false !== strpos( $description, 'Sample credit from sample order' ) ) {
		return true;
	}
	return false;
}

/**
 * D2 — Cap sample credit to eligible lines, in code.
 *
 * Proven leak (test site T10/T12): WooCommerce's fixed_cart
 * coupon type does NOT cap the discount to the eligible line's
 * total. Its item list is built as "valid for product OR valid
 * for cart", and fixed_cart IS valid for cart, so non-sampled
 * products were included in the items to apply. A $20 coupon
 * restricted to a $5 sampled product therefore discounted $20
 * across a $5 + $100 cart (total $85, expected $100).
 *
 * This filter (woocommerce_coupon_get_items_to_apply, WooCommerce
 * 8.8+) runs after WooCommerce builds that list and before any
 * discount is calculated. For sample credit coupons only, it
 * drops every item that is NOT positively identified as an
 * eligible (sampled) product — fail closed: an item whose
 * product cannot be determined is dropped, not discounted.
 * With only eligible items left, WooCommerce's own per-item
 * cap (discount per item cannot exceed that item's price, and
 * fully discounted items are filtered out before any remainder
 * is redistributed) caps the total sample discount at the
 * eligible line subtotal. Example, re-proving T10: $20 coupon,
 * $5 eligible + $100 non-sampled -> non-sampled item dropped,
 * discount $5 only, cart total $100. Stacking (T12) is likewise
 * capped: the sample portion can never exceed the eligible
 * subtotal, whatever other coupons do to the rest of the cart.
 *
 * This is the enforcement, not a documentation hope: if this
 * filter is removed, the leak returns, because fixed_cart
 * alone does not enforce the cap. The coupon type is kept as
 * fixed_cart (not fixed_product, which would discount per unit
 * and over-discount multi-unit eligible carts) precisely
 * because this filter supplies the missing cap.
 *
 * @param array      $items_to_apply Items WooCommerce would discount.
 * @param WC_Coupon  $coupon Coupon being applied.
 * @param WC_Discounts $discounts Discounts object.
 * @return array Items to actually discount.
 */
function tryv_filter_sample_coupon_items( $items_to_apply, $coupon, $discounts ) {
	if ( ! tryv_is_sample_credit_coupon( $coupon ) ) {
		return $items_to_apply;
	}
	$eligible_ids = array();
	if ( method_exists( $coupon, 'get_product_ids' ) ) {
		$eligible_ids = array_map( 'absint', (array) $coupon->get_product_ids() );
	}
	$kept = array();
	foreach ( (array) $items_to_apply as $item ) {
		$product = null;
		if ( isset( $item->product ) && is_object( $item->product ) ) {
			$product = $item->product;
		} elseif ( isset( $item->object ) && is_object( $item->object ) && method_exists( $item->object, 'get_product' ) ) {
			$product = $item->object->get_product();
		}
		if ( ! $product || ! method_exists( $product, 'get_id' ) ) {
			// Fail closed for sample coupons: unknown item, no discount.
			continue;
		}
		$candidate_ids = array( absint( $product->get_id() ) );
		if ( method_exists( $product, 'get_parent_id' ) ) {
			$candidate_ids[] = absint( $product->get_parent_id() );
		}
		if ( count( array_intersect( $candidate_ids, $eligible_ids ) ) > 0 ) {
			$kept[] = $item;
		}
	}
	return $kept;
}

/**
 * Customer key for linking a sample to a later full purchase: the
 * billing email when present, otherwise the user ID. Guests without
 * an email cannot be linked, and the report says so rather than
 * guessing.
 *
 * @param WC_Order $order Order object.
 * @return string
 */
function tryv_customer_key( $order ) {
	// D3 guard: WC_Order_Refund objects (returned alongside orders
	// by wc_get_orders() once refunds exist) have no
	// get_billing_email() method. Never call it on a non-order.
	if ( ! is_object( $order ) || ! method_exists( $order, 'get_billing_email' ) ) {
		$id = ( is_object( $order ) && method_exists( $order, 'get_id' ) ) ? absint( $order->get_id() ) : 0;
		return 'unknown:' . $id;
	}
	$email = strtolower( trim( (string) $order->get_billing_email() ) );
	if ( '' !== $email ) {
		return 'email:' . $email;
	}
	$user_id = absint( $order->get_customer_id() );
	if ( $user_id > 0 ) {
		return 'user:' . $user_id;
	}
	return 'unknown:' . $order->get_id();
}

/**
 * Sampled product IDs for one order line, for credit restriction and
 * for the report: the expanded list for a pack, otherwise the single
 * sampled identity — but with the pack's OWN ID filtered out.
 * Since v1.0.1 the line stores [pack ID, component IDs...] so limit
 * accounting can count the pack itself (see cart.php). Credit and
 * the report must stay component-only: credit is restricted to the
 * materials sampled, not to another pack, and the report counts a
 * pack order as a sample of each component, not as a sample of the
 * pack. Filtering here, in the only function credit/report use,
 * keeps that distinction without touching limit accounting.
 *
 * @param WC_Order_Item_Product $item Order line item.
 * @return int[]
 */
function tryv_line_sampled_ids( $item ) {
	$raw = $item->get_meta( '_tryv_sampled_ids', true );
	$ids = array();
	if ( is_array( $raw ) ) {
		$ids = array_map( 'absint', $raw );
	} elseif ( '' !== $raw && null !== $raw ) {
		$ids = array_map( 'absint', explode( ',', (string) $raw ) );
	} else {
		$ids = array( absint( $item->get_product_id() ) );
	}
	if ( 'yes' === $item->get_meta( '_tryv_is_pack', true ) ) {
		$pack_id = absint( $item->get_meta( '_tryv_pack_id', true ) );
		if ( $pack_id <= 0 ) {
			$pack_id = absint( $item->get_product_id() );
		}
		$ids = array_filter( $ids, function ( $id ) use ( $pack_id ) {
			return absint( $id ) !== $pack_id;
		} );
	}
	return array_values( array_unique( array_filter( $ids ) ) );
}

/**
 * Amount paid for the sample lines of an order, excluding tax and
 * shipping: the sum of sample line totals.
 *
 * Tax basis, decided (T13, v1.0.2): NET, deliberately. Proven on
 * the local test site: a $20 tax-inclusive sample creates
 * $18.18 credit, because get_total() is net of tax. That is the
 * documented basis — credit equals product value excluding tax,
 * not the gross amount paid at checkout. Do NOT describe this
 * coupon as gross credit anywhere in plugin or README copy.
 * If a shop wants gross credit, that is a future basis change
 * (use line total + line tax), not a silent reinterpretation.
 *
 * @param WC_Order $order Order object.
 * @return float
 */
function tryv_sample_amount_paid( $order ) {
	$total = 0.0;
	foreach ( $order->get_items() as $item ) {
		if ( 'yes' !== $item->get_meta( '_tryv_sample', true ) ) {
			continue;
		}
		$total += (float) $item->get_total();
	}
	return max( 0, $total );
}

/**
 * Sampled product IDs for an order, expanding packs to components.
 * For coupon restriction, variation IDs are paired with their parent
 * product IDs, since a later full purchase may be either.
 *
 * @param WC_Order $order Order object.
 * @return int[]
 */
function tryv_order_sampled_product_ids( $order ) {
	$ids = array();
	foreach ( $order->get_items() as $item ) {
		if ( 'yes' !== $item->get_meta( '_tryv_sample', true ) ) {
			continue;
		}
		foreach ( tryv_line_sampled_ids( $item ) as $sampled_id ) {
			$ids[] = $sampled_id;
			$product = wc_get_product( $sampled_id );
			if ( $product && $product->is_type( 'variation' ) ) {
				$ids[] = $product->get_parent_id();
			}
		}
		// A pack line's own product ID is not a full product to buy
		// later, so it is deliberately not added here.
	}
	return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
}

/**
 * Generate a unique coupon code, checking against existing coupons.
 *
 * @return string
 */
function tryv_unique_coupon_code() {
	for ( $attempt = 0; $attempt < 10; $attempt++ ) {
		$code = 'TRYV-' . strtoupper( wp_generate_password( 10, false, false ) );
		$exists = false;
		if ( function_exists( 'wc_get_coupon_id_by_code' ) ) {
			$exists = wc_get_coupon_id_by_code( $code ) > 0;
		} else {
			$coupon = new WC_Coupon( $code );
			$exists = $coupon->get_id() > 0;
		}
		if ( ! $exists ) {
			return $code;
		}
	}
	// Last resort: timestamp makes the code unique even if the loop
	// above somehow collided ten times in a row.
	return 'TRYV-' . strtoupper( wp_generate_password( 8, false, false ) ) . '-' . time();
}

/**
 * Create the sample credit coupon when a sample order completes.
 *
 * @param int $order_id Order ID.
 */
function tryv_maybe_generate_sample_credit( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}
	if ( 'yes' !== $order->get_meta( '_tryv_sample_order', true ) ) {
		return;
	}
	// QC minor, free-order re-complete note spam: 0 is a valid
	// marker meaning "checked, no coupon", but 0 is falsy in PHP,
	// so the old truthiness check re-ran (and re-noted) on every
	// re-complete of a free order. Check for "meta is present"
	// instead of "meta is truthy". A previously revoked coupon
	// (see tryv_maybe_revoke_sample_credit) is likewise not restored
	// on re-complete: the admin must extend it manually if the
	// reinstatement is genuine, and the note below says so once.
	$existing_coupon_id = $order->get_meta( '_tryv_credit_coupon_id', true );
	if ( '' !== $existing_coupon_id && null !== $existing_coupon_id ) {
		if ( 'yes' === $order->get_meta( '_tryv_credit_revoked', true ) ) {
			$order->add_order_note( __( 'Sample credit was previously revoked on refund or cancellation and is not automatically restored on re-completion. Extend the coupon manually if this reinstatement is genuine.', 'tryvertising' ), false );
			$order->update_meta_data( '_tryv_credit_revoked', 'noted' );
			$order->save();
		}
		return;
	}
	$amount = tryv_sample_amount_paid( $order );
	if ( $amount <= 0 ) {
		$order->add_order_note( __( 'No sample credit was created: this sample order was free, so there is no sample amount to credit.', 'tryvertising' ), false );
		$order->update_meta_data( '_tryv_credit_coupon_id', 0 );
		$order->save();
		return;
	}
	$product_ids = tryv_order_sampled_product_ids( $order );
	if ( empty( $product_ids ) ) {
		$order->add_order_note( __( 'No sample credit was created: no sampled products were found on this order.', 'tryvertising' ), false );
		// Mark as checked, so re-completing does not re-note.
		$order->update_meta_data( '_tryv_credit_coupon_id', 0 );
		$order->save();
		return;
	}
	$code   = tryv_unique_coupon_code();
	$coupon = new WC_Coupon();
	$coupon->set_code( $code );
	// D2: fixed_cart alone does NOT cap the discount to eligible
	// lines (proven leak, T10/T12). The cap is enforced by
	// tryv_filter_sample_coupon_items(), which identifies sample
	// coupons by this meta (and, for pre-rename coupons, by code
	// prefix + description). Do not remove this meta without
	// replacing the cap mechanism.
	$coupon->update_meta_data( '_tryv_sample_credit', 'yes' );
	$coupon->update_meta_data( '_tryv_sample_order_id', absint( $order_id ) );
	$coupon->set_discount_type( 'fixed_cart' );
	$coupon->set_amount( $amount );
	$coupon->set_product_ids( $product_ids );
	$coupon->set_usage_limit( 1 );
	$coupon->set_usage_limit_per_user( 1 );
	$coupon->set_date_expires( time() + ( TRYV_CREDIT_EXPIRY_DAYS * DAY_IN_SECONDS ) );
	$coupon->set_description(
		sprintf(
			/* translators: %d: sample order number */
			__( 'Sample credit from sample order #%d. Single use, restricted to the sampled product(s).', 'tryvertising' ),
			$order->get_order_number()
		)
	);
	$email = $order->get_billing_email();
	if ( '' !== $email ) {
		$coupon->set_email_restrictions( array( $email ) );
	}
	$coupon->save();
	if ( ! $coupon->get_id() ) {
		$order->add_order_note( __( 'Sample credit could not be created for this order.', 'tryvertising' ), false );
		$order->save();
		return;
	}
	$expires = $coupon->get_date_expires();
	$expires_text = $expires ? $expires->date_i18n( get_option( 'date_format' ) ) : '';
	$order->update_meta_data( '_tryv_credit_coupon_id', $coupon->get_id() );
	$order->update_meta_data( '_tryv_credit_coupon_code', $code );
	$order->update_meta_data( '_tryv_credit_amount', $amount );
	$order->update_meta_data( '_tryv_credit_expires', $expires_text );
	$order->save();
	// Customer note: this is what the customer sees on their order,
	// and it is also surfaced in the order email by tryv_email_sample_credit.
	$order->add_order_note(
		sprintf(
			/* translators: %1$s coupon code, %2$s amount, %3$s expiry date */
			__( 'Thank you for ordering a sample. Your sample credit code is %1$s, worth %2$s towards the sampled product(s). It is single-use and expires on %3$s.', 'tryvertising' ),
			$code,
			wc_price( $amount ),
			$expires_text
		),
		true
	);
}

/**
 * On refund or cancellation, expire an unused sample credit coupon.
 * A coupon that has already been used cannot be clawed back, and the
 * order note says so rather than pretending otherwise.
 *
 * @param int $order_id Order ID.
 */
function tryv_maybe_revoke_sample_credit( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}
	$coupon_id = absint( $order->get_meta( '_tryv_credit_coupon_id', true ) );
	if ( $coupon_id <= 0 ) {
		return;
	}
	$coupon = new WC_Coupon( $coupon_id );
	if ( ! $coupon->get_id() ) {
		return;
	}
	if ( $coupon->get_usage_count() > 0 ) {
		$order->add_order_note( __( 'Sample credit was already used, so it cannot be withdrawn on refund or cancellation.', 'tryvertising' ), false );
		return;
	}
	$coupon->set_date_expires( time() - DAY_IN_SECONDS );
	$coupon->save();
	// Mark revocation so a later re-complete does not silently
	// restore credit, and so it is not re-noted repeatedly.
	$order->update_meta_data( '_tryv_credit_revoked', 'yes' );
	$order->add_order_note( __( 'Unused sample credit has been expired because this sample order was refunded or cancelled.', 'tryvertising' ), false );
	$order->save();
}

/**
 * On a PARTIAL refund of a sample order, reduce the unused credit
 * coupon by the refunded sample line amount (QC fix M4).
 *
 * Sample carts are sample-only (mixed carts are blocked), so a
 * refund on a sample order is a refund of sample lines. The
 * reduction therefore uses refund line totals, which matches the
 * basis credit was created on (line totals, excluding tax and
 * shipping — see tryv_sample_amount_paid). Tax/shipping refunded on
 * the same refund do not reduce credit, because they never created
 * credit. If the reduction reaches zero, the coupon is expired.
 * If the coupon was already used, it cannot be clawed back, and
 * the order note says so. Full refunds do not reach this hook:
 * they change the order status and are handled by
 * tryv_maybe_revoke_sample_credit instead, so there is no double
 * reduction for a full refund.
 *
 * @param int $order_id Order ID.
 * @param int $refund_id Refund order ID.
 */
function tryv_maybe_reduce_sample_credit_on_partial_refund( $order_id, $refund_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}
	if ( 'yes' !== $order->get_meta( '_tryv_sample_order', true ) ) {
		return;
	}
	$coupon_id = absint( $order->get_meta( '_tryv_credit_coupon_id', true ) );
	if ( $coupon_id <= 0 ) {
		return;
	}
	$coupon = new WC_Coupon( $coupon_id );
	if ( ! $coupon->get_id() ) {
		return;
	}
	if ( $coupon->get_usage_count() > 0 ) {
		$order->add_order_note( __( 'Sample credit was already used, so a partial refund cannot reduce it.', 'tryvertising' ), false );
		return;
	}
	$refund = wc_get_order( $refund_id );
	if ( ! $refund ) {
		return;
	}
	$refunded_sample = 0.0;
	foreach ( $refund->get_items() as $refund_item ) {
		// Refund line totals are negative; take the absolute value.
		$refunded_sample += abs( (float) $refund_item->get_total() );
	}
	if ( $refunded_sample <= 0 ) {
		return;
	}
	$current = (float) $coupon->get_amount();
	$new     = max( 0, $current - $refunded_sample );
	if ( $new <= 0 ) {
		$coupon->set_date_expires( time() - DAY_IN_SECONDS );
		$coupon->save();
		$order->update_meta_data( '_tryv_credit_revoked', 'yes' );
		$order->update_meta_data( '_tryv_credit_amount', 0 );
		$order->add_order_note( __( 'Unused sample credit has been expired because a partial refund covered the full sample amount.', 'tryvertising' ), false );
		$order->save();
		return;
	}
	$coupon->set_amount( $new );
	$coupon->save();
	$order->update_meta_data( '_tryv_credit_amount', $new );
	$order->add_order_note(
		sprintf(
			/* translators: %1$s old amount, %2$s new amount */
			__( 'Unused sample credit has been reduced from %1$s to %2$s because of a partial refund.', 'tryvertising' ),
			wc_price( $current ),
			wc_price( $new )
		),
		false
	);
	$order->save();
}

/**
 * Show the sample credit in the customer order email, when one exists.
 * Only the code, amount and expiry are shown — never any other
 * customer's data.
 *
 * @param WC_Order $order Order object.
 * @param bool     $sent_to_admin Whether the email goes to admin.
 * @param bool     $plain_text Whether the email is plain text.
 * @param WC_Email $email Email object.
 */
function tryv_email_sample_credit( $order, $sent_to_admin, $plain_text, $email ) {
	if ( $sent_to_admin ) {
		return;
	}
	$code = $order->get_meta( '_tryv_credit_coupon_code', true );
	if ( '' === $code ) {
		return;
	}
	$amount  = (float) $order->get_meta( '_tryv_credit_amount', true );
	$expires = $order->get_meta( '_tryv_credit_expires', true );
	if ( $plain_text ) {
		echo "\n" . esc_html__( 'Your sample credit', 'tryvertising' ) . "\n";
		echo esc_html(
			sprintf(
				/* translators: %1$s code, %2$s amount, %3$s expiry */
				__( 'Code: %1$s — %2$s towards the sampled product(s), single-use, expires %3$s.', 'tryvertising' ),
				esc_html( $code ),
				wp_strip_all_tags( wc_price( $amount ) ),
				esc_html( $expires )
			)
		) . "\n";
		return;
	}
	echo '<h2>' . esc_html__( 'Your sample credit', 'tryvertising' ) . '</h2>';
	echo '<p>' . wp_kses_post(
		sprintf(
			/* translators: %1$s code, %2$s amount, %3$s expiry */
			__( 'Code: %1$s — %2$s towards the sampled product(s), single-use, expires %3$s.', 'tryvertising' ),
			'<strong>' . esc_html( $code ) . '</strong>',
			esc_html( wp_strip_all_tags( wc_price( $amount ) ) ),
			esc_html( $expires )
		)
	) . '</p>';
}

/**
 * Add the Sample column to the orders list.
 *
 * @param array $columns Existing columns.
 * @return array
 */
function tryv_add_order_column( $columns ) {
	$columns['tryv_sample'] = __( 'Sample', 'tryvertising' );
	return $columns;
}

/**
 * Render the Sample column (HPOS).
 *
 * @param string $column Column key.
 * @param WC_Order $order Order object.
 */
function tryv_render_order_column( $column, $order ) {
	if ( 'tryv_sample' !== $column ) {
		return;
	}
	echo 'yes' === $order->get_meta( '_tryv_sample_order', true ) ? esc_html__( 'Sample', 'tryvertising' ) : '&mdash;';
}

/**
 * Render the Sample column (legacy posts list).
 *
 * @param string $column Column key.
 * @param int    $post_id Order post ID.
 */
function tryv_render_legacy_order_column( $column, $post_id ) {
	if ( 'tryv_sample' !== $column ) {
		return;
	}
	$order = wc_get_order( $post_id );
	if ( ! $order ) {
		echo '&mdash;';
		return;
	}
	echo 'yes' === $order->get_meta( '_tryv_sample_order', true ) ? esc_html__( 'Sample', 'tryvertising' ) : '&mdash;';
}

/**
 * Compute the conversion report from real order data. Orders are read
 * oldest-first so a full purchase only counts when it comes after a
 * sample from the same customer for the same product.
 *
 * Statuses are processing and completed ONLY, on purpose — unlike
 * limit accounting, which also counts pending/on-hold (see
 * cart.php). A pending sample is not yet a real sample for
 * conversion purposes. Scale note (QC minor): this reads all
 * processing/completed orders in one pass with no pagination or
 * date filter in v1, so it will be slow on a very large store;
 * the same applies to prior-usage lookups in cart.php, which are
 * cached per request but still scan matching orders.
 *
 * @return array Per-product stats, keyed by product ID.
 */
function tryv_compute_conversion_report() {
	$orders = wc_get_orders(
		array(
			'limit'   => -1,
			'status'  => array( 'wc-processing', 'wc-completed' ),
			'orderby' => 'date',
			'order'   => 'ASC',
		)
	);
	$stats = array();
	// $sampled[product_id][customer_key] = sample order ID (first sample).
	$sampled = array();

	$ensure = function ( $product_id ) use ( &$stats ) {
		if ( ! isset( $stats[ $product_id ] ) ) {
			$stats[ $product_id ] = array(
				'sample_orders'       => array(),
				'sampled_customers'   => array(),
				'converted_customers' => array(),
				'full_orders'         => array(),
			);
		}
	};

	foreach ( $orders as $order ) {
		// D3: wc_get_orders() returns WC_Order_Refund objects
		// alongside shop orders once refunds exist. A refund is
		// not a sample or a full purchase, and calling order
		// methods on it fatals the report. Skip anything that
		// is not a shop order, in addition to the method guard
		// in tryv_customer_key().
		if ( ! $order instanceof WC_Order ) {
			continue;
		}
		if ( method_exists( $order, 'get_type' ) && 'shop_order' !== $order->get_type() ) {
			continue;
		}
		$customer = tryv_customer_key( $order );
		$order_id = $order->get_id();
		foreach ( $order->get_items() as $item ) {
			if ( 'yes' === $item->get_meta( '_tryv_sample', true ) ) {
				foreach ( tryv_line_sampled_ids( $item ) as $product_id ) {
					$ensure( $product_id );
					$stats[ $product_id ]['sample_orders'][ $order_id ] = true;
					if ( 0 !== strpos( $customer, 'unknown:' ) ) {
						$stats[ $product_id ]['sampled_customers'][ $customer ] = true;
						if ( ! isset( $sampled[ $product_id ][ $customer ] ) ) {
							$sampled[ $product_id ][ $customer ] = $order_id;
						}
					}
				}
				continue;
			}
			// Full purchase: product ID and, for variations, variation ID.
			$candidates = array( absint( $item->get_product_id() ) );
			if ( $item->get_variation_id() > 0 ) {
				$candidates[] = absint( $item->get_variation_id() );
			}
			foreach ( $candidates as $product_id ) {
				if ( ! isset( $sampled[ $product_id ][ $customer ] ) ) {
					continue;
				}
				if ( $sampled[ $product_id ][ $customer ] === $order_id ) {
					continue;
				}
				$ensure( $product_id );
				$stats[ $product_id ]['converted_customers'][ $customer ] = true;
				$stats[ $product_id ]['full_orders'][ $order_id ] = true;
			}
		}
	}
	$rows = array();
	foreach ( $stats as $product_id => $data ) {
		$product = wc_get_product( $product_id );
		$sampled_count   = count( $data['sampled_customers'] );
		$converted_count = count( $data['converted_customers'] );
		$rows[] = array(
			'product_id'        => $product_id,
			'product_name'      => $product ? $product->get_name() : sprintf(
			/* translators: %d: product ID */
			__( 'Product #%d', 'tryvertising' ),
			$product_id
		),
			'sample_orders'     => count( $data['sample_orders'] ),
			'sampled_customers' => $sampled_count,
			'converted_customers' => $converted_count,
			'full_orders'       => count( $data['full_orders'] ),
			'conversion_rate'   => $sampled_count > 0 ? ( $converted_count / $sampled_count ) * 100 : 0,
		);
	}
	usort(
		$rows,
		function ( $a, $b ) {
			return $b['sample_orders'] <=> $a['sample_orders'];
		}
	);
	return $rows;
}

/**
 * Render the conversion report page. Read-only: no form, no action,
 * so there is no state change to protect beyond the menu capability,
 * re-checked here.
 */
function tryv_render_report_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to view this page.', 'tryvertising' ) );
	}
	$rows = tryv_compute_conversion_report();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Sample Conversion Report', 'tryvertising' ); ?></h1>
		<p><?php esc_html_e( 'Computed from completed and processing orders. A customer counts as converted when they buy the same product as a full purchase in a later order, after sampling it. Orders without a billing email or user account cannot be linked to a later purchase and are left out of the customer counts.', 'tryvertising' ); ?></p>
		<?php if ( empty( $rows ) ) : ?>
			<p><?php esc_html_e( 'No sample orders found yet.', 'tryvertising' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Product', 'tryvertising' ); ?></th>
						<th><?php esc_html_e( 'Sample orders', 'tryvertising' ); ?></th>
						<th><?php esc_html_e( 'Sampled customers', 'tryvertising' ); ?></th>
						<th><?php esc_html_e( 'Converted customers', 'tryvertising' ); ?></th>
						<th><?php esc_html_e( 'Full orders after sample', 'tryvertising' ); ?></th>
						<th><?php esc_html_e( 'Conversion rate', 'tryvertising' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['product_name'] ); ?> (#<?php echo absint( $row['product_id'] ); ?>)</td>
							<td><?php echo absint( $row['sample_orders'] ); ?></td>
							<td><?php echo absint( $row['sampled_customers'] ); ?></td>
							<td><?php echo absint( $row['converted_customers'] ); ?></td>
							<td><?php echo absint( $row['full_orders'] ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $row['conversion_rate'], 1 ) ); ?>%</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Render the swatch-packs list: products flagged as packs, with their
 * components. Packs are created and edited on the product edit screen;
 * this page is a read-only list with edit links.
 */
function tryv_render_packs_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to view this page.', 'tryvertising' ) );
	}
	$packs = wc_get_products(
		array(
			'limit'      => -1,
			'status'     => 'publish',
			'meta_key'   => '_tryv_is_pack',
			'meta_value' => 'yes',
		)
	);
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Sample Packs', 'tryvertising' ); ?></h1>
		<p><?php esc_html_e( 'A swatch pack is a product flagged as a pack on its edit screen, with component products selected there. Ordering a sample of the pack counts as sampling each component, and sample credit from a pack order is restricted to the component products.', 'tryvertising' ); ?></p>
		<?php if ( empty( $packs ) ) : ?>
			<p><?php esc_html_e( 'No swatch packs defined yet. Edit a product, tick "This product is a swatch pack", and select its components.', 'tryvertising' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Pack', 'tryvertising' ); ?></th>
						<th><?php esc_html_e( 'Components', 'tryvertising' ); ?></th>
						<th><?php esc_html_e( 'Edit', 'tryvertising' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $packs as $pack ) : ?>
						<?php
						$names = array();
						foreach ( tryv_pack_product_ids( $pack ) as $component_id ) {
							$component = wc_get_product( $component_id );
							$names[] = $component ? $component->get_name() . ' (#' . $component_id . ')' : sprintf(
							/* translators: %d: product ID */
							__( 'Product #%d', 'tryvertising' ),
							$component_id
						);
						}
						?>
						<tr>
							<td><?php echo esc_html( $pack->get_name() ); ?> (#<?php echo absint( $pack->get_id() ); ?>)</td>
							<td><?php echo esc_html( implode( ', ', $names ) ); ?></td>
							<td><a href="<?php echo esc_url( get_edit_post_link( $pack->get_id() ) ); ?>"><?php esc_html_e( 'Edit product', 'tryvertising' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}
