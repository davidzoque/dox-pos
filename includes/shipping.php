<?php
/**
 * El costo de envío lo dicen las reglas de la tienda (zonas de envío de WooCommerce),
 * igual que en el checkout. Aquí se arma un "paquete" con el destino y los productos
 * y se le pregunta a cada método de la zona.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Las opciones de envío para un destino.
 *
 * @param string $state   Departamento (código ISO, p. ej. CO-ATL).
 * @param string $city    Ciudad, tal como la escribió.
 * @param string $address Dirección.
 * @param array  $lines   [ [ 'id' => id de variación o producto, 'qty' => n ], ... ].
 * @param string $postcode Código postal, en los países que lo usan (las zonas pueden ir por él).
 * @return array [ [ 'id', 'method_id', 'instance_id', 'label', 'cost' ], ... ]
 */
function dox_pos_shipping_rates( $state, $city, $address, $lines, $postcode = '', $free = array() ) {
	$contents  = array();
	$cost      = 0.0;
	$base_cost = 0.0;
	foreach ( (array) $lines as $l ) {
		if ( ! is_array( $l ) ) {
			continue;
		}
		$p = wc_get_product( (int) ( $l['id'] ?? 0 ) );
		if ( ! $p || ! $p->needs_shipping() || dox_pos_product_hidden( $p ) ) { // Con una tarifa por porcentaje, el envío diría el precio.
			continue;
		}
		$qty        = max( 1, (int) ( $l['qty'] ?? 1 ) );
		$line_total = dox_pos_product_price( $p ) * $qty;
		// WooCommerce evalúa [cost] y [fee] de los métodos de envío en la moneda base de la tienda; con multimoneda (Pro) convertimos el paquete a base.
		$line_base  = (float) apply_filters( 'dox_pos_price_to_base', $line_total );
		$contents[] = array(
			'product_id'        => $p->is_type( 'variation' ) ? $p->get_parent_id() : $p->get_id(),
			'variation_id'      => $p->is_type( 'variation' ) ? $p->get_id() : 0,
			'quantity'          => $qty,
			'data'              => $p,
			'line_total'        => $line_base,
			'line_subtotal'     => $line_base,
			'line_tax'          => 0,
			'line_subtotal_tax' => 0,
		);
		$cost      += $line_total;
		$base_cost += $line_base;
	}
	// Líneas a mano (sin producto en catálogo): cotizan envío igual con un objeto temporal en memoria (sin guardar en BD).
	foreach ( (array) $free as $f ) {
		if ( ! is_array( $f ) ) {
			continue;
		}
		$fprice = dox_pos_parse_money( $f['price'] ?? '' );
		$fqty   = max( 1, (int) ( $f['qty'] ?? 1 ) );
		if ( null === $fprice || $fprice <= 0 ) {
			continue;
		}
		$fbase = (float) apply_filters( 'dox_pos_price_to_base', (float) $fprice );
		$tmp   = new WC_Product_Simple();
		$tmp->set_name( sanitize_text_field( (string) ( $f['name'] ?? '' ) ) );
		$tmp->set_price( (string) $fbase );
		$tmp->set_regular_price( (string) $fbase );
		$tmp->set_virtual( false );
		$line_total = (float) $fprice * $fqty;
		$line_base  = $fbase * $fqty;
		$contents[] = array(
			'product_id'        => 0,
			'variation_id'      => 0,
			'quantity'          => $fqty,
			'data'              => $tmp,
			'line_total'        => $line_base,
			'line_subtotal'     => $line_base,
			'line_tax'          => 0,
			'line_subtotal_tax' => 0,
		);
		$cost      += $line_total;
		$base_cost += $line_base;
	}
	if ( ! $contents ) {
		return array();
	}
	$package = array(
		'contents'        => $contents,
		'contents_cost'   => $base_cost,
		'applied_coupons' => array(),
		'user'            => array( 'ID' => dox_pos_actor_id() ),
		'destination'     => array(
			'country'   => dox_pos_country(),
			'state'     => $state,
			'postcode'  => wc_format_postcode( (string) $postcode, dox_pos_country() ),
			'city'      => $city,
			'address'   => $address,
			'address_1' => $address,
			'address_2' => '',
		),
		'cart_subtotal'   => $base_cost,
	);

	$zone  = WC_Shipping_Zones::get_zone_matching_package( $package );
	$rates = array();
	foreach ( $zone->get_shipping_methods( true ) as $method ) {
		if ( 'free_shipping' === $method->id ) {
			// El envío gratis mira el carrito, y aquí no hay carrito: se evalúa a mano.
			if ( ! dox_pos_free_shipping_applies( $method, $cost ) ) {
				continue;
			}
		} elseif ( ! $method->is_available( $package ) ) {
			continue;
		}
		$method->rates = array();
		// Lo que un método escriba mientras calcula no puede colarse en la respuesta: con WP_DEBUG, WooCommerce
		// imprime "Error found in..." cuando no sabe evaluar un costo (los de "[qty] > 2 ? ..."), y eso rompía el JSON.
		ob_start();
		try {
			$method->calculate_shipping( $package );
		} finally {
			ob_end_clean(); // También si el método de otro plugin lanza una excepción: el búfer no se queda abierto.
		}
		$qty = dox_pos_package_qty( $package );
		$idx = 0;
		foreach ( $method->rates as $rate ) {
			// Se respeta el id de cada tarifa (USPS/UPS/FedEx devuelven varias opciones bajo la misma instancia); si dos instancias chocan, se distingue con la instancia.
			$key = (string) $rate->get_id();
			if ( '' === $key ) {
				$key = $method->id . ':' . (int) $method->get_instance_id();
			}
			if ( isset( $rates[ $key ] ) ) {
				$alt = $key . ':' . (int) $method->get_instance_id();
				$key = isset( $rates[ $alt ] ) ? $alt . ':' . ( ++$idx ) : $alt;
			}
			if ( (float) $rate->get_cost() <= 0 && false !== strpos( (string) $method->get_option( 'cost' ), '?' ) ) {
				// Costos escritos como "[qty] > 2 ? 24000 : 12000": WooCommerce no sabe evaluarlos y da 0.
				$manual = dox_pos_eval_ternary( (string) $method->get_option( 'cost' ), $qty, $base_cost );
				if ( null !== $manual ) {
					$rate->set_cost( $manual );
				}
			}
			$rates[ $key ] = $rate;
		}
	}
	// Por aquí pasan los ajustes del tema (por ejemplo, el envío gratis hasta 2 prendas).
	$rates = apply_filters( 'woocommerce_package_rates', $rates, $package );

	$out      = array();
	$add_stax = wc_tax_enabled() && wc_prices_include_tax();
	// En tiendas con IVA incluido, calculamos el impuesto del envío con el destino real del paquete (incluyendo fórmulas ternarias).
	$pkg_s_rates = array();
	if ( $add_stax ) {
		$scls = (string) get_option( 'woocommerce_shipping_tax_class', '' );
		if ( 'inherit' === $scls ) {
			$item_classes = array();
			foreach ( $contents as $ci ) {
				$prod = $ci['data'] ?? null;
				if ( $prod instanceof WC_Product && $prod->is_taxable() ) {
					$item_classes[] = (string) $prod->get_tax_class();
				}
			}
			$found = array_values( array_intersect( array_merge( array( '' ), WC_Tax::get_tax_class_slugs() ), $item_classes ) );
			$scls  = $found ? (string) $found[0] : false;
		}
		if ( false !== $scls ) {
			$tax_base = (string) get_option( 'woocommerce_tax_based_on', 'shipping' );
			if ( 'base' === $tax_base ) {
				$base_loc    = wc_get_base_location();
				$tax_country = (string) ( $base_loc['country'] ?? '' );
				$tax_state   = (string) ( $base_loc['state'] ?? '' );
				$tax_city    = (string) get_option( 'woocommerce_store_city', '' );
				$tax_post    = (string) get_option( 'woocommerce_store_postcode', '' );
			} else {
				$dest        = $package['destination'];
				$tax_country = (string) ( $dest['country'] ?? '' );
				$tax_state   = (string) ( $dest['state'] ?? '' );
				$tax_city    = (string) ( $dest['city'] ?? '' );
				$tax_post    = (string) ( $dest['postcode'] ?? '' );
			}
			$pkg_s_rates = WC_Tax::find_shipping_rates(
				array(
					'country'   => $tax_country,
					'state'     => $tax_state,
					'city'      => $tax_city,
					'postcode'  => $tax_post,
					'tax_class' => $scls,
				)
			);
		}
	}
	foreach ( $rates as $key => $rate ) {
		$rcost = (float) $rate->get_cost();
		if ( $add_stax && $rcost > 0 ) {
			$inst = (int) $rate->get_instance_id();
			$sm   = $inst > 0 ? WC_Shipping_Zones::get_shipping_method( $inst ) : null;
			$txbl = ! ( $sm instanceof WC_Shipping_Method && 'none' === $sm->tax_status );
			$stax = ( $txbl && $pkg_s_rates ) ? array_sum( WC_Tax::calc_shipping_tax( $rcost, $pkg_s_rates ) ) : 0.0;
			$rcost += $stax;
		}
		$out[] = array(
			'id'          => $key,
			'method_id'   => $rate->get_method_id(),
			'instance_id' => (int) $rate->get_instance_id(),
			'label'       => $rate->get_label(),
			'cost'        => $rcost,
		);
	}
	// Un añadido puede cambiar las tarifas (el Pro: pasar el costo a la moneda de la zona de la caja).
	return apply_filters( 'dox_pos_shipping_rates', $out, $package );
}

/**
 * Unidades que se envían en el paquete.
 */
function dox_pos_package_qty( $package ) {
	$qty = 0;
	foreach ( $package['contents'] as $item ) {
		$qty += (int) $item['quantity'];
	}
	return $qty;
}

/**
 * Evalúa un costo del tipo "[qty] > 2 ? 24000 : 12000" (o con [cost]). Solo esa forma;
 * cualquier otra cosa devuelve null y se deja lo que calculó el método.
 *
 * @param string $expr Lo que hay en el ajuste "Costo".
 * @param int    $qty  Unidades.
 * @param float  $cost Subtotal.
 * @return float|null
 */
function dox_pos_eval_ternary( $expr, $qty, $cost ) {
	$e = html_entity_decode( $expr, ENT_QUOTES, 'UTF-8' );
	$e = str_replace( array( '[qty]', '[cost]' ), array( $qty, $cost ), $e );
	$e = preg_replace( '/\s+/', '', $e );
	if ( ! preg_match( '/^(\d+(?:\.\d+)?)(>=|<=|==|>|<)(\d+(?:\.\d+)?)\?(\d+(?:\.\d+)?):(\d+(?:\.\d+)?)$/', $e, $m ) ) {
		return null;
	}
	$a = (float) $m[1];
	$b = (float) $m[3];
	switch ( $m[2] ) {
		case '>':
			$ok = $a > $b;
			break;
		case '>=':
			$ok = $a >= $b;
			break;
		case '<':
			$ok = $a < $b;
			break;
		case '<=':
			$ok = $a <= $b;
			break;
		default:
			$ok = $a === $b;
	}
	return (float) ( $ok ? $m[4] : $m[5] );
}

/**
 * ¿Aplica el envío gratis? Solo por mínimo de compra; los que exigen cupón no aplican en la caja.
 *
 * @param WC_Shipping_Method $method El método.
 * @param float              $cost   Subtotal.
 * @return bool
 */
function dox_pos_free_shipping_applies( $method, $cost ) {
	if ( 'yes' !== $method->enabled ) {
		return false;
	}
	$requires = (string) $method->get_option( 'requires' );
	$min      = (float) dox_pos_parse_money( $method->get_option( 'min_amount' ) );
	// Con multimoneda (Pro), el mínimo de WooCommerce está en la moneda base y el subtotal viene en la moneda activa de la caja.
	$min      = (float) apply_filters( 'dox_pos_free_shipping_min', $min, $method );
	if ( '' === $requires ) {
		return true;
	}
	if ( in_array( $requires, array( 'min_amount', 'either' ), true ) ) {
		return $cost >= $min;
	}
	return false;
}
