<?php
/**
 * Edición en lote y cupones para la tienda y las dos apps.
 * Las aplicaciones solo envían la selección. Los importes y permisos se resuelven aquí.
 *
 * @package DoxPos
 */

defined( 'ABSPATH' ) || exit;

add_action( 'dox_pos_rest_routes', 'dox_pos_tools_routes' );
add_filter( 'dox_pos_cfg', 'dox_pos_tools_config' );

function dox_pos_tools_can_edit() {
	return ! dox_pos_is_counter_only() && dox_pos_actor_can( dox_pos_products_cap() ) && dox_pos_actor_can( 'edit_products' );
}

function dox_pos_tools_can_coupon() {
	return method_exists( 'WC_Coupon', 'get_status' ) && method_exists( 'WC_Coupon', 'set_status' ) &&
		! dox_pos_is_counter_only() && dox_pos_actor_can( dox_pos_products_cap() ) && dox_pos_actor_can( 'manage_woocommerce' ) &&
		dox_pos_actor_can( 'edit_shop_coupons' ) && dox_pos_actor_can( 'edit_others_shop_coupons' ) &&
		dox_pos_actor_can( 'publish_shop_coupons' ) && dox_pos_actor_can( 'edit_published_shop_coupons' );
}

function dox_pos_tools_config( $cfg ) {
	$cfg['bulk_edit']     = dox_pos_tools_can_edit();
	$cfg['coupon_editor'] = dox_pos_tools_can_coupon() && ! empty( $cfg['products'] );
	return $cfg;
}

function dox_pos_tools_error( $text, $status = 400 ) {
	return new WP_Error( 'dox_pos_tools', $text, array( 'status' => $status ) );
}

function dox_pos_tools_conflict() {
	return dox_pos_tools_error( __( 'Something changed in the store. Reload the list and review your changes.', 'dox-pos' ), 409 );
}

function dox_pos_tools_routes( $ns ) {
	$routes = array(
		'bulk'         => array( 'GET', 'dox_pos_bulk_list', 'dox_pos_tools_can_edit' ),
		'bulk/preview' => array( 'POST', 'dox_pos_bulk_preview', 'dox_pos_tools_can_edit' ),
		'bulk/apply'   => array( 'POST', 'dox_pos_bulk_apply', 'dox_pos_tools_can_edit' ),
		'coupons'      => array( 'GET', 'dox_pos_coupon_list', 'dox_pos_tools_can_coupon' ),
		'coupons/save' => array( 'POST', 'dox_pos_coupon_save', 'dox_pos_tools_can_coupon' ),
	);
	foreach ( $routes as $path => list( $method, $handler, $can ) ) {
		register_rest_route(
			$ns,
			'/catalog-tools/' . $path,
			array(
				'methods'             => $method,
				'permission_callback' => static function () use ( $can ) {
					$allowed = dox_pos_rest_permission();
					if ( true !== $allowed ) {
						return $allowed;
					}
					return $can() ? true : dox_pos_tools_error( __( 'You cannot manage these items.', 'dox-pos' ), 403 );
				},
				'callback'            => static function ( $request ) use ( $handler, $method ) {
					$data = 'GET' === $method ? $request->get_query_params() : $request->get_json_params();
					if ( ! is_array( $data ) ) {
						return dox_pos_tools_error( __( 'Check the values and try again.', 'dox-pos' ) );
					}
					$result = dox_pos_rest_out( $handler( $data ) );
					if ( ! is_wp_error( $result ) ) {
						$result->header( 'Cache-Control', 'private, no-store' );
					}
					return $result;
				},
			)
		);
	}
}

function dox_pos_tools_money( $raw, $digits ) {
	if ( ! is_string( $raw ) ) {
		return null;
	}
	$raw = str_replace( ',', '.', trim( $raw ) );
	if ( ! preg_match( '/^[0-9]{1,12}(?:\.[0-9]{1,8})?$/D', $raw ) ) {
		return null;
	}
	$parts = explode( '.', $raw );
	if ( isset( $parts[1] ) && ( strlen( $parts[1] ) > max( 2, $digits ) || strlen( rtrim( $parts[1], '0' ) ) > $digits ) ) {
		return null;
	}
	return wc_format_decimal( $raw, $digits, true );
}

function dox_pos_tools_page( $data ) {
	$page = dox_pos_app_int( $data['page'] ?? 1, 1, 100000 );
	$q    = is_string( $data['q'] ?? null ) ? sanitize_text_field( $data['q'] ) : '';
	return array( $page ?: 1, $q );
}

/** Fila efectiva, sin exponer precios calculados para el comprador ni modificar otras monedas. */
function dox_pos_bulk_item( $id ) {
	$p = wc_get_product( $id );
	if ( ! $p || ! $p->is_type( array( 'simple', 'variation' ) ) || ! in_array( $p->get_status( 'edit' ), array( 'publish', 'private', 'draft' ), true ) ) {
		return null;
	}
	$variation = $p->is_type( 'variation' );
	$parent    = $variation ? wc_get_product( $p->get_parent_id() ) : $p;
	if ( ! $parent || ( $variation && ! $parent->is_type( 'variable' ) ) ||
		! in_array( $parent->get_status( 'edit' ), array( 'publish', 'private', 'draft' ), true ) ||
		! dox_pos_actor_can( 'edit_post', $parent->get_id() ) || ( $variation && ! dox_pos_actor_can( 'edit_post', $id ) ) || (int) dox_pos_lang_main_id( $parent->get_id() ) !== (int) $parent->get_id() ) {
		return null;
	}
	$stock = $p->get_stock_quantity( 'edit' );
	$own   = $p->managing_stock() && null !== $stock && (float) $stock === (float) (int) $stock && (int) $p->get_stock_managed_by_id() === (int) $id &&
		( ! $variation || ( '' === dox_pos_pool_key( $p ) && null === dox_pos_real_info( $p ) ) );
	$from  = $p->get_date_on_sale_from( 'edit' );
	$to    = $p->get_date_on_sale_to( 'edit' );
	$name  = $parent->get_name( 'edit' );
	if ( $variation ) {
		$attrs = wc_get_formatted_variation( $p, true, true, false );
		if ( '' !== $attrs ) {
			$name .= ' · ' . $attrs;
		}
	}
	$row = array(
		'id'        => (int) $id,
		'parent'    => (int) $parent->get_id(),
		'name'      => html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES, 'UTF-8' ),
		'sku'       => (string) $p->get_sku( 'edit' ),
		'price'     => (string) $p->get_regular_price( 'edit' ),
		'sale'      => (string) $p->get_sale_price( 'edit' ),
		'stock'     => $own ? (string) $stock : '',
		'published' => 'publish' === $parent->get_status( 'edit' ) && 'publish' === $p->get_status( 'edit' ),
		'scheduled' => (bool) ( $from || $to ),
	);
	$row['stamp'] = wp_hash( wp_json_encode( array( $row, $parent->get_status( 'edit' ), $p->get_status( 'edit' ), $from ? $from->getTimestamp() : 0, $to ? $to->getTimestamp() : 0, dox_pos_base_currency() ) ) );
	return $row;
}

/** Página plana: una fila por referencia vendible, incluidas las variaciones individuales. */
function dox_pos_bulk_list( $data ) {
	global $wpdb;
	list( $page, $q ) = dox_pos_tools_page( $data );
	$per = 30;
	// No se cargan todos los hijos de un producto grande para dibujar la primera página.
	$sql = "SELECT r.ID FROM {$wpdb->posts} r
		JOIN {$wpdb->posts} p ON p.ID = IF(r.post_type='product_variation',r.post_parent,r.ID)
		WHERE p.post_type='product' AND r.post_type IN ('product','product_variation')
		AND r.post_status IN ('publish','private','draft') AND p.post_status IN ('publish','private','draft')
		AND (r.post_type='product' OR EXISTS (
			SELECT 1 FROM {$wpdb->term_relationships} vr
			JOIN {$wpdb->term_taxonomy} vt ON vr.term_taxonomy_id=vt.term_taxonomy_id
			JOIN {$wpdb->terms} vv ON vt.term_id=vv.term_id
			WHERE vr.object_id=p.ID AND vt.taxonomy='product_type' AND vv.slug='variable'))
		AND (r.post_type='product_variation' OR NOT EXISTS (
			SELECT 1 FROM {$wpdb->term_relationships} tr
			JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id=tt.term_taxonomy_id
			JOIN {$wpdb->terms} t ON tt.term_id=t.term_id
			WHERE tr.object_id=r.ID AND tt.taxonomy='product_type' AND t.slug<>'simple'))" . dox_pos_lang_where( 'p' );
	$args = array();
	if ( '' !== $q ) {
		$like = '%' . $wpdb->esc_like( $q ) . '%';
		$sql .= " AND (p.post_title LIKE %s OR r.post_title LIKE %s OR (r.post_type='product_variation' AND r.post_excerpt LIKE %s) OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id IN (p.ID,r.ID) AND m.meta_key='_sku' AND m.meta_value LIKE %s))";
		$args = array( $like, $like, $like, $like );
	}
	$sql   .= ' ORDER BY p.post_title,p.ID,r.menu_order,r.ID LIMIT %d OFFSET %d';
	$args[] = $per + 1;
	$args[] = ( $page - 1 ) * $per;
	$ids    = $wpdb->get_col( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
	$items  = array_values( array_filter( array_map( 'dox_pos_bulk_item', array_slice( $ids, 0, $per ) ) ) );
	return array( 'items' => $items, 'more' => count( $ids ) > $per, 'currency' => dox_pos_base_currency() );
}

/** Los porcentajes se aplican una sola vez, sobre el precio normal que confirmó el usuario. */
function dox_pos_bulk_values( $row, $mode, $value ) {
	if ( 'stock' === $mode ) {
		if ( '' === $row['stock'] ) {
			return dox_pos_tools_error( __( 'Use the individual editor for shared, split or unmanaged stock.', 'dox-pos' ) );
		}
		$qty = dox_pos_app_int( $value, 0, DOX_POS_APP_MAX_STOCK );
		return null === $qty ? dox_pos_app_bad_value( 'stock' ) : array( 'stock' => $qty, 'stock_was' => (int) $row['stock'] );
	}
	if ( $row['scheduled'] ) {
		return dox_pos_tools_error( __( 'Edit scheduled offers individually.', 'dox-pos' ) );
	}
	if ( 'clear' === $mode ) {
		return array( 'sale_price' => '' );
	}
	$digits  = dox_pos_decimals( dox_pos_base_currency() );
	$percent = in_array( $mode, array( 'raise', 'lower', 'discount' ), true );
	$number  = dox_pos_tools_money( $value, $percent ? 2 : $digits );
	if ( ! in_array( $mode, array( 'price', 'sale', 'raise', 'lower', 'discount' ), true ) || null === $number || (float) $number <= 0 ||
		( $percent && ( 'raise' === $mode ? (float) $number > 1000 : (float) $number >= 100 ) ) ) {
		return dox_pos_tools_error( __( 'Check the amount or percentage. Do not use thousands separators.', 'dox-pos' ) );
	}
	$regular = $row['price'];
	$sale    = $row['sale'];
	$offer   = in_array( $mode, array( 'sale', 'discount' ), true );
	if ( $percent && (float) $regular <= 0 ) {
		return dox_pos_tools_error( __( 'Set a regular price before applying a percentage.', 'dox-pos' ) );
	}
	if ( $percent ) {
		$factor = 'raise' === $mode ? 1 + (float) $number / 100 : 1 - (float) $number / 100;
		$number = wc_format_decimal( round( (float) $regular * $factor, $digits ), $digits, true );
	}
	if ( (float) $number <= 0 || null === dox_pos_app_amount( $number ) ) {
		return dox_pos_app_bad_value( 'price' );
	}
	if ( $offer ) {
		$sale = $number;
	} else {
		$regular = $number;
	}
	if ( '' !== $sale && (float) $sale >= (float) $regular ) {
		return dox_pos_tools_error( __( 'The sale price must be lower than the regular price.', 'dox-pos' ) );
	}
	return array( $offer ? 'sale_price' : 'regular_price' => $number );
}

/** Se valida el lote completo antes de la primera escritura. Nunca se acepta un precio calculado por el cliente. */
function dox_pos_bulk_preview( $data ) {
	$selected = $data['items'] ?? null;
	$mode     = $data['mode'] ?? '';
	$value    = $data['value'] ?? '';
	if ( ! is_array( $selected ) || ! $selected || count( $selected ) > 50 || ! is_string( $mode ) || ! is_string( $value ) ) {
		return dox_pos_tools_error( __( 'Select between 1 and 50 items.', 'dox-pos' ) );
	}
	$changes = array();
	$seen    = array();
	$issues  = array();
	foreach ( $selected as $item ) {
		$id  = dox_pos_app_int( $item['id'] ?? null, 1, PHP_INT_MAX );
		$row = $id ? dox_pos_bulk_item( $id ) : null;
		if ( ! $row || isset( $seen[ $id ] ) || $row['stamp'] !== ( $item['stamp'] ?? null ) ) {
			$error = dox_pos_tools_conflict();
			return $row ? dox_pos_tools_error( $row['name'] . ' (#' . $id . '): ' . $error->get_error_message(), 409 ) : $error;
		}
		$seen[ $id ] = true;
		$update      = dox_pos_bulk_values( $row, $mode, $value );
		if ( is_wp_error( $update ) ) {
			$issues[] = $row['name'] . ' (#' . $id . '): ' . $update->get_error_message();
			continue;
		}
		$key   = array_key_first( $update );
		$field = array( 'regular_price' => 'price', 'sale_price' => 'sale', 'stock' => 'stock' )[ $key ];
		$old   = $row[ $field ];
		$new   = (string) $update[ $key ];
		if ( $old === $new || ( '' !== $old && '' !== $new && (float) $old === (float) $new ) ) {
			continue;
		}
		$changes[] = array(
			'id' => $id, 'parent' => $row['parent'], 'name' => $row['name'], 'sku' => $row['sku'],
			'stamp' => $row['stamp'], 'before' => $old, 'after' => $new, 'regular' => $row['price'], 'published' => $row['published'], 'update' => $update,
		);
	}
	if ( $issues ) {
		return dox_pos_tools_error( implode( "\n", $issues ) );
	}
	if ( ! $changes ) {
		return dox_pos_tools_error( __( 'The selected items already have these values.', 'dox-pos' ) );
	}
	$currency = dox_pos_base_currency();
	return array(
		'changes' => $changes,
		'currency' => $currency,
		'proof' => wp_hash( wp_json_encode( array( dox_pos_actor_id(), $mode, $changes, $currency ) ) ),
	);
}

function dox_pos_bulk_apply( $data ) {
	$plan = dox_pos_bulk_preview( $data );
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	if ( ( $data['proof'] ?? null ) !== $plan['proof'] ) {
		return dox_pos_tools_conflict();
	}
	$grouped = array();
	foreach ( $plan['changes'] as $row ) {
		$grouped[ $row['parent'] ][] = $row;
	}
	$done   = array();
	$failed = array();
	foreach ( $grouped as $parent => $rows ) {
		$fields = array( 'price_currency' => $plan['currency'] );
		foreach ( $rows as $row ) {
			if ( $row['id'] === $parent ) {
				$fields += $row['update'];
			} else {
				$fields['variations'][] = array( 'id' => $row['id'] ) + $row['update'];
			}
		}
		// Reutiliza el guardado individual, incluidas sus reglas, historial, sincronización y candados.
		$check = static function () use ( $rows ) {
			foreach ( $rows as $row ) {
				$fresh = dox_pos_bulk_item( $row['id'] );
				if ( ! $fresh || $row['stamp'] !== $fresh['stamp'] ) {
					return dox_pos_tools_conflict();
				}
			}
			return true;
		};
		try {
			$result = dox_pos_app_edit_product( $parent, $fields, $check );
		} catch ( Throwable $exception ) {
			wc_get_logger()->error( get_class( $exception ) . ' #' . $parent . ' ' . basename( $exception->getFile() ) . ':' . $exception->getLine(), array( 'source' => 'dox-pos-bulk' ) );
			$result = dox_pos_tools_error( __( 'Check this product in WooCommerce before retrying.', 'dox-pos' ) );
		}
		if ( is_wp_error( $result ) ) {
			foreach ( $rows as $row ) {
				$failed[] = $row['name'] . ' (#' . $row['id'] . '): ' . $result->get_error_message();
			}
		} else {
			$done = array_merge( $done, array_column( $rows, 'id' ) );
		}
	}
	return array( 'done' => $done, 'failed' => $failed );
}

/** Solo se exponen campos de uso comercial. Nunca el correo ni los clientes que lo usaron. */
function dox_pos_coupon_item( $coupon ) {
	$expires = $coupon->get_date_expires( 'edit' );
	$used    = (int) $coupon->get_usage_count( 'edit' );
	$limit   = (int) $coupon->get_usage_limit( 'edit' );
	$state   = 'active';
	if ( 'publish' !== $coupon->get_status( 'edit' ) ) {
		$state = 'paused';
	} elseif ( $expires && $expires->getTimestamp() <= time() ) {
		$state = 'expired';
	} elseif ( $limit && $used >= $limit ) {
		$state = 'spent';
	}
	$type = $coupon->get_discount_type( 'edit' );
	$row  = array(
		'id'         => (int) $coupon->get_id(),
		'code'       => (string) $coupon->get_code( 'edit' ),
		'type'       => $type,
		'amount'     => (string) $coupon->get_amount( 'edit' ),
		'minimum'    => (string) $coupon->get_minimum_amount( 'edit' ),
		'limit'      => $limit ? (string) $limit : '',
		'used'       => $used,
		'expires'    => $expires ? wp_date( 'Y-m-d', $expires->getTimestamp() ) : '',
		'individual' => (bool) $coupon->get_individual_use( 'edit' ),
		'active'     => 'publish' === $coupon->get_status( 'edit' ),
		'state'      => $state,
		'editable'   => in_array( $type, array( 'percent', 'fixed_cart', 'fixed_product' ), true ) && ! $coupon->get_free_shipping( 'edit' ),
		'restricted' => (bool) ( $coupon->get_email_restrictions() || $coupon->get_product_ids() || $coupon->get_excluded_product_ids() ||
			$coupon->get_product_categories() || $coupon->get_excluded_product_categories() || $coupon->get_exclude_sale_items() ||
			$coupon->get_limit_usage_to_x_items() || $coupon->get_usage_limit_per_user() || $coupon->get_maximum_amount() ),
	);
	// Las ventas cambian el contador incluso durante la edición. Nunca se escribe desde el formulario.
	$settings = array_diff_key( $row, array( 'used' => true, 'state' => true ) );
	$row['stamp'] = wp_hash( wp_json_encode( array( $settings, $expires ? $expires->getTimestamp() : 0, dox_pos_base_currency() ) ) );
	return $row;
}

function dox_pos_coupon_list( $data ) {
	list( $page, $q ) = dox_pos_tools_page( $data );
	global $wpdb;
	// Buscar el código literal, incluido el guion inicial que WP_Query trata como exclusión.
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type='shop_coupon' AND post_status IN ('publish','draft') AND post_title LIKE %s ORDER BY ID DESC LIMIT 26 OFFSET %d", '%' . $wpdb->esc_like( $q ) . '%', ( $page - 1 ) * 25 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$items = array();
	foreach ( array_slice( $ids, 0, 25 ) as $id ) {
		$id = (int) $id;
		if ( dox_pos_actor_can( 'edit_post', $id ) ) {
			$coupon = new WC_Coupon( (int) $id );
			if ( $id === $coupon->get_id() ) {
				$items[] = dox_pos_coupon_item( $coupon );
			}
		}
	}
	return array( 'items' => $items, 'more' => count( $ids ) > 25, 'enabled' => wc_coupons_enabled(), 'today' => wp_date( 'Y-m-d' ), 'currency' => dox_pos_base_currency() );
}

/** El mismo candado para altas y cambios, incluidas dos peticiones simultáneas del mismo código. */
function dox_pos_coupon_save( $data ) {
	global $wpdb;
	$lock = array( 'dox_pos_coupons_' . md5( DB_NAME . $wpdb->prefix ) );
	if ( ! dox_pos_pool_lock_acquire( $lock, 3 ) ) {
		return dox_pos_tools_error( __( 'Another coupon is being saved. Try again in a moment.', 'dox-pos' ), 423 );
	}
	try {
		return dox_pos_coupon_write( $data );
	} catch ( Throwable $exception ) {
		wc_get_logger()->error( get_class( $exception ) . ' ' . basename( $exception->getFile() ) . ':' . $exception->getLine(), array( 'source' => 'dox-pos-coupons' ) );
		return dox_pos_tools_error( __( 'WooCommerce could not save this coupon. Refresh the list before trying again.', 'dox-pos' ) );
	} finally {
		dox_pos_pool_lock_release( $lock );
	}
}

function dox_pos_coupon_write( $data ) {
	global $wpdb;
	if ( ! wc_coupons_enabled() ) {
		return dox_pos_tools_error( __( 'Enable coupons in WooCommerce settings first.', 'dox-pos' ) );
	}
	$id = dox_pos_app_int( $data['id'] ?? null, 0, PHP_INT_MAX );
	if ( null === $id || ! is_bool( $data['active'] ?? null ) || ! is_bool( $data['individual'] ?? null ) ||
		( $data['currency'] ?? null ) !== dox_pos_base_currency() ) {
		return dox_pos_tools_conflict();
	}
	foreach ( array( 'code', 'type', 'amount', 'limit', 'minimum', 'expires' ) as $key ) {
		if ( ! is_string( $data[ $key ] ?? null ) ) {
			return dox_pos_app_bad_value( $key );
		}
	}
	foreach ( array( 'expires', 'minimum', 'amount', 'limit' ) as $key ) {
		$data[ $key ] = trim( $data[ $key ] );
	}
	$old = array();
	if ( $id ) {
		clean_post_cache( $id );
		if ( 'shop_coupon' !== get_post_type( $id ) || ! in_array( get_post_status( $id ), array( 'publish', 'draft' ), true ) || ! dox_pos_actor_can( 'edit_post', $id ) ) {
			return dox_pos_tools_conflict();
		}
		$coupon = new WC_Coupon( $id );
		$old    = dox_pos_coupon_item( $coupon );
		if ( $old['id'] !== $id || ! $old['editable'] || $old['stamp'] !== ( $data['stamp'] ?? null ) || $data['code'] !== $old['code'] ) {
			return dox_pos_tools_conflict();
		}
	} else {
		$coupon = new WC_Coupon();
		$data['code'] = trim( $data['code'] );
		if ( ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $data['code'] ) ) {
			return dox_pos_tools_error( __( 'Use 1 to 64 letters, digits, hyphens or underscores for the coupon code.', 'dox-pos' ) );
		}
		$coupon->set_code( wc_format_coupon_code( $data['code'] ) );
	}
	// WooCommerce solo busca los publicados. Reservamos también los borradores para poder reactivarlos.
	$duplicate = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type='shop_coupon' AND post_status NOT IN ('trash','auto-draft') AND LOWER(post_title)=LOWER(%s) AND ID<>%d LIMIT 1", $coupon->get_code( 'edit' ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $duplicate && ( ! $id || $data['active'] ) ) {
		return dox_pos_tools_error( __( 'This coupon code already exists.', 'dox-pos' ), 409 );
	}
	$type   = $data['type'];
	$digits = dox_pos_decimals( dox_pos_base_currency() );
	$changed = static function ( $key ) use ( $old, $data ) {
		return ! isset( $old[ $key ] ) || $data[ $key ] !== $old[ $key ];
	};
	$amount_changed = $changed( 'amount' ) || $changed( 'type' ) || ( $data['active'] && empty( $old['active'] ) );
	$amount = $amount_changed ? dox_pos_tools_money( $data['amount'], 'percent' === $type ? 2 : $digits ) : $old['amount'];
	$minimum = $changed( 'minimum' ) ? ( '' === $data['minimum'] ? '' : dox_pos_tools_money( $data['minimum'], $digits ) ) : $old['minimum'];
	$limit = $changed( 'limit' ) ? ( '' === $data['limit'] ? 0 : dox_pos_app_int( $data['limit'], 1, 999999999 ) ) : (int) $old['limit'];
	if ( ! in_array( $type, array( 'percent', 'fixed_cart', 'fixed_product' ), true ) ||
		( $amount_changed && ( (float) $amount <= 0 || ( 'percent' === $type && (float) $amount > 100 ) ) ) ||
		null === $minimum || null === $limit ||
		( $changed( 'minimum' ) && $coupon->get_maximum_amount() && (float) $minimum > (float) $coupon->get_maximum_amount() ) ) {
		return dox_pos_tools_error( __( 'Check the discount, minimum spend and usage limit.', 'dox-pos' ) );
	}
	$expires = $data['expires'];
	if ( '' !== $expires ) {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $expires, wp_timezone() );
		$effective = ! $changed( 'expires' ) ? $coupon->get_date_expires( 'edit' ) : $date;
		if ( ! $date || ! $effective || $date->format( 'Y-m-d' ) !== $expires || ( $data['active'] && $effective->getTimestamp() <= time() && ( empty( $old['active'] ) || $changed( 'expires' ) ) ) ) {
			return dox_pos_tools_error( __( 'Choose a valid future expiry date.', 'dox-pos' ) );
		}
	}
	if ( ! $id || $old['expires'] !== $expires ) {
		$coupon->set_date_expires( '' === $expires ? null : $date->getTimestamp() );
	}
	if ( $changed( 'type' ) ) {
		$coupon->set_discount_type( $type );
	}
	if ( $changed( 'amount' ) ) {
		$coupon->set_amount( $amount );
	}
	if ( $changed( 'minimum' ) ) {
		$coupon->set_minimum_amount( $minimum );
	}
	if ( $changed( 'limit' ) ) {
		$coupon->set_usage_limit( $limit );
	}
	if ( $changed( 'individual' ) ) {
		$coupon->set_individual_use( $data['individual'] );
	}
	$coupon->set_status( $data['active'] ? 'publish' : 'draft' );
	if ( ! $coupon->save() ) {
		return dox_pos_tools_conflict();
	}
	clean_post_cache( $coupon->get_id() );
	return dox_pos_coupon_item( new WC_Coupon( (int) $coupon->get_id() ) );
}
