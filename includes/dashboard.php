<?php
/**
 * El Panel: las cifras del día para quien administra, en una pestaña que luce como un cuadro de
 * mando. Vendido hoy con ayer al lado, la semana y el mes contra los anteriores a esta misma
 * altura, los últimos días en barras, lo cobrado hoy por forma de pago, lo que hay por
 * cobrar, los pedidos por atender, lo más vendido y el inventario. La gráfica enseña 7, 14 o 30
 * días de los que ya vienen con el Panel, y 90 pidiéndolos aparte. Los días anteriores se
 * calculan una vez por hora; lo de hoy, cada vez que se abre.
 *
 * También lo más vendido de los últimos treinta días, que Vender enseña antes de buscar nada.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Los días que trae la gráfica sin pedir nada más: los tres tramos cortos salen de aquí.
const DOX_POS_DASH_DAYS = 30;
// Los tramos que ofrece la gráfica; el que pasa de DOX_POS_DASH_DAYS se pide aparte.
const DOX_POS_DASH_RANGES = array( 7, 14, 30, 90 );

/**
 * La fecha de hoy para la cabecera del Panel ("Martes, 8 de diciembre"). Si el sitio está en español
 * pero falta el paquete de idioma del núcleo de WordPress (pasa con Polylang sin es_ES.mo del core),
 * wp_date() devolvería días y meses en inglés; en ese caso los traducimos desde la caja.
 *
 * @return string
 */
function dox_pos_dashboard_date_label() {
	$fmt   = /* translators: PHP date format: https://wordpress.org/documentation/article/customize-date-and-time-format/ */ _x( 'l, F j', 'date format with weekday', 'dox-pos' );
	$label = wp_date( $fmt );
	$loc   = determine_locale();
	if ( 0 === strpos( $loc, 'es_' ) && isset( $GLOBALS['wp_locale'] ) && 'Monday' === $GLOBALS['wp_locale']->get_weekday( 1 ) ) {
		// Traducimos el día y el mes al español si $wp_locale sigue en inglés.
		$days   = array( 'domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado' );
		$months = array( 1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre' );
		$w      = (int) wp_date( 'w' );
		$m      = (int) wp_date( 'n' );
		$d      = (int) wp_date( 'j' );
		$label  = ( $days[ $w ] ?? '' ) . ', ' . $d . ' de ' . ( $months[ $m ] ?? '' );
	}
	return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $label, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $label, 1, null, 'UTF-8' ) : ucfirst( $label );
}

/**
 * Todo lo que pinta el Panel. Los añadidos meten sus tarjetas en 'extra' con el filtro
 * dox_pos_dashboard: [{label, money|text, sub, go}] (go: la pestaña que abre, como en el #).
 *
 * @return array
 */
function dox_pos_dashboard() {
	$see    = dox_pos_can_see_costs();
	$losses = dox_pos_can_see_losses();
	$tz     = wp_timezone();
	$today  = wp_date( 'Y-m-d' );
	$t0     = new DateTime( $today . ' 12:00:00', $tz ); // Al mediodía: sumar días no tropieza con cambios de hora.

	// Hoy, en vivo: las ventas y la caja (sin formatear listas de pedidos, solo totales).
	$sales = dox_pos_history_sales( $today, $today, 0, 0, false );
	$cash  = dox_pos_history_cash( $today, $today, false );
	$ts    = $sales['totals'];
	$tc    = $cash['totals'];

	// Los días anteriores, guardados una hora, más hoy.
	$days           = dox_pos_dashboard_past( $today, DOX_POS_DASH_DAYS );
	$days[ $today ] = array( 'day' => $today, 'n' => $ts['orders'], 'units' => $ts['units'], 'total' => $ts['sold'], 'profit' => $see ? $ts['profit'] : 0.0 );
	$sum            = function ( $from, $to ) use ( $days, $see ) {
		$t = array( 'sold' => 0.0, 'orders' => 0, 'units' => 0, 'profit' => $see ? 0.0 : null );
		foreach ( $days as $d => $r ) {
			if ( $d < $from || $d > $to ) {
				continue;
			}
			$t['sold']   += (float) $r['total'];
			$t['orders'] += (int) $r['n'];
			$t['units']  += (int) $r['units'];
			if ( $see ) {
				$t['profit'] += (float) $r['profit'];
			}
		}
		$t['sold'] = round( $t['sold'], 2 );
		return $t;
	};

	$yday   = ( clone $t0 )->modify( '-1 day' )->format( 'Y-m-d' );
	$monday = ( clone $t0 )->modify( '-' . ( (int) $t0->format( 'N' ) - 1 ) . ' days' );
	$week   = $sum( $monday->format( 'Y-m-d' ), $today );
	$lweek  = $sum( ( clone $monday )->modify( '-7 days' )->format( 'Y-m-d' ), ( clone $t0 )->modify( '-7 days' )->format( 'Y-m-d' ) );
	$month  = $sum( $t0->format( 'Y-m-01' ), $today );
	$lm1    = ( clone $t0 )->modify( 'first day of last month' );
	$lsame  = $lm1->format( 'Y-m-' ) . str_pad( (string) min( (int) $t0->format( 'j' ), (int) $lm1->format( 't' ) ), 2, '0', STR_PAD_LEFT );
	$lmonth = $sum( $lm1->format( 'Y-m-d' ), $lsame );

	$top = array();
	foreach ( dox_pos_top_products( 30 ) as $x ) {
		if ( count( $top ) >= 6 ) { // Seis: los que llenan la columna sin dejarla más corta que la de al lado.
			break;
		}
		$p = wc_get_product( $x['id'] );
		if ( ! $p || 'trash' === $p->get_status() ) {
			continue;
		}
		$top[] = array(
			'id'    => (int) $x['id'],
			'name'  => $p->get_name(),
			'image' => $p->get_image_id() ? wp_get_attachment_image_url( $p->get_image_id(), 'woocommerce_thumbnail' ) : '',
			'units' => (int) $x['units'],
			'total' => round( (float) $x['total'], 2 ),
		);
	}

	$data = array(
		'date_label' => dox_pos_dashboard_date_label(),
		'today'      => array(
			'sold'      => $ts['sold'],
			'orders'    => $ts['orders'],
			'units'     => $ts['units'],
			'avg'       => $ts['avg'],
			'cashed'    => $tc['cashed'],
			'profit'    => $see ? $ts['profit'] : null,
			'margin'    => $see ? $ts['margin'] : null,
			'no_cost_n' => $see ? $ts['no_cost_n'] : 0,
			'loss'             => $losses ? $ts['loss'] : null,
			'loss_n'           => $losses ? $ts['loss_n'] : 0,
			'writeoff'         => $losses ? ( $ts['writeoff'] ?? 0.0 ) : 0.0,
			'writeoff_n'       => $losses ? (int) ( $ts['writeoff_n'] ?? 0 ) : 0,
			'writeoff_units'   => $losses ? (int) ( $ts['writeoff_units'] ?? 0 ) : 0,
			'writeoff_unknown' => $losses ? (int) ( $ts['writeoff_unknown'] ?? 0 ) : 0,
			'losses_total'     => $losses ? ( $ts['losses_total'] ?? $ts['loss'] ) : 0.0,
		),
		'yesterday'  => $sum( $yday, $yday ),
		'week'       => $week + array( 'prev' => $lweek['sold'] ),
		'month'      => $month + array( 'prev' => $lmonth['sold'] ),
		'series'     => dox_pos_dashboard_series( DOX_POS_DASH_DAYS, $today, $days ),
		'methods'    => $cash['method_totals'],
		'pending'    => dox_pos_dashboard_pending(),
		'layaways'   => dox_pos_layaways_due( 3 ), // Los que vencen en 3 días y los vencidos con abonos: para llamar a la clienta a tiempo.
		'top'        => $top,
		'stock'      => dox_pos_dashboard_stock(),
		'costs'      => $see,
		'losses'     => $losses,
		'extra'      => array(),
	);
	return apply_filters( 'dox_pos_dashboard', $data );
}

/**
 * Las ventas por día desde el 1 del mes pasado (o desde hace $back días, lo que caiga antes)
 * hasta ayer, guardadas una hora. Se rehacen al cambiar de día, que ayer ya es otro.
 *
 * @param string $today AAAA-MM-DD.
 * @param int    $back  Días atrás que tienen que entrar como mínimo, hoy incluido.
 * @return array día => {day, n, units, total, profit}
 */
function dox_pos_dashboard_past( $today, $back = 0 ) {
	$back = max( 0, (int) $back );
	$cur  = sanitize_key( dox_pos_report_currency() ?: dox_pos_currency() );
	$key  = 'dox_pos_dash_past_' . $back . '_' . $cur . '_' . (int) get_option( 'dox_pos_dash_ver', 0 ); // La versión sube al registrar una venta de otro día (orders.php).
	$c    = get_transient( $key );
	if ( is_array( $c ) && ( $c['day'] ?? '' ) === $today && isset( $c['days'] ) ) {
		return $c['days'];
	}
	$t0   = new DateTime( $today . ' 12:00:00', wp_timezone() );
	$from = ( clone $t0 )->modify( 'first day of last month' )->format( 'Y-m-d' );
	if ( $back > 1 ) {
		$from = min( $from, ( clone $t0 )->modify( '-' . ( $back - 1 ) . ' days' )->format( 'Y-m-d' ) );
	}
	$to   = ( clone $t0 )->modify( '-1 day' )->format( 'Y-m-d' );
	$days = array();
	foreach ( dox_pos_history_sales( $from, $to, 0, 0, false )['by_day'] as $r ) {
		$days[ $r['name'] ] = array( 'day' => $r['name'], 'n' => (int) $r['n'], 'units' => (int) $r['units'], 'total' => (float) $r['total'], 'profit' => (float) $r['profit'] );
	}
	set_transient( $key, array( 'day' => $today, 'days' => $days ), HOUR_IN_SECONDS );
	return $days;
}

/**
 * Los últimos días en barras, del más viejo a hoy. Los días sin ventas también van, con un cero,
 * para que la gráfica no se salte huecos.
 *
 * @param int    $days   Cuántos días, hoy incluido.
 * @param string $today  AAAA-MM-DD.
 * @param array  $by_day día => {n, total}, como lo deja dox_pos_dashboard_past.
 * @return array [{day, total, n}]
 */
function dox_pos_dashboard_series( $days, $today, $by_day ) {
	$t0  = new DateTime( $today . ' 12:00:00', wp_timezone() );
	$out = array();
	for ( $i = (int) $days - 1; $i >= 0; $i-- ) {
		$d     = ( clone $t0 )->modify( '-' . $i . ' days' )->format( 'Y-m-d' );
		$r     = $by_day[ $d ] ?? null;
		$out[] = array( 'day' => $d, 'total' => $r ? round( (float) $r['total'], 2 ) : 0.0, 'n' => $r ? (int) $r['n'] : 0 );
	}
	return $out;
}

/**
 * La gráfica de un tramo más largo del que trae el Panel: los días anteriores guardados una hora
 * y hoy en vivo, que es lo que se está mirando.
 *
 * @param int $days Cuántos días, hoy incluido.
 * @return array [{day, total, n}]
 */
function dox_pos_dashboard_long( $days ) {
	$days           = max( 2, min( 366, (int) $days ) );
	$today          = wp_date( 'Y-m-d' );
	$by_day         = dox_pos_dashboard_past( $today, $days );
	$ts             = dox_pos_history_sales( $today, $today, 0, 0, false )['totals'];
	$by_day[ $today ] = array( 'day' => $today, 'n' => $ts['orders'], 'total' => $ts['sold'] );
	return dox_pos_dashboard_series( $days, $today, $by_day );
}

/**
 * Los pedidos que todavía no terminaron, contados como los entiende la caja: por enviar, en
 * camino, apartados, pagos de la web por confirmar y pedidos de la web sin pagar. Y lo que
 * hay por cobrar: los contraentrega en camino y los apartados.
 *
 * @param array|null $open Si se pide, se llena con los pedidos contados: {to_ship, to_collect}, los más nuevos primero.
 * @return array
 */
function dox_pos_dashboard_pending( &$open = null ) {
	$args = array(
		'limit'   => 300,
		'type'    => 'shop_order',
		'orderby' => 'date',
		'order'   => 'DESC',
		'status'  => array( 'wc-pending', 'wc-on-hold', 'wc-processing', 'wc-enviado', 'wc-failed' ),
	);
	if ( ! dox_pos_show_web_orders() ) {
		$args['created_via'] = DOX_POS_VIA;
	}
	$active = strtoupper( dox_pos_report_currency() ?: dox_pos_currency() );
	$out    = array( 'por_enviar' => 0, 'enviado' => 0, 'apartado' => 0, 'por_confirmar' => 0, 'sin_pagar' => 0, 'cod' => 0.0, 'cod_n' => 0, 'holds' => 0.0, 'holds_n' => 0, 'by_currency' => array() );
	$by_cur = array();
	$open   = array( 'to_ship' => array(), 'to_collect' => array() );
	foreach ( wc_get_orders( $args ) as $o ) {
		$status = $o->get_status();
		$total  = (float) $o->get_total();
		$cur    = strtoupper( (string) $o->get_currency() );
		if ( '' === $cur ) {
			$cur = $active;
		}
		if ( in_array( $status, array( 'processing', 'enviado' ), true ) ) {
			$out[ 'processing' === $status ? 'por_enviar' : 'enviado' ]++;
			if ( 'processing' === $status ) {
				$open['to_ship'][] = $o;
			}
			if ( 'cod' === $o->get_payment_method() ) {
				$total                = max( 0.0, $total - (float) $o->get_total_refunded() ); // Lo devuelto ya no se cobra.
				$open['to_collect'][] = $o;
				if ( ! isset( $by_cur[ $cur ] ) ) {
					$by_cur[ $cur ] = array( 'currency' => $cur, 'cod' => 0.0, 'cod_n' => 0, 'holds' => 0.0, 'holds_n' => 0 );
				}
				$by_cur[ $cur ]['cod'] += $total;
				$by_cur[ $cur ]['cod_n']++;
			}
		} elseif ( 'caja' === dox_pos_order_origin( $o ) ) { // En la caja, sin pagar es un apartado (también si el link de pago falló).
			$out['apartado']++;
			$open['to_collect'][] = $o;
			if ( ! isset( $by_cur[ $cur ] ) ) {
				$by_cur[ $cur ] = array( 'currency' => $cur, 'cod' => 0.0, 'cod_n' => 0, 'holds' => 0.0, 'holds_n' => 0 );
			}
			$by_cur[ $cur ]['holds'] += $total;
			$by_cur[ $cur ]['holds_n']++;
		} elseif ( 'on-hold' === $status ) {
			$out['por_confirmar']++;
		} elseif ( 'pending' === $status ) {
			$out['sin_pagar']++;
		}
	}
	// Redondeamos cada moneda con sus decimales y ponemos primero la moneda activa de la caja.
	$ordered = array();
	if ( isset( $by_cur[ $active ] ) ) {
		$ordered[] = $by_cur[ $active ];
		unset( $by_cur[ $active ] );
	}
	foreach ( $by_cur as $row ) {
		$ordered[] = $row;
	}
	foreach ( $ordered as &$row ) {
		$dec          = dox_pos_decimals( $row['currency'] );
		$row['cod']   = round( (float) $row['cod'], $dec );
		$row['holds'] = round( (float) $row['holds'], $dec );
	}
	unset( $row );
	$out['by_currency'] = $ordered;
	if ( $ordered && $ordered[0]['currency'] === $active ) {
		$out['cod']     = $ordered[0]['cod'];
		$out['cod_n']   = $ordered[0]['cod_n'];
		$out['holds']   = $ordered[0]['holds'];
		$out['holds_n'] = $ordered[0]['holds_n'];
	}
	return $out;
}

/**
 * El inventario en dos cifras: las unidades en existencia (cada total compartido cuenta una
 * vez, que solo lo lleva quien gestiona el stock) y los productos agotados del todo.
 *
 * @return array{units:int,out:int}
 */
function dox_pos_dashboard_stock() {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $lang lo arma dox_pos_lang_where().
	$lang = dox_pos_lang_where( 'p' ); // En una tienda en varios idiomas, cada producto una vez.
	// Las que llevan las suyas (y el total de cada producto que lo lleva), solo de productos publicados:
	// las tallas de un producto oculto siguen "publicadas" aunque el producto no se vea...
	$units = (int) $wpdb->get_var(
		"SELECT COALESCE( SUM( l.stock_quantity ), 0 ) FROM {$wpdb->wc_product_meta_lookup} l
		 JOIN {$wpdb->posts} p ON p.ID = l.product_id
		 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_manage_stock' AND m.meta_value = 'yes'
		 LEFT JOIN {$wpdb->postmeta} b ON b.post_id = p.ID AND b.meta_key = '_dox_pos_pool'
		 LEFT JOIN {$wpdb->posts} pp ON pp.ID = p.post_parent
		 WHERE p.post_status = 'publish' AND ( p.post_type = 'product' OR ( p.post_type = 'product_variation' AND pp.post_status = 'publish' ) )
		   AND l.stock_quantity > 0 AND b.meta_id IS NULL{$lang}"
	);
	// ...más cada bolsa de color una sola vez (la menor de sus tallas, ver includes/pools.php).
	$units += (int) $wpdb->get_var(
		"SELECT COALESCE( SUM( t.n ), 0 ) FROM (
			SELECT MIN( l.stock_quantity ) AS n FROM {$wpdb->wc_product_meta_lookup} l
			JOIN {$wpdb->posts} p ON p.ID = l.product_id
			JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_manage_stock' AND m.meta_value = 'yes'
			JOIN {$wpdb->postmeta} b ON b.post_id = p.ID AND b.meta_key = '_dox_pos_pool'
			JOIN {$wpdb->posts} pp ON pp.ID = p.post_parent AND pp.post_status = 'publish'
			WHERE p.post_status = 'publish' AND p.post_type = 'product_variation'{$lang}
			GROUP BY p.post_parent, b.meta_value
		 ) t WHERE t.n > 0"
	);
	$out   = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$wpdb->wc_product_meta_lookup} l
		 JOIN {$wpdb->posts} p ON p.ID = l.product_id
		 WHERE p.post_status = 'publish' AND p.post_type = 'product' AND l.stock_status = 'outofstock'{$lang}"
	);
	// phpcs:enable
	return array( 'units' => $units, 'out' => $out );
}

/**
 * Lo más vendido en los últimos días, por producto (las tallas de uno suman juntas): unidades y
 * lo que dejó, de más a menos. Se guarda una hora.
 *
 * @param int  $days  Cuántos días atrás.
 * @param bool $fresh Sin caché.
 * @return array [{id, units, total}]
 */
function dox_pos_top_products( $days = 30, $fresh = false ) {
	$days = max( 1, (int) $days );
	$cur  = sanitize_key( dox_pos_report_currency() ?: dox_pos_currency() );
	$key  = 'dox_pos_top_' . $days . '_' . $cur . '_' . (int) get_option( 'dox_pos_dash_ver', 0 );
	$top  = $fresh ? false : get_transient( $key );
	if ( is_array( $top ) ) {
		return $top;
	}
	$t0    = new DateTime( wp_date( 'Y-m-d' ) . ' 12:00:00', wp_timezone() );
	$range = dox_pos_history_range( ( clone $t0 )->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' ), $t0->format( 'Y-m-d' ) );
	$top   = dox_pos_top_in_range( $range );
	set_transient( $key, $top, HOUR_IN_SECONDS );
	return $top;
}

/**
 * Lo más vendido entre dos fechas, sin caché: unidades e importe ya sin lo devuelto.
 *
 * @param array $range Lo de dox_pos_history_range().
 * @param int   $limit Cuántos productos.
 * @return array [{id, units, total}]
 */
function dox_pos_top_in_range( $range, $limit = 30 ) {
	$ids = dox_pos_history_order_ids( $range, 0, DOX_POS_SOLD );
	$agg = array();
	if ( $ids ) {
		global $wpdb;
		$oi   = $wpdb->prefix . 'woocommerce_order_items';
		$im   = $wpdb->prefix . 'woocommerce_order_itemmeta';
		$hpos = dox_pos_hpos_enabled();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			// Subconsulta de reembolsos entrando por los pedidos hijos del lote (usa índice directo y excluye papelera).
			if ( $hpos ) {
				$rf_sub = "SELECT CAST(ri.meta_value AS UNSIGNED) AS item_id,
						SUM(ABS(CAST(rq.meta_value AS SIGNED))) AS rqty,
						SUM(ABS(CAST(rt.meta_value AS DECIMAL(19,6)))) AS rtotal
					FROM {$wpdb->prefix}wc_orders rp
					INNER JOIN {$oi} roi ON roi.order_id = rp.id AND roi.order_item_type = 'line_item'
					INNER JOIN {$im} ri ON ri.order_item_id = roi.order_item_id AND ri.meta_key = '_refunded_item_id'
					INNER JOIN {$im} rq ON rq.order_item_id = roi.order_item_id AND rq.meta_key = '_qty'
					LEFT JOIN {$im} rt ON rt.order_item_id = roi.order_item_id AND rt.meta_key = '_line_total'
					WHERE rp.type = 'shop_order_refund'
					  AND rp.parent_order_id IN ({$in})
					  AND rp.status NOT IN ('trash','draft','auto-draft')
					GROUP BY CAST(ri.meta_value AS UNSIGNED)";
			} else {
				$rf_sub = "SELECT CAST(ri.meta_value AS UNSIGNED) AS item_id,
						SUM(ABS(CAST(rq.meta_value AS SIGNED))) AS rqty,
						SUM(ABS(CAST(rt.meta_value AS DECIMAL(19,6)))) AS rtotal
					FROM {$wpdb->posts} rp
					INNER JOIN {$oi} roi ON roi.order_id = rp.ID AND roi.order_item_type = 'line_item'
					INNER JOIN {$im} ri ON ri.order_item_id = roi.order_item_id AND ri.meta_key = '_refunded_item_id'
					INNER JOIN {$im} rq ON rq.order_item_id = roi.order_item_id AND rq.meta_key = '_qty'
					LEFT JOIN {$im} rt ON rt.order_item_id = roi.order_item_id AND rt.meta_key = '_line_total'
					WHERE rp.post_type = 'shop_order_refund'
					  AND rp.post_parent IN ({$in})
					  AND rp.post_status NOT IN ('trash','draft','auto-draft')
					GROUP BY CAST(ri.meta_value AS UNSIGNED)";
			}
			// Suma unidades netas y total neto por producto en SQL directo, descontando unidades e importe devueltos por línea.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in solo contiene enteros validados con intval().
			$rows = $wpdb->get_results(
				"SELECT
					CAST(mp.meta_value AS UNSIGNED) AS pid,
					SUM( GREATEST( 0, CAST(mq.meta_value AS SIGNED) - COALESCE(rf.rqty, 0) ) ) AS units,
					SUM( CASE WHEN CAST(mq.meta_value AS SIGNED) - COALESCE(rf.rqty, 0) > 0 THEN LEAST( GREATEST( 0, CAST(mt.meta_value AS DECIMAL(19,6)) - COALESCE(rf.rtotal, 0) ), CAST(mt.meta_value AS DECIMAL(19,6)) * ( CAST(mq.meta_value AS SIGNED) - COALESCE(rf.rqty, 0) ) / GREATEST( 1, CAST(mq.meta_value AS SIGNED) ) ) ELSE 0 END ) AS total
				FROM {$oi} oi
				INNER JOIN {$im} mp ON mp.order_item_id = oi.order_item_id AND mp.meta_key = '_product_id'
				INNER JOIN {$im} mq ON mq.order_item_id = oi.order_item_id AND mq.meta_key = '_qty'
				INNER JOIN {$im} mt ON mt.order_item_id = oi.order_item_id AND mt.meta_key = '_line_total'
				LEFT JOIN ( {$rf_sub} ) rf ON rf.item_id = oi.order_item_id
				WHERE oi.order_id IN ({$in}) AND oi.order_item_type = 'line_item'
				GROUP BY pid
				HAVING units > 0",
				ARRAY_A
			);
			// phpcs:enable
			foreach ( (array) $rows as $r ) {
				$pid = dox_pos_lang_main_id( (int) $r['pid'] ); // Lo vendido en la web en otro idioma suma a su ficha principal.
				$qty = (int) $r['units'];
				if ( ! $pid || $qty <= 0 ) {
					continue;
				}
				if ( ! isset( $agg[ $pid ] ) ) {
					$agg[ $pid ] = array( 'id' => $pid, 'units' => 0, 'total' => 0.0 );
				}
				$agg[ $pid ]['units'] += $qty;
				$agg[ $pid ]['total'] += (float) $r['total'];
			}
		}
	}
	uasort( $agg, fn( $a, $b ) => $b['units'] <=> $a['units'] ?: $b['total'] <=> $a['total'] );
	return array_slice( array_values( $agg ), 0, $limit );
}

/**
 * Lo más vendido, listo para la lista de Vender: los mismos datos que una búsqueda, con las
 * existencias de ahora mismo, y sin los que ya no tienen nada que vender.
 *
 * @param int $n Cuántos como máximo.
 * @return array
 */
function dox_pos_top_for_sale( $n = 8 ) {
	$top = dox_pos_top_products( 30 );
	if ( $top ) {
		dox_pos_prime_products( array_column( $top, 'id' ) );
	}
	$out = array();
	foreach ( $top as $x ) {
		$item = dox_pos_format_product( $x['id'] );
		if ( ! $item ) {
			continue;
		}
		foreach ( $item['variations'] as $v ) {
			if ( 'outofstock' !== $v['status'] ) {
				$out[] = $item;
				break;
			}
		}
		if ( count( $out ) >= $n ) {
			break;
		}
	}
	return $out;
}
