<?php
/**
 * New drafts: from the "Add order" form, duplicate, same customer, same products. Order currency.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_amowc_new_order', 'amowc_handle_new_order_form' );
add_filter( 'woocommerce_order_actions', 'amowc_order_actions', 10, 2 );
add_action( 'woocommerce_order_action_amowc_duplicate', 'amowc_action_duplicate' );
add_action( 'woocommerce_order_action_amowc_same_customer', 'amowc_action_same_customer' );
add_action( 'woocommerce_order_action_amowc_same_products', 'amowc_action_same_products' );
add_filter( 'redirect_post_location', 'amowc_redirect_to_new_draft' );
add_filter( 'woocommerce_redirect_order_location', 'amowc_redirect_to_new_draft' );
add_action( 'woocommerce_admin_order_data_after_order_details', 'amowc_currency_field' );
add_action( 'admin_post_amowc_duplicate', 'amowc_handle_duplicate_link' );
add_filter( 'woocommerce_admin_order_actions', 'amowc_list_duplicate_button', 10, 2 );
add_filter( 'woocommerce_admin_order_preview_actions', 'amowc_list_duplicate_button', 10, 2 );
add_filter( 'default_hidden_columns', 'amowc_show_actions_column', 20, 2 );

/**
 * Creates a new order. By default a draft, the same kind WooCommerce makes when you click
 * "Add order": it shows the "Create" button and is removed after a few days if never created.
 *
 * @param array $args {
 *     @type string        $customer    Customer to assign: a user ID, or "o:ID" for a guest from that order.
 *     @type string        $currency    Order currency.
 *     @type WC_Order|null $source      Order to copy from.
 *     @type string        $copy        What to copy from $source: all, customer, products.
 *     @type string        $status      auto-draft, or a real status like pending so it shows in the list.
 *     @type string        $mode        The "Add order" tab it came from (new, customer, repeat), empty otherwise.
 * }
 * @return WC_Order
 */
function amowc_create_draft( $args ) {
	$args = wp_parse_args(
		$args,
		array(
			'customer' => '',
			'currency' => '',
			'source'   => null,
			'copy'     => '',
			'status'   => 'auto-draft',
			'mode'     => '',
		)
	);

	// Saved bare first, exactly like WooCommerce does, then loaded so every change below is stored.
	$draft = new WC_Order();
	$draft->set_object_read( false );
	$draft->set_status( 'auto-draft' );
	$draft->set_created_via( 'admin' );
	$draft->save();

	$order = wc_get_order( $draft->get_id() );
	$order->set_currency( $args['currency'] ? $args['currency'] : get_woocommerce_currency() );
	$order->set_prices_include_tax( wc_prices_include_tax() );

	$source = $args['source'] instanceof WC_Order ? $args['source'] : null;

	if ( $source && in_array( $args['copy'], array( 'all', 'customer' ), true ) ) {
		$order->set_customer_id( $source->get_customer_id() );
		$order->set_address( $source->get_address( 'billing' ), 'billing' );
		$order->set_address( $source->get_address( 'shipping' ), 'shipping' );
		$order->set_currency( $source->get_currency() );

		// Fields picked in the settings, like a VAT number, belong to the customer.
		if ( 'customer' === $args['copy'] ) {
			foreach ( (array) amowc_get_option( 'copy_fields' ) as $key ) {
				if ( $source->meta_exists( $key ) ) {
					$order->update_meta_data( $key, $source->get_meta( $key ) );
				}
			}
		}
	} elseif ( '' !== (string) $args['customer'] ) {
		amowc_apply_picked_customer( $order, (string) $args['customer'] );
	}

	// What belongs to the original's payment and processing is never copied: payment method,
	// transaction ID, paid and completed dates, invoices, stock changes, order notes.
	if ( $source && 'all' === $args['copy'] ) {
		$order->set_prices_include_tax( $source->get_prices_include_tax() );
		$order->set_customer_note( $source->get_customer_note() );

		foreach ( $source->get_meta_data() as $meta ) {
			if ( amowc_copy_meta( $meta->key, $source ) ) {
				$order->add_meta_data( $meta->key, $meta->value );
			}
		}
	}

	$order->save();

	if ( $source && in_array( $args['copy'], array( 'all', 'products' ), true ) ) {
		$fresh = 'products' === $args['copy'];
		amowc_copy_items( $source, $order, $fresh );

		if ( $fresh ) {
			$order->calculate_totals();
		} else {
			// Keep every tax amount as it was, even ones edited by hand.
			$order->update_taxes();
			$order->calculate_totals( false );
		}

		/* translators: %s: order number */
		$order->add_order_note( sprintf( __( 'Created from order #%s.', 'business-bloomer-advanced-manual-orders' ), $source->get_order_number() ) );
	}

	if ( 'auto-draft' !== $args['status'] ) {
		// A copy isn't a new sale: no "new order" or "order received" emails.
		foreach ( WC()->mailer()->get_emails() as $email ) {
			add_filter( 'woocommerce_email_enabled_' . $email->id, '__return_false' );
		}

		$order->set_status( $args['status'] );
		$order->save();

		foreach ( WC()->mailer()->get_emails() as $email ) {
			remove_filter( 'woocommerce_email_enabled_' . $email->id, '__return_false' );
		}
	}

	do_action( 'amowc_draft_created', $order, $args );

	return $order;
}

/**
 * Whether a custom field of an order or line item goes to the copy. Visible fields, like
 * variation attributes or product options, are copied. Hidden ones (starting with _) hold
 * what was added while the original was paid and processed, like invoice numbers,
 * license keys, tracking numbers and stock changes, so they stay with the original,
 * unless they are picked in the "Also copy these fields" setting.
 *
 * @param string                 $key    Meta key.
 * @param WC_Order|WC_Order_Item $owner  Order or line item it belongs to.
 * @return bool
 */
function amowc_copy_meta( $key, $owner ) {
	$copy = '_' !== substr( $key, 0, 1 ) || ( $owner instanceof WC_Order && in_array( $key, (array) amowc_get_option( 'copy_fields' ), true ) );

	return (bool) apply_filters( 'amowc_copy_meta', $copy, $key, $owner );
}

/**
 * Copies line items from one order to another.
 *
 * @param WC_Order $from  Source order.
 * @param WC_Order $to    Target order.
 * @param bool     $fresh True: products only, at today's prices. False: every line as it was.
 */
function amowc_copy_items( $from, $to, $fresh ) {
	// Tax lines are rebuilt from the copied items.
	$types = $fresh ? array( 'line_item' ) : array( 'line_item', 'fee', 'shipping', 'coupon' );

	foreach ( $from->get_items( $types ) as $item ) {
		$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;

		if ( $fresh && ! $product ) {
			continue;
		}

		$class = get_class( $item );
		$new   = new $class();
		$data  = $item->get_data();
		unset( $data['id'], $data['order_id'], $data['meta_data'] );
		$new->set_props( $data );

		foreach ( $item->get_meta_data() as $meta ) {
			if ( amowc_copy_meta( $meta->key, $item ) ) {
				$new->add_meta_data( $meta->key, $meta->value );
			}
		}

		if ( $fresh ) {
			$total = wc_get_price_excluding_tax(
				$product,
				array(
					'qty'   => $item->get_quantity(),
					'order' => $to,
				)
			);
			$new->set_subtotal( $total );
			$new->set_total( $total );
			$new->set_taxes( false );
		}

		$to->add_item( $new );

		if ( $fresh && $new instanceof WC_Order_Item_Product && amowc_same_price_fix_active() ) {
			amowc_same_price_item( $new, amowc_tax_location( $to ) );
		}
	}

	$to->save();
}

/**
 * Handles the "Add order" form.
 */
function amowc_handle_new_order_form() {
	check_admin_referer( 'amowc_new_order' );

	if ( ! current_user_can( 'edit_shop_orders' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to create orders.', 'business-bloomer-advanced-manual-orders' ) );
	}

	$mode     = amowc_new_order_mode();
	$currency = isset( $_POST['amowc_new_currency'] ) ? sanitize_text_field( wp_unslash( $_POST['amowc_new_currency'] ) ) : '';
	$source   = 'repeat' === $mode && ! empty( $_POST['amowc_copy_from'] ) ? wc_get_order( absint( $_POST['amowc_copy_from'] ) ) : null;
	$source   = $source && 'shop_order' === $source->get_type() ? $source : null;
	$copy     = isset( $_POST['amowc_copy'] ) && 'all' === sanitize_key( $_POST['amowc_copy'] ) ? 'all' : 'products';

	// Each tab sends only its own choices: a customer picked in another tab is ignored.
	$customer = '';
	if ( 'customer' === $mode && isset( $_POST['amowc_customer'] ) ) {
		$customer = sanitize_text_field( wp_unslash( $_POST['amowc_customer'] ) );
	} elseif ( 'repeat' === $mode && 'products' === $copy && isset( $_POST['amowc_repeat_customer'] ) ) {
		$customer = sanitize_text_field( wp_unslash( $_POST['amowc_repeat_customer'] ) );
	}

	$order = amowc_create_draft(
		array(
			'customer' => $customer,
			'currency' => array_key_exists( $currency, amowc_currencies() ) ? $currency : '',
			'source'   => $source,
			'copy'     => $copy,
			'mode'     => $mode,
		)
	);

	wp_safe_redirect( $order->get_edit_order_url() );
	exit;
}

/**
 * The tab the "Add order" form was sent from: new, customer or repeat.
 *
 * @return string
 */
function amowc_new_order_mode() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read by the form handlers, which check the nonce first.
	$mode = isset( $_POST['amowc_mode'] ) ? sanitize_key( wp_unslash( $_POST['amowc_mode'] ) ) : 'new';
	return in_array( $mode, array( 'new', 'customer', 'repeat' ), true ) ? $mode : 'new';
}

/**
 * Adds the new-draft actions to the order actions box.
 *
 * @param array    $actions Order actions.
 * @param WC_Order $order   Order being edited.
 * @return array
 */
function amowc_order_actions( $actions, $order = null ) {
	if ( $order && $order->get_id() && 'auto-draft' !== $order->get_status() ) {
		$actions['amowc_duplicate']     = __( 'Duplicate order', 'business-bloomer-advanced-manual-orders' );
		$actions['amowc_same_customer'] = __( 'New order for this customer', 'business-bloomer-advanced-manual-orders' );
		$actions['amowc_same_products'] = __( 'New order with these products', 'business-bloomer-advanced-manual-orders' );
	}
	return $actions;
}

/**
 * Remembers the draft to open after the order is saved.
 *
 * @param WC_Order|null $order Draft, or null to read it.
 * @return WC_Order|null
 */
function amowc_new_draft( $order = null ) {
	static $draft = null;
	if ( $order ) {
		$draft = $order;
	}
	return $draft;
}

/**
 * "Duplicate order" action.
 *
 * @param WC_Order $order Order.
 */
function amowc_action_duplicate( $order ) {
	amowc_new_draft(
		amowc_create_draft(
			array(
				'source' => $order,
				'copy'   => 'all',
				'status' => amowc_duplicate_status(),
			)
		)
	);
}

/**
 * "New order for this customer" action.
 *
 * @param WC_Order $order Order.
 */
function amowc_action_same_customer( $order ) {
	amowc_new_draft(
		amowc_create_draft(
			array(
				'source' => $order,
				'copy'   => 'customer',
				'status' => 'pending',
			)
		)
	);
}

/**
 * "New order with these products" action.
 *
 * @param WC_Order $order Order.
 */
function amowc_action_same_products( $order ) {
	amowc_new_draft(
		amowc_create_draft(
			array(
				'source' => $order,
				'copy'   => 'products',
				'status' => 'pending',
			)
		)
	);
}

/**
 * Opens the new draft after one of the actions above.
 *
 * @param string $location Redirect URL.
 * @return string
 */
function amowc_redirect_to_new_draft( $location ) {
	$draft = amowc_new_draft();
	return $draft ? $draft->get_edit_order_url() : $location;
}

/**
 * Currency picker in the order data box, while the order is unpaid and editable.
 *
 * @param WC_Order $order Order.
 */
function amowc_currency_field( $order ) {
	if ( ! $order->is_editable() || $order->get_date_paid() ) {
		return;
	}

	?>
	<div class="form-field form-field-wide amowc-currency-wrap">
		<?php amowc_currency_selector( 'amowc_currency', $order->get_currency() ); ?>
	</div>
	<?php
}

/**
 * Currency dropdown, or the link that turns it on. A second link turns it off.
 *
 * @param string $id       Field ID and name.
 * @param string $selected Selected currency.
 */
function amowc_currency_selector( $id, $selected ) {
	$on        = amowc_enabled( 'currency' );
	$can_reset = current_user_can( 'manage_woocommerce' );

	if ( ! $on && ! $can_reset ) {
		return;
	}
	?>
	<p class="amowc-currency amowc-advanced" <?php echo $on ? '' : 'hidden'; ?>>
		<label for="<?php echo esc_attr( $id ); ?>">
			<?php esc_html_e( 'Currency', 'business-bloomer-advanced-manual-orders' ); ?>
			<?php amowc_help_tip( __( 'The currency of this order. Your store currencies come first. Prices you type are not converted.', 'business-bloomer-advanced-manual-orders' ) ); ?>
			<?php if ( $can_reset ) : ?>
				<a href="#" class="amowc-currency-toggle" data-on="0"><?php esc_html_e( 'Remove currency selector', 'business-bloomer-advanced-manual-orders' ); ?></a>
			<?php endif; ?>
		</label>
		<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $id ); ?>" class="wc-enhanced-select" style="width:100%">
			<?php amowc_currency_options( $selected ); ?>
		</select>
	</p>
	<?php if ( $can_reset ) : ?>
		<p class="amowc-currency-off" <?php echo $on ? 'hidden' : ''; ?>>
			<a href="#" class="amowc-currency-toggle amowc-link" data-on="1"><?php esc_html_e( 'Enable currency selector', 'business-bloomer-advanced-manual-orders' ); ?></a>
			<?php amowc_help_tip( __( 'Adds a currency dropdown to new and unpaid orders, so you can take an order in another currency. You can remove it again at any time.', 'business-bloomer-advanced-manual-orders' ) ); ?>
		</p>
	<?php endif; ?>
	<?php
}

/**
 * Info icon with a tooltip, in the plugin's color.
 *
 * @param string $tip Tooltip text.
 */
function amowc_help_tip( $tip ) {
	printf( '<span class="amowc-help-tip" tabindex="0" data-tip="%1$s" aria-label="%1$s"></span>', esc_attr( $tip ) );
}

/**
 * Turns the currency selector on or off from the order screen.
 *
 * @param WP_REST_Request $request Request.
 * @return array
 */
function amowc_rest_toggle_currency( $request ) {
	update_option( 'amowc_currency', $request['enabled'] ? 'yes' : 'no' );
	return array( 'enabled' => (bool) $request['enabled'] );
}

/**
 * Saves the currency as soon as it changes, so items added next use it.
 *
 * @param WP_REST_Request $request Request.
 * @return array|WP_Error
 */
function amowc_rest_set_currency( $request ) {
	$order = amowc_rest_order( $request );

	if ( is_wp_error( $order ) ) {
		return $order;
	}

	$currency = $request['currency'];

	if ( $order->get_date_paid() || ! array_key_exists( $currency, amowc_currencies() ) ) {
		return new WP_Error( 'amowc_currency', __( 'The currency of this order can not be changed.', 'business-bloomer-advanced-manual-orders' ), array( 'status' => 400 ) );
	}

	$old = $order->get_currency();

	if ( $old !== $currency ) {
		$order->set_currency( $currency );
		$order->save();

		if ( 'auto-draft' !== $order->get_status() ) {
			/* translators: 1: old currency code, 2: new currency code */
			$order->add_order_note( sprintf( __( 'Currency changed from %1$s to %2$s. Item prices were not converted.', 'business-bloomer-advanced-manual-orders' ), $old, $currency ) );
		}
	}

	return array( 'currency' => $currency );
}

/**
 * Orders for the "Start from a past order" picker. Empty search: the latest 10.
 *
 * @param WP_REST_Request $request Request.
 * @return array
 */
function amowc_rest_search_orders( $request ) {
	$term = $request['term'];

	if ( '' === $term ) {
		$orders = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'status'  => array_keys( wc_get_order_statuses() ),
				'limit'   => 10,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);
	} else {
		// Name, email, address, product names, and the order number itself.
		$ids    = array_map( 'absint', wc_order_search( $term ) );
		$number = ltrim( $term, '#' );
		if ( ctype_digit( $number ) ) {
			$ids[] = absint( $number );
		}
		$ids = array_unique( $ids );
		rsort( $ids );

		$orders = array();
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order && 'shop_order' === $order->get_type() && ! $order->has_status( array( 'auto-draft', 'checkout-draft', 'trash' ) ) ) {
				$orders[] = $order;
			}
			if ( count( $orders ) >= 20 ) {
				break;
			}
		}
	}

	$results = array();
	foreach ( $orders as $order ) {
		$name = trim( $order->get_formatted_billing_full_name() );
		if ( ! $name ) {
			$name = $order->get_billing_email() ? $order->get_billing_email() : __( 'Guest', 'business-bloomer-advanced-manual-orders' );
		}
		$count = $order->get_item_count();

		$results[] = array(
			'id'   => $order->get_id(),
			'text' => implode(
				' · ',
				array(
					'#' . $order->get_order_number(),
					$name,
					/* translators: %d: number of items */
					sprintf( _n( '%d item', '%d items', $count, 'business-bloomer-advanced-manual-orders' ), $count ),
					html_entity_decode( wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ),
					$order->get_date_created() ? wc_format_datetime( $order->get_date_created() ) : '',
				)
			),
		);

		/**
		 * One past order in the "Repeat an order" search results.
		 *
		 * @since 1.1.0
		 * @param array    $result id and text, for the dropdown.
		 * @param WC_Order $order  The order.
		 */
		$results[ count( $results ) - 1 ] = (array) apply_filters( 'amowc_order_search_result', end( $results ), $order );
	}

	return array( 'results' => $results );
}

/**
 * Duplicate button in the orders list and in the order preview.
 *
 * @param array    $actions Action buttons.
 * @param WC_Order $order   Order.
 * @return array
 */
function amowc_list_duplicate_button( $actions, $order ) {
	if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() && current_user_can( 'edit_shop_orders' ) ) {
		$actions['amowc_duplicate'] = array(
			'url'    => wp_nonce_url( admin_url( 'admin-post.php?action=amowc_duplicate&order_id=' . $order->get_id() ), 'amowc_duplicate_' . $order->get_id() ),
			'name'   => __( 'Duplicate', 'business-bloomer-advanced-manual-orders' ),
			'title'  => sprintf(
				/* translators: %s: order status, e.g. Pending payment */
				__( 'Duplicate this order: a new "%s" order with the same customer, items, shipping and coupons. Payment details and invoices are not copied, and no emails are sent.', 'business-bloomer-advanced-manual-orders' ),
				wc_get_order_status_name( amowc_duplicate_status() )
			),
			'action' => 'amowc-duplicate',
		);
	}
	return $actions;
}

/**
 * Duplicate button clicked in the orders list or the preview.
 */
function amowc_handle_duplicate_link() {
	$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;

	check_admin_referer( 'amowc_duplicate_' . $order_id );

	$order = wc_get_order( $order_id );

	if ( ! $order || 'shop_order' !== $order->get_type() || ! current_user_can( 'edit_shop_orders' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to create orders.', 'business-bloomer-advanced-manual-orders' ) );
	}

	$copy = amowc_create_draft(
		array(
			'source' => $order,
			'copy'   => 'all',
			'status' => amowc_duplicate_status(),
		)
	);

	wp_safe_redirect( $copy->get_edit_order_url() );
	exit;
}

/**
 * Shows the Actions column of the orders list by default, where the Duplicate button is.
 * Screen Options can still hide it.
 *
 * @param string[]  $hidden Hidden columns.
 * @param WP_Screen $screen Screen.
 * @return string[]
 */
function amowc_show_actions_column( $hidden, $screen ) {
	if ( isset( $screen->id ) && in_array( $screen->id, array( 'edit-shop_order', wc_get_page_screen_id( 'shop-order' ) ), true ) ) {
		$hidden = array_values( array_diff( $hidden, array( 'wc_actions' ) ) );
	}
	return $hidden;
}
