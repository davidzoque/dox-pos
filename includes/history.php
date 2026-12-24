<?php
/**
 * El historial: las ventas, la caja del día (el cierre) y los movimientos de inventario (el
 * kardex). Las ventas y los ingresos salen de los pedidos de WooCommerce, que ya guardan
 * vendedora, canal, forma de pago y total; los movimientos, de la tabla del kardex
 * (stock-log.php). Todo se baja en Excel con el mismo generador del inventario.
 *
 * Quién ve qué: administradores y gerentes ven todo, con el costo y la ganancia de cada venta
 * (costs.php); una persona con el rol Caja ve solo sus ventas de hoy, para cuadrar su día, sin
 * los totales del negocio ni los costos.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'DOX_POS_SOLD' ) ) {
	define( 'DOX_POS_SOLD', array( 'processing', 'enviado', 'completed' ) ); // Vendido: pagado, o contraentrega en camino.
}
if ( ! defined( 'DOX_POS_OPEN' ) ) {
	define( 'DOX_POS_OPEN', array( 'on-hold', 'pending', 'failed' ) ); // Sin pagar todavía: apartados y pagos por confirmar.
}

/**
 * ¿Ve todo el historial? Administradores y gerentes de tienda.
 */
function dox_pos_history_full() {
	return function_exists( 'dox_pos_counter_actor_can' ) && apply_filters( 'dox_pos_counter_pin_active', false )
		? dox_pos_counter_actor_can( 'manage_woocommerce' )
		: current_user_can( 'manage_woocommerce' );
}

/**
 * El periodo, ya validado: fechas de la tienda (su zona horaria) y sus límites en segundos.
 * Sin fechas, hoy; como mucho, un año.
 *
 * @param string $from AAAA-MM-DD.
 * @param string $to   AAAA-MM-DD.
 * @return array{from:string,to:string,start:int,end:int,days:int}
 */
function dox_pos_history_range( $from, $to ) {
	$today = wp_date( 'Y-m-d' );
	$ok    = fn( $d ) => is_string( $d ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) && checkdate( (int) substr( $d, 5, 2 ), (int) substr( $d, 8, 2 ), (int) substr( $d, 0, 4 ) );
	$from  = $ok( $from ) ? $from : $today;
	$to    = $ok( $to ) ? $to : $from;
	if ( $to < $from ) {
		list( $from, $to ) = array( $to, $from );
	}
	$tz    = wp_timezone();
	$start = new DateTime( $from . ' 00:00:00', $tz );
	$end   = new DateTime( $to . ' 23:59:59', $tz );
	if ( $end->getTimestamp() - $start->getTimestamp() > YEAR_IN_SECONDS ) {
		$start = ( clone $end )->modify( '-1 year' )->setTime( 0, 0, 0 );
		$from  = $start->format( 'Y-m-d' );
	}
	return array(
		'from'  => $from,
		'to'    => $to,
		'start' => $start->getTimestamp(),
		'end'   => $end->getTimestamp(),
		'days'  => (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / DAY_IN_SECONDS ),
	);
}

/**
 * ¿WooCommerce usa las tablas propias de pedidos (HPOS)?
 *
 * @return bool
 */
function dox_pos_hpos_enabled() {
	return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
		&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
}

/**
 * IDs de los pedidos del periodo, ordenados por su fecha efectiva de venta (más recientes primero).
 * Usa una sola consulta SQL directa compatible con HPOS (wc_orders) y almacenamiento clásico (wp_posts),
 * evitando el doble wc_get_orders(['limit' => -1]) y filtrando estado, origen, moneda y vendedora en SQL.
 *
 * @param array      $range    Lo que devuelve dox_pos_history_range().
 * @param int        $seller   Usuario, o 0 para todos.
 * @param array|null $statuses Estados a incluir (con o sin prefijo wc-); null = todos los del historial.
 * @return int[]
 */
function dox_pos_history_order_ids( $range, $seller = 0, $statuses = null ) {
	global $wpdb;
	$seller   = (int) $seller;
	$only_pos = ! dox_pos_show_web_orders() || $seller > 0;
	$currency = (string) dox_pos_report_currency();
	if ( null === $statuses ) {
		$statuses = array( 'wc-pending', 'wc-on-hold', 'wc-processing', 'wc-enviado', 'wc-completed', 'wc-cancelled', 'wc-failed', 'wc-refunded' );
	} else {
		$statuses = array_values(
			array_unique(
				array_map(
					fn( $s ) => 0 === strpos( (string) $s, 'wc-' ) ? (string) $s : 'wc-' . (string) $s,
					(array) $statuses
				)
			)
		);
	}
	if ( ! $statuses ) {
		return array();
	}

	// Caché por petición: el Panel consulta ventas y caja del mismo día seguidos.
	// Se invalida sola si en esta misma petición se crea o cambia un pedido.
	$cache = &dox_pos_history_order_ids_cache();
	$ck    = md5( $range['start'] . '|' . $range['end'] . '|' . $seller . '|' . ( $only_pos ? '1' : '0' ) . '|' . $currency . '|' . implode( ',', $statuses ) . '|' . ( dox_pos_hpos_enabled() ? 'h' : 'c' ) );
	if ( isset( $cache[ $ck ] ) ) {
		return $cache[ $ck ];
	}

	$start_ts  = (int) $range['start'];
	$end_ts    = (int) $range['end'];
	$start_gmt = gmdate( 'Y-m-d H:i:s', $start_ts );
	$end_gmt   = gmdate( 'Y-m-d H:i:s', $end_ts );
	$st_ph     = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
	$open_sql  = "'wc-on-hold','wc-pending','wc-failed'";

	if ( dox_pos_hpos_enabled() ) {
		$orders_t = $wpdb->prefix . 'wc_orders';
		$op_t     = $wpdb->prefix . 'wc_order_operational_data';
		$meta_t   = $wpdb->prefix . 'wc_orders_meta';

		$joins      = "INNER JOIN {$op_t} op ON op.order_id = o.id";
		$join_args  = array();
		$where      = "o.type = 'shop_order' AND o.status IN ({$st_ph})";
		$where_args = $statuses;
		if ( $only_pos ) {
			$where       .= ' AND op.created_via = %s';
			$where_args[] = DOX_POS_VIA;
		}
		if ( '' !== $currency ) {
			$where       .= ' AND o.currency = %s';
			$where_args[] = $currency;
		}
		if ( $seller > 0 ) {
			$joins      .= " INNER JOIN {$meta_t} sel ON sel.order_id = o.id AND sel.meta_key = '_dox_pos_seller' AND sel.meta_value = %s";
			$join_args[] = (string) $seller;
		}
		// Los placeholders de $joins aparecen ANTES de los de $where en el SQL.
		$base = array_merge( $join_args, $where_args );

		// Rama 1: pedidos cuya fecha efectiva es date_created_gmt (no apartados, apartados sin pagar o en estado abierto).
		$sql1  = "SELECT o.id, o.date_created_gmt AS dt, 0 AS ts
			FROM {$orders_t} o
			{$joins}
			LEFT JOIN {$meta_t} lay ON lay.order_id = o.id AND lay.meta_key = '_dox_pos_layaway' AND lay.meta_value <> '' AND lay.meta_value <> '0'
			WHERE {$where}
			  AND o.date_created_gmt BETWEEN %s AND %s
			  AND ( lay.id IS NULL OR op.date_paid_gmt IS NULL OR o.status IN ({$open_sql}) )";
		$args1 = array_merge( $base, array( $start_gmt, $end_gmt ) );

		// Rama 2: apartados ya pagados en este rango (cuentan el día del pago, aunque se apartaran antes).
		$sql2  = "SELECT o.id, op.date_paid_gmt AS dt, 0 AS ts
			FROM {$orders_t} o
			{$joins}
			INNER JOIN {$meta_t} lay ON lay.order_id = o.id AND lay.meta_key = '_dox_pos_layaway' AND lay.meta_value <> '' AND lay.meta_value <> '0'
			WHERE {$where}
			  AND op.date_paid_gmt BETWEEN %s AND %s
			  AND o.status NOT IN ({$open_sql})";
		$args2 = array_merge( $base, array( $start_gmt, $end_gmt ) );
	} else {
		$joins      = '';
		$join_args  = array();
		$where      = "p.post_type = 'shop_order' AND p.post_status IN ({$st_ph})";
		$where_args = $statuses;
		if ( $only_pos ) {
			$joins      .= " INNER JOIN {$wpdb->postmeta} via ON via.post_id = p.ID AND via.meta_key = '_created_via' AND via.meta_value = %s";
			$join_args[] = DOX_POS_VIA;
		}
		if ( '' !== $currency ) {
			$base_cur = function_exists( 'dox_pos_base_currency' ) ? dox_pos_base_currency() : strtoupper( (string) get_woocommerce_currency() );
			if ( strtoupper( $currency ) === $base_cur ) {
				// En pedidos clásicos sin fila _order_currency, WooCommerce asume la moneda base de la tienda.
				$joins       .= " LEFT JOIN {$wpdb->postmeta} cur ON cur.post_id = p.ID AND cur.meta_key = '_order_currency'";
				$where       .= " AND ( cur.meta_id IS NULL OR cur.meta_value = '' OR cur.meta_value = %s )";
				$where_args[] = $currency;
			} else {
				$joins      .= " INNER JOIN {$wpdb->postmeta} cur ON cur.post_id = p.ID AND cur.meta_key = '_order_currency' AND cur.meta_value = %s";
				$join_args[] = $currency;
			}
		}
		if ( $seller > 0 ) {
			$joins      .= " INNER JOIN {$wpdb->postmeta} sel ON sel.post_id = p.ID AND sel.meta_key = '_dox_pos_seller' AND sel.meta_value = %s";
			$join_args[] = (string) $seller;
		}
		$base = array_merge( $join_args, $where_args );

		// Rama 1: fecha efectiva = post_date_gmt.
		$sql1  = "SELECT p.ID AS id, p.post_date_gmt AS dt, 0 AS ts
			FROM {$wpdb->posts} p
			{$joins}
			LEFT JOIN {$wpdb->postmeta} lay ON lay.post_id = p.ID AND lay.meta_key = '_dox_pos_layaway' AND lay.meta_value <> '' AND lay.meta_value <> '0'
			LEFT JOIN {$wpdb->postmeta} dp ON dp.post_id = p.ID AND dp.meta_key = '_date_paid' AND dp.meta_value <> '' AND dp.meta_value <> '0'
			WHERE {$where}
			  AND p.post_date_gmt BETWEEN %s AND %s
			  AND ( lay.meta_id IS NULL OR dp.meta_id IS NULL OR p.post_status IN ({$open_sql}) )";
		$args1 = array_merge( $base, array( $start_gmt, $end_gmt ) );

		// Rama 2: apartados pagados en el rango (_date_paid en clásico es timestamp Unix).
		$sql2  = "SELECT p.ID AS id, '' AS dt, CAST(dp.meta_value AS UNSIGNED) AS ts
			FROM {$wpdb->posts} p
			{$joins}
			INNER JOIN {$wpdb->postmeta} lay ON lay.post_id = p.ID AND lay.meta_key = '_dox_pos_layaway' AND lay.meta_value <> '' AND lay.meta_value <> '0'
			INNER JOIN {$wpdb->postmeta} dp ON dp.post_id = p.ID AND dp.meta_key = '_date_paid' AND dp.meta_value <> '' AND dp.meta_value <> '0'
			WHERE {$where}
			  AND CAST(dp.meta_value AS UNSIGNED) BETWEEN %d AND %d
			  AND p.post_status NOT IN ({$open_sql})";
		$args2 = array_merge( $base, array( $start_ts, $end_ts ) );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Consulta dinámica armada con placeholders preparados para HPOS y clásico.
	$rows = $wpdb->get_results(
		$wpdb->prepare( "({$sql1}) UNION ALL ({$sql2})", array_merge( $args1, $args2 ) ),
		ARRAY_A
	);
	// phpcs:enable

	$byid = array();
	foreach ( (array) $rows as $r ) {
		$id = (int) $r['id'];
		$ts = (int) $r['ts'];
		if ( ! $ts && ! empty( $r['dt'] ) ) {
			$ts = (int) strtotime( $r['dt'] . ' UTC' );
		}
		if ( $id > 0 && ( ! isset( $byid[ $id ] ) || $ts > $byid[ $id ] ) ) {
			$byid[ $id ] = $ts;
		}
	}
	$list = array();
	foreach ( $byid as $id => $ts ) {
		$list[] = array( $id, $ts );
	}
	usort( $list, fn( $a, $b ) => ( $b[1] <=> $a[1] ) ?: ( $b[0] <=> $a[0] ) );
	$cache[ $ck ] = array_column( $list, 0 );
	return $cache[ $ck ];
}

/**
 * Caché por petición de dox_pos_history_order_ids(), compartida para poder limpiarla al crear o cambiar pedidos.
 *
 * @return array
 */
function &dox_pos_history_order_ids_cache() {
	static $cache = array();
	return $cache;
}

/**
 * Limpia la caché por petición de IDs del historial cuando un pedido se crea, cambia de estado o se borra.
 */
function dox_pos_history_forget_cache() {
	$cache = &dox_pos_history_order_ids_cache();
	$cache = array();
}
add_action( 'woocommerce_new_order', 'dox_pos_history_forget_cache' );
add_action( 'woocommerce_order_status_changed', 'dox_pos_history_forget_cache' );
add_action( 'woocommerce_order_refunded', 'dox_pos_history_forget_cache' );
add_action( 'woocommerce_delete_order', 'dox_pos_history_forget_cache' );
add_action( 'woocommerce_trash_order', 'dox_pos_history_forget_cache' );
add_action( 'woocommerce_untrash_order', 'dox_pos_history_forget_cache' );
add_action( 'trashed_post', 'dox_pos_history_forget_cache' );
add_action( 'untrashed_post', 'dox_pos_history_forget_cache' );

/**
 * Carga un lote de pedidos por ID usando priming de caché (clásico) o lectura directa (HPOS),
 * manteniendo el orden de $ids.
 *
 * @param int[] $ids IDs de pedido.
 * @return WC_Order[]
 */
function dox_pos_load_orders_chunk( $ids ) {
	$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
	if ( ! $ids ) {
		return array();
	}
	$hpos = dox_pos_hpos_enabled();
	if ( ! $hpos ) {
		_prime_post_caches( $ids, false, true );
	}
	// Precargar en bloque las tablas de WooCommerce (metas, líneas, reembolsos y totales reembolsados)
	// para evitar decenas de consultas N+1 al leer items y reembolsos por pedido.
	try {
		$store = WC_Data_Store::load( 'order' );
		$cls   = $store->get_current_class_name();
		if ( method_exists( $cls, 'prime_caches_for_orders' ) ) {
			$store->prime_caches_for_orders( $ids, array( 'type' => 'shop_order', 'return' => 'objects' ) );
		}
	} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Respaldo seguro si una versión futura cambia los métodos internos de priming.
	}
	// Con HPOS, cargar el lote completo vía order_factory->get_orders() evita N llamadas sueltas a wc_get_order().
	if ( $hpos && function_exists( 'WC' ) && isset( WC()->order_factory ) && method_exists( WC()->order_factory, 'get_orders' ) ) {
		$loaded = WC()->order_factory->get_orders( $ids );
		$by_id  = array();
		foreach ( (array) $loaded as $o ) {
			if ( $o instanceof WC_Order ) {
				$by_id[ $o->get_id() ] = $o;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $by_id[ $id ] ) ) {
				$out[] = $by_id[ $id ];
			}
		}
		return $out;
	}
	$out = array();
	foreach ( $ids as $id ) {
		$o = wc_get_order( $id );
		if ( $o instanceof WC_Order ) {
			$out[] = $o;
		}
	}
	return $out;
}

/**
 * Recorre los pedidos de una lista de IDs en lotes de 100 para no disparar el uso de memoria
 * en tiendas con miles de ventas en el rango.
 *
 * @param int[]    $ids IDs de pedido.
 * @param callable $fn  Función que recibe cada WC_Order.
 */
function dox_pos_history_each_order( $ids, $fn ) {
	foreach ( array_chunk( (array) $ids, 100 ) as $chunk ) {
		foreach ( dox_pos_load_orders_chunk( $chunk ) as $o ) {
			$fn( $o );
		}
	}
}

/**
 * Los pedidos del periodo, los más recientes primero: los de la caja y, si el ajuste lo dice,
 * los de la web y los manuales. Con $seller, solo los que registró esa persona.
 *
 * @param array $range  Lo que devuelve dox_pos_history_range().
 * @param int   $seller Usuario, o 0 para todos.
 * @return WC_Order[]
 */
function dox_pos_history_orders( $range, $seller = 0 ) {
	$ids = dox_pos_history_order_ids( $range, $seller );
	if ( ! $ids ) {
		return array();
	}
	$orders = array();
	dox_pos_history_each_order(
		$ids,
		function ( $o ) use ( &$orders ) {
			$orders[] = $o;
		}
	);
	return $orders;
}

/**
 * El día en que cuenta una venta: el de su creación, salvo un apartado ya pagado, que cuenta el día del pago.
 *
 * @param WC_Order $o El pedido.
 * @return WC_DateTime|null
 */
function dox_pos_order_sale_date( $o ) {
	if ( $o->get_meta( '_dox_pos_layaway' ) && $o->get_date_paid() && ! $o->has_status( DOX_POS_OPEN ) ) {
		return $o->get_date_paid();
	}
	return $o->get_date_created();
}

if ( ! function_exists( 'dox_pos_order_units' ) ) {
	/**
	 * Las unidades que se llevó la clienta: las de cada línea menos las que devolvió (por dinero o al saldo).
	 */
	function dox_pos_order_units( $order ) {
		$u = 0;
		foreach ( $order->get_items() as $id => $item ) {
			$u += max( 0, (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $id ) ) );
		}
		return $u;
	}
}

/**
 * Las devoluciones en dinero del periodo (por su fecha), de los pedidos que la caja enseña. Las que
 * pasaron al saldo a favor van por 0 y no cuentan: no salió dinero.
 *
 * @param array $range Lo que devuelve dox_pos_history_range().
 * @return array [{day, amount, method, order}]
 */
function dox_pos_history_refunds( $range ) {
	global $wpdb;
	$only_pos     = ! dox_pos_show_web_orders();
	$currency     = (string) dox_pos_report_currency();
	$start_gmt    = gmdate( 'Y-m-d H:i:s', (int) $range['start'] );
	$end_gmt      = gmdate( 'Y-m-d H:i:s', (int) $range['end'] );
	$parent_valid = "'wc-pending','wc-on-hold','wc-processing','wc-enviado','wc-completed','wc-failed','wc-refunded'";

	if ( dox_pos_hpos_enabled() ) {
		$orders_t   = $wpdb->prefix . 'wc_orders';
		$op_t       = $wpdb->prefix . 'wc_order_operational_data';
		$joins      = "INNER JOIN {$orders_t} p ON p.id = r.parent_order_id AND p.type = 'shop_order' AND p.status IN ({$parent_valid})";
		$join_args  = array();
		$where      = "r.type = 'shop_order_refund' AND r.status NOT IN ('trash','draft','auto-draft') AND r.date_created_gmt BETWEEN %s AND %s AND ABS(r.total_amount) > 0";
		$where_args = array( $start_gmt, $end_gmt );
		if ( $only_pos ) {
			$joins      .= " INNER JOIN {$op_t} op ON op.order_id = p.id AND op.created_via = %s";
			$join_args[] = DOX_POS_VIA;
		}
		if ( '' !== $currency ) {
			$where       .= ' AND p.currency = %s';
			$where_args[] = $currency;
		}
		$args = array_merge( $join_args, $where_args );
		$sql  = "SELECT DISTINCT r.id, r.parent_order_id AS parent_id FROM {$orders_t} r {$joins} WHERE {$where} ORDER BY r.date_created_gmt DESC, r.id DESC";
	} else {
		$joins      = "INNER JOIN {$wpdb->posts} p ON p.ID = r.post_parent AND p.post_type = 'shop_order' AND p.post_status IN ({$parent_valid})
			INNER JOIN {$wpdb->postmeta} ra ON ra.post_id = r.ID AND ra.meta_key = '_refund_amount' AND ABS(CAST(ra.meta_value AS DECIMAL(19,4))) > 0";
		$join_args  = array();
		$where      = "r.post_type = 'shop_order_refund' AND r.post_status NOT IN ('trash','draft','auto-draft') AND r.post_date_gmt BETWEEN %s AND %s";
		$where_args = array( $start_gmt, $end_gmt );
		if ( $only_pos ) {
			$joins      .= " INNER JOIN {$wpdb->postmeta} via ON via.post_id = p.ID AND via.meta_key = '_created_via' AND via.meta_value = %s";
			$join_args[] = DOX_POS_VIA;
		}
		if ( '' !== $currency ) {
			$base_cur = function_exists( 'dox_pos_base_currency' ) ? dox_pos_base_currency() : strtoupper( (string) get_woocommerce_currency() );
			if ( strtoupper( $currency ) === $base_cur ) {
				$joins       .= " LEFT JOIN {$wpdb->postmeta} cur ON cur.post_id = p.ID AND cur.meta_key = '_order_currency'";
				$where       .= " AND ( cur.meta_id IS NULL OR cur.meta_value = '' OR cur.meta_value = %s )";
				$where_args[] = $currency;
			} else {
				$joins      .= " INNER JOIN {$wpdb->postmeta} cur ON cur.post_id = p.ID AND cur.meta_key = '_order_currency' AND cur.meta_value = %s";
				$join_args[] = $currency;
			}
		}
		$args = array_merge( $join_args, $where_args );
		$sql  = "SELECT DISTINCT r.ID AS id, r.post_parent AS parent_id FROM {$wpdb->posts} r {$joins} WHERE {$where} ORDER BY r.post_date_gmt DESC, r.ID DESC";
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	if ( ! $rows ) {
		return array();
	}
	if ( ! dox_pos_hpos_enabled() ) {
		$all_ids = array_values( array_unique( array_merge( array_map( 'intval', array_column( $rows, 'id' ) ), array_map( 'intval', array_column( $rows, 'parent_id' ) ) ) ) );
		_prime_post_caches( $all_ids, false, true );
	}
	$out    = array();
	$seen   = array();
	$titles = function_exists( 'dox_pos_counter_payments' ) ? wp_list_pluck( dox_pos_counter_payments(), 'title' ) : array();
	foreach ( $rows as $row ) {
		$rid = (int) $row['id'];
		if ( isset( $seen[ $rid ] ) ) {
			continue;
		}
		$seen[ $rid ] = true;
		$r            = wc_get_order( $rid );
		if ( ! $r ) {
			continue;
		}
		$amount = abs( (float) $r->get_amount() );
		if ( $amount <= 0 ) {
			continue;
		}
		$parent = wc_get_order( (int) $row['parent_id'] );
		if ( ! $parent instanceof WC_Order ) {
			continue;
		}
		$no_out = 'none' === (string) $r->get_meta( '_dox_pos_refund_method' );
		$out[]  = array(
			'day'    => $r->get_date_created() ? $r->get_date_created()->date_i18n( 'Y-m-d' ) : $range['from'],
			'amount' => $amount,
			// Del cajón, en efectivo; sin salida de dinero, vacío; si no, por la forma de pago con que se pagó.
			'method' => $no_out ? '' : dox_pos_refund_method_title( $r, $parent, $titles ),
			'no_out' => $no_out,
			'parts'  => $no_out ? array() : dox_pos_refund_split_parts( $r, $parent, $amount, $titles ),
			'order'  => $parent->get_order_number(),
		);
	}
	return $out;
}

/**
 * Un pago repartido que se devolvió entero por donde entró: cuánto sale de cada forma de pago. De una devolución parcial
 * no se sabe por cuál salió, y va con el nombre de todas. Las del Mostrador quedan como estaban: el cierre de su caja solo
 * descuenta del cajón lo que se devolvió en efectivo, y la caja del día tiene que decir lo mismo.
 *
 * @param WC_Order_Refund $refund La devolución.
 * @param WC_Order        $parent Su pedido.
 * @param float           $amount Lo devuelto.
 * @param array           $titles Mapa clave => título.
 * @return array<string,float> Nombre => importe. Vacío si no aplica.
 */
function dox_pos_refund_split_parts( $refund, $parent, $amount, $titles ) {
	if ( 'dox_pos_split' !== $parent->get_payment_method() || $parent->get_meta( '_dox_pos_shift' ) || ! in_array( (string) $refund->get_meta( '_dox_pos_refund_method' ), array( '', 'original' ), true ) ) {
		return array();
	}
	$out   = array();
	$parts = $parent->get_meta( '_dox_pos_payments' );
	foreach ( is_array( $parts ) ? $parts : array() as $p ) {
		$name         = $titles[ (string) ( $p['key'] ?? '' ) ] ?? (string) ( $p['title'] ?? '' );
		$out[ $name ] = ( $out[ $name ] ?? 0.0 ) + (float) ( $p['amount'] ?? 0 );
	}
	return abs( array_sum( $out ) - $amount ) <= 0.02 ? $out : array();
}

/**
 * Con qué salió el dinero de una devolución: del cajón en efectivo, por la forma de pago que eligió la
 * tienda (los abonos devueltos de un apartado) o, si no consta, por la que se pagó el pedido.
 */
function dox_pos_refund_method_title( $refund, $parent, $titles ) {
	$m = (string) $refund->get_meta( '_dox_pos_refund_method' );
	if ( 'none' === $m ) {
		return '';
	}
	if ( 'efectivo' === $m ) {
		return $titles['efectivo'] ?? __( 'Cash', 'dox-pos' );
	}
	$methods = function_exists( 'dox_pos_payment_methods' ) ? dox_pos_payment_methods() : array();
	if ( '' !== $m && isset( $methods[ $m ] ) ) {
		return $methods[ $m ]['title'];
	}
	// Si el pedido se pagó dividido (ej. Efectivo + Tarjeta) y se devuelve por el medio original, intentamos atribuirlo al tramo no efectivo cuando es único.
	if ( 'dox_pos_split' === $parent->get_payment_method() ) {
		$parts = $parent->get_meta( '_dox_pos_payments' );
		if ( is_array( $parts ) && $parts ) {
			$non_cash = array_values( array_filter( $parts, fn( $p ) => is_array( $p ) && (float) ( $p['amount'] ?? 0 ) > 0 && 'efectivo' !== (string) ( $p['key'] ?? '' ) ) );
			if ( 1 === count( $non_cash ) ) {
				$k = (string) ( $non_cash[0]['key'] ?? '' );
				return $titles[ $k ] ?? ( (string) ( $non_cash[0]['title'] ?? '' ) ?: $parent->get_payment_method_title() );
			}
		}
	}
	return $parent->get_payment_method_title();
}

/**
 * Acredita en Caja diaria el dinero realmente cobrado en un pedido, desglosando pagos divididos del Mostrador.
 *
 * @param WC_Order $o       El pedido.
 * @param float    $total   Monto total cobrado del pedido.
 * @param array    $titles  Mapa clave => título de medios del Mostrador.
 * @param array    $day_row Fila del día por referencia.
 * @param array    $methods Totales por forma de pago por referencia.
 * @param array    $t       Totales del periodo por referencia.
 */
function dox_pos_history_credit_inflow( $o, $total, $titles, &$day_row, &$methods, &$t ) {
	if ( abs( $total ) <= 0.00001 ) {
		return;
	}
	$day_row['cashed'] += $total;
	$t['cashed']       += $total;
	$parts              = $o->get_meta( '_dox_pos_payments' );
	if ( is_array( $parts ) && $parts ) {
		$sum   = 0.0;
		$valid = array();
		foreach ( $parts as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$amt = (float) ( $p['amount'] ?? 0 );
			if ( $amt <= 0.00001 ) {
				continue;
			}
			$k       = (string) ( $p['key'] ?? '' );
			$label   = $titles[ $k ] ?? ( (string) ( $p['title'] ?? '' ) ?: __( 'No payment method', 'dox-pos' ) );
			$valid[] = array( 'name' => $label, 'amount' => $amt );
			$sum    += $amt;
		}
		if ( $valid && abs( $sum - $total ) <= 0.02 ) {
			foreach ( $valid as $vp ) {
				$m                        = $vp['name'];
				$day_row['methods'][ $m ] = ( $day_row['methods'][ $m ] ?? 0 ) + $vp['amount'];
				if ( ! isset( $methods[ $m ] ) ) {
					$methods[ $m ] = array( 'name' => $m, 'n' => 0, 'total' => 0.0 );
				}
				$methods[ $m ]['n']++;
				$methods[ $m ]['total'] += $vp['amount'];
			}
			return;
		}
	}
	$pm                       = $o->get_payment_method_title();
	$m                        = $pm ? $pm : __( 'No payment method', 'dox-pos' );
	$day_row['methods'][ $m ] = ( $day_row['methods'][ $m ] ?? 0 ) + $total;
	if ( ! isset( $methods[ $m ] ) ) {
		$methods[ $m ] = array( 'name' => $m, 'n' => 0, 'total' => 0.0 );
	}
	$methods[ $m ]['n']++;
	$methods[ $m ]['total'] += $total;
}

/**
 * Las ventas del periodo: totales, el reparto por canal, forma de pago, vendedora y día, y la lista.
 *
 * @param string $from          AAAA-MM-DD.
 * @param string $to            AAAA-MM-DD.
 * @param int    $seller        Solo las de esta persona (0 = todas).
 * @param int    $limit         Cuántos pedidos van en la lista (0 = todos, para el Excel).
 * @param bool   $include_items False cuando solo se necesitan totales/desgloses (Panel): evita formatear cada pedido.
 * @return array
 */
function dox_pos_history_sales( $from, $to, $seller = 0, $limit = 300, $include_items = true ) {
	$range     = dox_pos_history_range( $from, $to );
	$order_ids = dox_pos_history_order_ids( $range, $seller );
	$see       = dox_pos_can_see_costs(); // El costo y la ganancia: solo para quien administra.
	$losses    = dox_pos_can_see_losses(); // Las pérdidas anotadas en los pedidos: también solo para quien administra.
	// sold: lo vendido, ya sin lo devuelto en dinero (incluye envío). shipping: el envío que quedó en esas ventas
	// (descontando envíos devueltos y acotado a lo que quedó de cada pedido). net_sales: sold - shipping.
	// credit_used: lo que se pagó con saldo a favor (no suma: contó cuando entró como abono o cuando se pagó la
	// venta devuelta). deposits: lo que entró como abono.
	$t         = array( 'orders' => 0, 'split_n' => 0, 'units' => 0, 'sold' => 0.0, 'net_sales' => 0.0, 'shipping' => 0.0, 'avg' => 0.0, 'pending_n' => 0, 'pending' => 0.0, 'cancelled_n' => 0, 'refunded' => 0.0, 'refunded_no_out' => 0.0, 'credit_used' => 0.0, 'deposits' => 0.0 );
	if ( $see ) {
		// La ganancia suma solo las ventas con el costo de todas sus líneas; las que no lo tienen se cuentan aparte.
		$t += array( 'cost' => 0.0, 'profit' => 0.0, 'revenue' => 0.0, 'margin' => null, 'profit_n' => 0, 'no_cost_n' => 0 );
	}
	if ( $losses ) {
		$t += array( 'loss' => 0.0, 'loss_n' => 0, 'writeoff' => 0.0, 'writeoff_n' => 0, 'writeoff_units' => 0, 'writeoff_unknown' => 0, 'losses_total' => 0.0 );
	}
	$by  = array( 'channel' => array(), 'payment' => array(), 'seller' => array(), 'day' => array() );
	$add = function ( &$arr, $key, $total, $units, $profit = null, $shipping = 0.0, $net_sales = 0.0 ) {
		$key = '' === (string) $key ? __( 'No data', 'dox-pos' ) : (string) $key;
		if ( ! isset( $arr[ $key ] ) ) {
			$arr[ $key ] = array( 'name' => $key, 'n' => 0, 'units' => 0, 'total' => 0.0, 'net_sales' => 0.0, 'shipping' => 0.0, 'profit' => 0.0 );
		}
		$arr[ $key ]['n']++;
		$arr[ $key ]['units']     += $units;
		$arr[ $key ]['total']     += $total;
		$arr[ $key ]['net_sales'] += $net_sales;
		$arr[ $key ]['shipping']  += $shipping;
		if ( null !== $profit ) {
			$arr[ $key ]['profit'] += $profit;
		}
	};
	$items = array();
	$count = 0;
	dox_pos_history_each_order(
		$order_ids,
		function ( $o ) use ( $range, $see, $losses, $limit, $include_items, &$t, &$by, &$items, &$count, $add ) {
			$count++;
			$need_item = $include_items && ( ! $limit || count( $items ) < $limit );
			$status    = $o->get_status();
			$sale_dt   = dox_pos_order_sale_date( $o );
			$day       = $sale_dt ? $sale_dt->date_i18n( 'Y-m-d' ) : $range['from'];
			$is_sold   = in_array( $status, DOX_POS_SOLD, true );
			$is_open   = ! $is_sold && in_array( $status, DOX_POS_OPEN, true );

			if ( $need_item ) {
				$f          = dox_pos_format_order( $o );
				$f['units'] = dox_pos_order_units( $o );
				$f['day']   = $day;
				$total      = $f['total'];
				$refunded   = $f['refunded'];
				$units      = $f['units'];
				$credit     = $f['credit_used'];
				$deposit    = $f['deposit'];
				$channel    = $f['channel'];
				$payment    = $f['payment'];
				$seller_key = $f['seller'] ? $f['seller'] : ( 'caja' === $f['origin'] ? '' : $f['origin_label'] );
			} else {
				$f        = null;
				$total    = (float) $o->get_total();
				$refunded = $is_sold ? (float) $o->get_total_refunded() : 0.0;
				$units    = $is_sold ? dox_pos_order_units( $o ) : 0;
				$credit   = $is_sold ? dox_pos_order_credit_used( $o ) : 0.0;
				$deposit  = $is_sold ? dox_pos_order_deposit( $o ) : 0.0;
				if ( $is_sold ) {
					$origin     = dox_pos_order_origin( $o );
					$caja       = 'caja' === $origin;
					$orig_label = dox_pos_origin_label( $origin );
					$channel    = $caja ? $o->get_meta( '_dox_pos_channel' ) : $orig_label;
					$payment    = $o->get_payment_method_title();
					$sel_name   = $o->get_meta( '_dox_pos_seller_name' );
					$seller_key = $sel_name ? $sel_name : ( $caja ? '' : $orig_label );
				} else {
					$channel    = '';
					$payment    = '';
					$seller_key = '';
				}
			}

			$pr = null;
			if ( $see && ( $is_sold || $need_item ) ) {
				$pr = dox_pos_order_profit( $o );
				if ( $need_item ) {
					$f['cost']         = $pr['cost'];
					$f['profit']       = $pr['profit'];
					$f['margin']       = null === $pr['profit'] ? null : dox_pos_margin( $pr['profit'], $pr['revenue'] );
					$f['cost_missing'] = $pr['missing']; // Líneas sin costo: con alguna, la ganancia de esa venta no se sabe.
				}
			}
			$loss = 0.0;
			if ( $losses && ( $is_sold || 'refunded' === $status || $need_item ) ) {
				$loss = dox_pos_order_loss( $o );
				if ( $need_item ) {
					$f['loss']      = $loss;
					$f['loss_note'] = (string) $o->get_meta( '_dox_pos_loss_note' );
				}
			}
			$net        = round( $total - $refunded, 2 ); // Lo que quedó de la venta después de lo devuelto en dinero.
			$ship_gross = (float) $o->get_shipping_total() + (float) $o->get_shipping_tax();
			$shipping   = null;
			$net_sales  = null;
			if ( $is_sold ) {
				$ship_ref = 0.0;
				if ( $refunded > 0 ) {
					foreach ( $o->get_refunds() as $ref ) {
						$rm = (string) $ref->get_meta( '_dox_pos_refund_method' );
						if ( 'none' === $rm ) {
							$t['refunded_no_out'] += abs( (float) $ref->get_amount() );
						}
						// Mismo criterio que $refunded: solo devoluciones con importe en dinero (nunca a saldo).
						if ( $ship_gross > 0 && 'saldo' !== $rm && abs( (float) $ref->get_amount() ) > 0 ) {
							$ship_ref += abs( (float) $ref->get_shipping_total() ) + abs( (float) $ref->get_shipping_tax() );
						}
					}
				}
				// El envío dentro de lo vendido ($net): acotado a $net para que net_sales + shipping === net
				// incluso si el pedido se pagó en parte con saldo a favor o un reembolso manual no marcó la línea de envío.
				$shipping  = min( max( 0.0, $net ), max( 0.0, round( $ship_gross - $ship_ref, 2 ) ) );
				$net_sales = round( $net - $shipping, 2 );
			}
			if ( $need_item ) {
				$f['net']       = $net;
				$f['shipping']  = $shipping;
				$f['net_sales'] = $net_sales;
			}
			if ( $is_sold ) {
				$t['orders']++;
				$t['units']     += $units;
				$t['sold']      += $net;
				$t['shipping']  += $shipping;
				$t['net_sales'] += $net_sales;
				$t['refunded']  += $refunded;
				$t['credit_used'] += $credit;
				$t['deposits']    += $deposit;
				if ( $losses && $loss > 0 ) {
					$t['loss'] += $loss;
					$t['loss_n']++;
				}
				$profit = null;
				if ( $pr ) {
					if ( null !== $pr['profit'] ) {
						$t['cost']    += $pr['cost'];
						$t['profit']  += $pr['profit'];
						$t['revenue'] += $pr['revenue'];
						$t['profit_n']++;
						$profit = $pr['profit'];
					} else {
						$t['no_cost_n']++;
					}
				}
				$add( $by['channel'], $channel, $net, $units, $profit, $shipping, $net_sales );
				// Un pago repartido cuenta en cada forma de pago, con la parte que entró por ella.
				$parts = dox_pos_order_split_parts( $o );
				$whole = array_sum( array_column( $parts, 'amount' ) );
				$left  = array( $net, $profit, $shipping, $net_sales );
				foreach ( $parts as $i => $p ) {
					$last  = count( $parts ) - 1 === $i;
					$share = array_map( fn( $v ) => null === $v ? null : round( $v * $p['amount'] / $whole, 2 ), array( $net, $profit, $shipping, $net_sales ) );
					$share = $last ? $left : $share; // La última se lleva lo que queda, para que sume justo.
					$left  = array_map( fn( $v, $s ) => null === $v ? null : round( $v - $s, 2 ), $left, $share );
					$add( $by['payment'], $p['title'], $share[0], $units, $share[1], $share[2], $share[3] );
				}
				if ( $parts ) {
					$t['split_n']++;
				} else {
					$add( $by['payment'], $payment, $net, $units, $profit, $shipping, $net_sales );
				}
				$add( $by['seller'], $seller_key, $net, $units, $profit, $shipping, $net_sales );
				$add( $by['day'], $day, $net, $units, $profit, $shipping, $net_sales );
			} elseif ( $is_open ) {
				$t['pending_n']++;
				$t['pending'] += $total;
			} elseif ( 'refunded' === $status ) {
				$t['cancelled_n']++;
				// Si un pedido devuelto 100 % tenía pérdida anotada, resta de la ganancia igual que en Caja del día y Rendimiento.
				if ( $losses && $loss > 0 ) {
					$t['loss'] += $loss;
					$t['loss_n']++;
					if ( $see ) {
						$t['profit'] -= $loss;
						if ( ! isset( $by['day'][ $day ] ) ) {
							$by['day'][ $day ] = array( 'name' => $day, 'n' => 0, 'units' => 0, 'total' => 0.0, 'net_sales' => 0.0, 'shipping' => 0.0, 'profit' => 0.0 );
						}
						$by['day'][ $day ]['profit'] -= $loss;
					}
				}
			} else {
				$t['cancelled_n']++;
			}
			if ( $need_item ) {
				$items[] = $f;
			}
		}
	);
	$t['sold']            = round( $t['sold'], 2 );
	$t['shipping']        = round( $t['shipping'], 2 );
	$t['net_sales']       = round( $t['net_sales'], 2 );
	$t['refunded']        = round( $t['refunded'], 2 );
	$t['refunded_no_out'] = round( $t['refunded_no_out'], 2 );
	$t['credit_used']     = round( $t['credit_used'], 2 );
	$t['deposits']        = round( $t['deposits'], 2 );
	$t['pending']         = round( $t['pending'], 2 );
	$t['avg']             = $t['orders'] ? round( $t['sold'] / $t['orders'], 2 ) : 0.0;
	$writeoffs = array();
	if ( $losses ) {
		$t['loss'] = round( $t['loss'], 2 );
		if ( ! $seller && function_exists( 'dox_pos_writeoffs_report' ) ) {
			$wo                    = dox_pos_writeoffs_report( $range['from'], $range['to'], $include_items, $limit );
			$t['writeoff']         = $wo['totals']['value'];
			$t['writeoff_n']       = $wo['totals']['count'];
			$t['writeoff_units']   = $wo['totals']['units'];
			$t['writeoff_unknown'] = $wo['totals']['unknown'];
			if ( $include_items ) {
				$writeoffs = $wo['items'];
			}
			// Las bajas con valor restan de la ganancia del periodo y de su día, igual que las pérdidas de pedidos.
			if ( $see ) {
				foreach ( $wo['by_day'] as $day => $w ) {
					if ( $w['value'] > 0 ) {
						$t['profit'] -= $w['value'];
						if ( ! isset( $by['day'][ $day ] ) ) {
							$by['day'][ $day ] = array( 'name' => $day, 'n' => 0, 'units' => 0, 'total' => 0.0, 'net_sales' => 0.0, 'shipping' => 0.0, 'profit' => 0.0 );
						}
						$by['day'][ $day ]['profit'] -= $w['value'];
					}
				}
			}
		}
		$t['losses_total'] = round( $t['loss'] + $t['writeoff'], 2 );
	}
	if ( $see ) {
		$t['cost']    = round( $t['cost'], 2 );
		$t['profit']  = round( $t['profit'], 2 );
		$t['revenue'] = round( $t['revenue'], 2 );
		$t['margin']  = dox_pos_margin( $t['profit'], $t['revenue'] );
	}
	foreach ( $by as &$group ) {
		foreach ( $group as &$row ) {
			$row['total']     = round( $row['total'], 2 );
			$row['shipping']  = round( $row['shipping'], 2 );
			$row['net_sales'] = round( $row['net_sales'], 2 );
			$row['profit']    = round( $row['profit'], 2 );
		}
	}
	unset( $group, $row );
	$desc = fn( $a, $b ) => $b['total'] <=> $a['total'];
	usort( $by['channel'], $desc );
	usort( $by['payment'], $desc );
	usort( $by['seller'], $desc );
	ksort( $by['day'] );
	return array(
		'from'       => $range['from'],
		'to'         => $range['to'],
		'totals'     => $t,
		'by_channel' => array_values( $by['channel'] ),
		'by_payment' => array_values( $by['payment'] ),
		'by_seller'  => array_values( $by['seller'] ),
		'by_day'     => array_values( $by['day'] ),
		'items'      => $items,
		'count'      => $count,
		'writeoffs'  => $writeoffs,
		'costs'      => $see,
		'losses'     => $losses,
	);
}

/**
 * La caja: cuánto entró cada día y por qué forma de pago, lo que está por cobrar (contraentregas
 * en camino) y lo apartado sin pagar. Un contraentrega cuenta como cobrado al marcarlo entregado.
 *
 * @param string    $from              AAAA-MM-DD.
 * @param string    $to                AAAA-MM-DD.
 * @param bool      $include_pending   False cuando solo se necesitan totales (Panel): evita formatear pedidos pendientes.
 * @param bool|null $include_writeoffs Si incluye el listado de bajas (por defecto igual a $include_pending).
 * @param int       $writeoff_limit    Tope de bajas individuales (0 = todas, para Excel).
 * @return array
 */
function dox_pos_history_cash( $from, $to, $include_pending = true, $include_writeoffs = null, $writeoff_limit = 300 ) {
	if ( null === $include_writeoffs ) {
		$include_writeoffs = $include_pending;
	}
	$range     = dox_pos_history_range( $from, $to );
	$order_ids = dox_pos_history_order_ids( $range );
	$see       = dox_pos_can_see_costs();
	$losses    = dox_pos_can_see_losses();
	$days      = array();
	$methods   = array();
	$t         = array( 'orders' => 0, 'sold' => 0.0, 'cashed' => 0.0, 'cod' => 0.0, 'cod_n' => 0, 'holds' => 0.0, 'holds_n' => 0, 'refunded' => 0.0, 'refunds_n' => 0, 'refunded_no_out' => 0.0, 'refunds_no_out_n' => 0 );
	if ( $see ) {
		$t += array( 'cost' => 0.0, 'profit' => 0.0, 'no_cost_n' => 0 ); // La ganancia del día, con las ventas que tienen costo completo.
	}
	if ( $losses ) {
		$t += array( 'loss' => 0.0, 'writeoff' => 0.0, 'writeoff_n' => 0, 'writeoff_units' => 0, 'writeoff_unknown' => 0, 'losses_total' => 0.0 ); // Las pérdidas anotadas en las ventas del periodo, y lo dado de baja del inventario.
	}
	$pending = array();
	$titles  = function_exists( 'dox_pos_counter_payments' ) ? wp_list_pluck( dox_pos_counter_payments(), 'title' ) : array();
	dox_pos_history_each_order(
		$order_ids,
		function ( $o ) use ( $range, $see, $losses, $include_pending, $titles, &$days, &$methods, &$t, &$pending ) {
			$sale_dt = dox_pos_order_sale_date( $o );
			$day     = $sale_dt ? $sale_dt->date_i18n( 'Y-m-d' ) : $range['from'];
			$status  = $o->get_status();
			$total   = (float) $o->get_total();
			if ( ! isset( $days[ $day ] ) ) {
				$days[ $day ] = array( 'day' => $day, 'n' => 0, 'sold' => 0.0, 'cashed' => 0.0, 'methods' => array(), 'cod' => 0.0, 'holds' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'loss' => 0.0, 'writeoff' => 0.0, 'writeoff_units' => 0, 'writeoff_unknown' => 0, 'losses_total' => 0.0, 'refunded' => 0.0 );
			}
			if ( in_array( $status, DOX_POS_SOLD, true ) ) {
				$days[ $day ]['n']++;
				$days[ $day ]['sold'] += $total;
				$t['orders']++;
				$t['sold'] += $total;
				if ( $see ) {
					$pr = dox_pos_order_profit( $o );
					if ( null !== $pr['profit'] ) {
						$days[ $day ]['cost']   += $pr['cost'];
						$days[ $day ]['profit'] += $pr['profit'];
						$t['cost']              += $pr['cost'];
						$t['profit']            += $pr['profit'];
					} else {
						$t['no_cost_n']++;
					}
				}
				if ( $losses ) {
					$loss                  = dox_pos_order_loss( $o );
					$days[ $day ]['loss'] += $loss;
					$t['loss']            += $loss;
				}
				$is_cod = 'cod' === $o->get_payment_method();
				if ( $is_cod && 'completed' !== $status ) {
					$days[ $day ]['cod'] += $total;
					$t['cod']            += $total;
					$t['cod_n']++;
					if ( $include_pending && count( $pending ) < 200 ) {
						$f         = dox_pos_format_order( $o );
						$f['kind'] = 'cod';
						$pending[] = $f;
					}
				} elseif ( abs( $total ) > 0.00001 ) { // Pagada entera con saldo a favor: no entró dinero por ninguna forma de pago.
					dox_pos_history_credit_inflow( $o, $total, $titles, $days[ $day ], $methods, $t );
				}
			} elseif ( 'refunded' === $status ) {
				// Una venta devuelta entera en dinero pasó a wc-refunded: el dinero que entró en su día sigue contando
				// (topado a lo realmente reembolsado por si en WC Admin se cambió a refunded con devolución parcial) para que el neto sea 0.
				$ref_amt = (float) $o->get_total_refunded();
				if ( $ref_amt > 0 && abs( $total ) > 0.00001 ) {
					dox_pos_history_credit_inflow( $o, min( $total, $ref_amt ), $titles, $days[ $day ], $methods, $t );
				}
				$loss = dox_pos_order_loss( $o );
				if ( $loss > 0 ) {
					if ( $losses ) {
						$days[ $day ]['loss'] += $loss;
						$t['loss']            += $loss;
					}
					if ( $see ) {
						$days[ $day ]['profit'] -= $loss;
						$t['profit']            -= $loss;
					}
				}
			} elseif ( in_array( $status, DOX_POS_OPEN, true ) ) {
				$days[ $day ]['holds'] += $total;
				$t['holds']            += $total;
				$t['holds_n']++;
				if ( $include_pending && count( $pending ) < 200 ) {
					$f         = dox_pos_format_order( $o );
					$f['kind'] = 'hold';
					$pending[] = $f;
				}
			}
		}
	);
	// Lo devuelto en dinero sale de la caja el día que se devolvió, por la forma de pago con que sale.
	// Los ajustes sin salida de dinero ('none', nunca se cobró) se cuentan aparte y no entran al desglose por forma de pago.
	foreach ( dox_pos_history_refunds( $range ) as $r ) {
		if ( ! empty( $r['no_out'] ) ) {
			$t['refunded_no_out'] += $r['amount'];
			$t['refunds_no_out_n']++;
			continue;
		}
		$day = $r['day'];
		if ( ! isset( $days[ $day ] ) ) {
			$days[ $day ] = array( 'day' => $day, 'n' => 0, 'sold' => 0.0, 'cashed' => 0.0, 'methods' => array(), 'cod' => 0.0, 'holds' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'loss' => 0.0, 'writeoff' => 0.0, 'writeoff_units' => 0, 'writeoff_unknown' => 0, 'losses_total' => 0.0, 'refunded' => 0.0 );
		}
		$m                              = '' !== $r['method'] ? $r['method'] : __( 'No payment method', 'dox-pos' );
		$days[ $day ]['refunded']      += $r['amount'];
		$days[ $day ]['cashed']        -= $r['amount'];
		$t['cashed']                   -= $r['amount'];
		$t['refunded']                 += $r['amount'];
		$t['refunds_n']++;
		foreach ( $r['parts'] ? $r['parts'] : array( $m => $r['amount'] ) as $name => $out ) {
			$days[ $day ]['methods'][ $name ] = ( $days[ $day ]['methods'][ $name ] ?? 0 ) - $out;
			if ( ! isset( $methods[ $name ] ) ) {
				$methods[ $name ] = array( 'name' => (string) $name, 'n' => 0, 'total' => 0.0 );
			}
			$methods[ $name ]['total'] -= $out;
		}
	}
	// Lo dado de baja (dañado, perdido): sale del kardex, al costo/valor registrado en cada unidad.
	$writeoffs = array();
	if ( $losses && function_exists( 'dox_pos_writeoffs_report' ) ) {
		$wo_rep    = dox_pos_writeoffs_report( $range['from'], $range['to'], (bool) $include_writeoffs, $include_writeoffs ? (int) $writeoff_limit : 0 );
		$writeoffs = $include_writeoffs ? $wo_rep['items'] : array();
		foreach ( $wo_rep['by_day'] as $day => $w ) {
			if ( ! isset( $days[ $day ] ) ) {
				$days[ $day ] = array( 'day' => $day, 'n' => 0, 'sold' => 0.0, 'cashed' => 0.0, 'methods' => array(), 'cod' => 0.0, 'holds' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'loss' => 0.0, 'writeoff' => 0.0, 'writeoff_units' => 0, 'writeoff_unknown' => 0, 'losses_total' => 0.0, 'refunded' => 0.0 );
			}
			$days[ $day ]['writeoff']         += $w['value'];
			$days[ $day ]['writeoff_units']   += $w['units'];
			$days[ $day ]['writeoff_unknown'] += $w['unknown'];
			$t['writeoff']                    += $w['value'];
			$t['writeoff_n']                  += $w['count'];
			$t['writeoff_units']              += $w['units'];
			$t['writeoff_unknown']            += $w['unknown'];
			if ( $see && $w['value'] > 0 ) {
				$days[ $day ]['profit'] -= $w['value'];
				$t['profit']            -= $w['value'];
			}
		}
	}
	foreach ( $days as &$drow ) {
		$drow['cost']         = round( $drow['cost'], 2 );
		$drow['profit']       = round( $drow['profit'], 2 );
		$drow['loss']         = round( $drow['loss'], 2 );
		$drow['writeoff']     = round( $drow['writeoff'], 2 );
		$drow['losses_total'] = round( $drow['loss'] + $drow['writeoff'], 2 );
	}
	unset( $drow );
	if ( $see ) {
		$t['cost']   = round( $t['cost'], 2 );
		$t['profit'] = round( $t['profit'], 2 );
	}
	if ( $losses ) {
		$t['loss']         = round( $t['loss'], 2 );
		$t['writeoff']     = round( $t['writeoff'], 2 );
		$t['losses_total'] = round( $t['loss'] + $t['writeoff'], 2 );
	}
	$days = array_filter( $days, fn( $d ) => $d['n'] || abs( $d['cashed'] ) > 0.00001 || $d['holds'] > 0 || $d['refunded'] > 0 || $d['loss'] > 0 || $d['writeoff'] > 0 || $d['writeoff_units'] > 0 );
	ksort( $days );
	usort( $methods, fn( $a, $b ) => $b['total'] <=> $a['total'] );
	return array(
		'from'          => $range['from'],
		'to'            => $range['to'],
		'totals'        => $t,
		'methods'       => array_column( $methods, 'name' ),
		'method_totals' => array_values( $methods ),
		'days'          => array_values( $days ),
		'pending'       => array_slice( $pending, 0, 200 ),
		'writeoffs'     => $writeoffs,
		'costs'         => $see,
		'losses'        => $losses,
	);
}

/**
 * Los movimientos del kardex en el periodo, con filtros: lo escrito (producto o código), un
 * producto, un tipo de motivo; por páginas, los más recientes primero. Y el resumen: cuántas
 * unidades entraron y salieron, por motivo.
 *
 * @param array $a from, to, q, product, kind, page, per.
 * @return array
 */
function dox_pos_history_stock( $a ) {
	global $wpdb;
	$range = dox_pos_history_range( $a['from'] ?? '', $a['to'] ?? '' );
	$where = array( 'created_at BETWEEN %s AND %s' );
	$args  = array( $range['from'] . ' 00:00:00', $range['to'] . ' 23:59:59' );
	$q     = trim( (string) ( $a['q'] ?? '' ) );
	if ( '' !== $q ) {
		$like    = '%' . $wpdb->esc_like( $q ) . '%';
		$where[] = '( name LIKE %s OR sku LIKE %s )';
		$args[]  = $like;
		$args[]  = $like;
	}
	$pid = (int) ( $a['product'] ?? 0 );
	if ( $pid ) {
		$where[] = 'product_id = %d';
		$args[]  = $pid;
	}
	$kinds = dox_pos_stock_kinds();
	$kind  = (string) ( $a['kind'] ?? '' );
	if ( isset( $kinds[ $kind ] ) ) {
		$where[] = 'reason IN (' . implode( ',', array_fill( 0, count( $kinds[ $kind ] ), '%s' ) ) . ')';
		$args    = array_merge( $args, $kinds[ $kind ] );
	}
	$w     = implode( ' AND ', $where );
	$table = dox_pos_stock_log_table();
	$page  = max( 1, (int) ( $a['page'] ?? 1 ) );
	$per   = max( 1, min( 5000, (int) ( $a['per'] ?? 50 ) ) );
	$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$w}", $table, ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Las condiciones son fijas y llevan sus marcadores; el sniff no cuenta los argumentos desempaquetados.
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$w} ORDER BY id DESC LIMIT %d OFFSET %d", $table, ...array_merge( $args, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Las condiciones son fijas y llevan sus marcadores; el sniff no cuenta los argumentos desempaquetados.
	$sum   = $wpdb->get_results( $wpdb->prepare( "SELECT reason, COUNT(*) n, SUM( CASE WHEN delta > 0 THEN delta ELSE 0 END ) entradas, SUM( CASE WHEN delta < 0 THEN -delta ELSE 0 END ) salidas FROM %i WHERE {$w} GROUP BY reason ORDER BY n DESC", $table, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Las condiciones son fijas y llevan sus marcadores; el sniff no cuenta los argumentos desempaquetados.
	$in    = 0;
	$out   = 0;
	$by    = array();
	foreach ( (array) $sum as $s ) {
		$in  += (int) $s['entradas'];
		$out += (int) $s['salidas'];
		$by[] = array( 'reason' => $s['reason'], 'label' => dox_pos_stock_reason_label( $s['reason'] ), 'n' => (int) $s['n'], 'in' => (int) $s['entradas'], 'out' => (int) $s['salidas'] );
	}
	return array(
		'from'          => $range['from'],
		'to'            => $range['to'],
		'items'         => array_map( 'dox_pos_format_stock_row', (array) $rows ),
		'total'         => $total,
		'page'          => $page,
		'pages'         => max( 1, (int) ceil( $total / $per ) ),
		'in'            => $in,
		'out'           => $out,
		'by_reason'     => $by,
		'costs'         => dox_pos_can_see_costs(),
		'losses'        => dox_pos_can_see_losses(),
		'cost_currency' => strtoupper( (string) get_woocommerce_currency() ), // Los costos del kardex se guardan siempre en la moneda base.
	);
}

function dox_pos_format_stock_row( $r ) {
	// El costo por unidad en ese momento (el de compra si fue una entrada; o la pérdida anotada si es una baja, visible para quien ve pérdidas aunque los costos estén apagados).
	$is_wo    = 'writeoff' === (string) $r['reason'];
	$can_unit = $is_wo ? dox_pos_can_see_losses() : dox_pos_can_see_costs();
	$unit     = $can_unit && isset( $r['unit_cost'] ) && null !== $r['unit_cost'] && '' !== $r['unit_cost'] ? (float) $r['unit_cost'] : null;
	$split    = $is_wo && function_exists( 'dox_pos_writeoff_split_note' ) ? dox_pos_writeoff_split_note( (string) $r['note'] ) : null;
	return array(
		'id'           => (int) $r['id'],
		'date'         => mysql2date( 'd/m H:i', $r['created_at'] ),
		'datetime'     => mysql2date( 'd/m/Y H:i', $r['created_at'] ),
		'product_id'   => (int) $r['product_id'],
		'variation_id' => (int) $r['variation_id'],
		'sku'          => (string) $r['sku'],
		'name'         => (string) $r['name'],
		'before'       => null === $r['qty_before'] ? null : (int) $r['qty_before'],
		'after'        => null === $r['qty_after'] ? null : (int) $r['qty_after'],
		'delta'        => (int) $r['delta'],
		'reason'       => (string) $r['reason'],
		'label'        => dox_pos_stock_reason_label( $r['reason'], (int) $r['ref_id'] ),
		'ref'          => (int) $r['ref_id'],
		'user'         => '' !== (string) $r['user_name'] ? (string) $r['user_name'] : ( (int) $r['user_id'] ? '' : __( 'Automatic', 'dox-pos' ) ),
		'note'         => (string) $r['note'],
		'reason_label' => $split ? $split['reason'] : '',
		'note_body'    => $split ? $split['body'] : '',
		'piece_label'  => $split ? $split['piece'] : '',
		'unit_cost'    => $unit,
		'value'        => null === $unit ? null : round( (int) $r['delta'] * $unit, 2 ), // Lo que vale el movimiento al costo.
	);
}

/* =====================================================================
 * En Excel
 * ===================================================================== */

/**
 * Manda uno de los tres informes como .xlsx y termina. Se llama desde
 * /caja/?descargar=ventas|caja|movimientos&desde=&hasta= con la sesión ya comprobada.
 *
 * @param string $what    ventas | caja | movimientos.
 * @param string $from    AAAA-MM-DD.
 * @param string $to      AAAA-MM-DD.
 * @param string $q       Solo movimientos: lo escrito.
 * @param int    $product Solo movimientos: un producto.
 * @param string $kind    Solo movimientos: el tipo de motivo.
 */
function dox_pos_send_history( $what, $from, $to, $q = '', $product = 0, $kind = '' ) {
	dox_pos_big_job();
	$full = dox_pos_history_full();
	if ( ! $full && 'ventas' !== $what ) {
		wp_die( esc_html__( 'That report is for administrators and shop managers.', 'dox-pos' ), '', array( 'response' => 403 ) );
	}
	if ( 'ventas' === $what ) {
		$d    = $full ? dox_pos_history_sales( $from, $to, 0, 0 ) : dox_pos_history_sales( '', '', dox_pos_actor_id(), 0 );
		$file = dox_pos_sales_xlsx( $d );
	} elseif ( 'caja' === $what ) {
		$d    = dox_pos_history_cash( $from, $to, true, true, 0 );
		$file = dox_pos_cash_xlsx( $d );
	} else {
		$d    = dox_pos_history_stock( array( 'from' => $from, 'to' => $to, 'q' => $q, 'product' => $product, 'kind' => $kind, 'page' => 1, 'per' => 5000 ) );
		$file = dox_pos_stock_xlsx( $d );
	}
	$name = sanitize_file_name( $what . '-' . sanitize_title( remove_accents( dox_pos_brand_name() ) ) . '-' . $d['from'] . ( $d['to'] !== $d['from'] ? '-a-' . $d['to'] : '' ) . '.xlsx' );
	dox_pos_send_xlsx( $file, $name );
}

/**
 * Ventas: una hoja con cada pedido y otra con el resumen por día, canal, forma de pago y vendedora.
 */
function dox_pos_sales_xlsx( $d ) {
	$see  = ! empty( $d['costs'] );
	$cols = array(
		array( __( 'Order', 'dox-pos' ), 'number', 'text', 9 ),
		array( __( 'Date', 'dox-pos' ), 'date', 'text', 13 ),
		array( __( 'Customer', 'dox-pos' ), 'customer', 'text', 24 ),
		array( __( 'City', 'dox-pos' ), 'city', 'text', 20 ),
		array( __( 'Products', 'dox-pos' ), 'items', 'text', 44 ),
		array( __( 'Units', 'dox-pos' ), 'units', 'int', 10 ),
		array( __( 'Channel', 'dox-pos' ), 'channel', 'text', 14 ),
		array( __( 'Salesperson', 'dox-pos' ), 'seller', 'text', 18 ),
		array( __( 'Payment', 'dox-pos' ), 'payment', 'text', 16 ),
		array( __( 'Sales (no shipping)', 'dox-pos' ), 'net_sales', 'money', 18 ),
		array( __( 'Shipping', 'dox-pos' ), 'shipping', 'money', 13 ),
		array( __( 'Total', 'dox-pos' ), 'total', 'money', 13 ),
	);
	if ( ! empty( $d['losses'] ) ) { // La pérdida anotada en el pedido, si la hay.
		$cols[] = array( __( 'Loss', 'dox-pos' ), 'loss', 'money', 13 );
	}
	if ( $see ) { // El costo congelado al venderse y lo que dejó; vacío en las ventas sin costo.
		$cols[] = array( __( 'Cost', 'dox-pos' ), 'cost', 'money', 13 );
		$cols[] = array( __( 'Profit', 'dox-pos' ), 'profit', 'money', 13 );
		$cols[] = array( __( 'Margin %', 'dox-pos' ), 'margin', 'int', 10 );
	}
	$cols[] = array( __( 'Status', 'dox-pos' ), 'label', 'text', 18 );
	$rows   = array();
	foreach ( $d['items'] as $p ) {
		$sold        = in_array( $p['status'], array( 'por_enviar', 'enviado', 'entregado' ), true );
		$p['seller'] = $p['seller'] ? $p['seller'] : ( 'caja' === $p['origin'] ? '' : $p['origin_label'] );
		$p['label']  = $p['label'] . ( $p['cod'] && 'entregado' !== $p['status'] && $sold ? ' · ' . __( 'cash on delivery', 'dox-pos' ) : '' );
		// Para los pedidos vendidos usamos el total neto (descontando devoluciones en dinero), igual que la Hoja 2 (Resumen), Unidades, Costo y Ganancia.
		if ( $sold && isset( $p['net'] ) ) {
			$p['total'] = $p['net'];
		}
		if ( ! $sold ) {
			$p['net_sales'] = null; // Una venta anulada o sin pagar no cuenta.
			$p['shipping']  = null;
			if ( $see ) {
				$p['cost']   = null;
				$p['profit'] = null;
				$p['margin'] = null;
			}
		} else {
			$p['net_sales'] = $p['net_sales'] ?? null;
			$p['shipping']  = $p['shipping'] ?? null;
		}
		$rows[] = $p;
	}
	$n      = 1;
	$lines  = dox_pos_xlsx_rows( $cols, $rows, $n );
	$sheet1 = dox_pos_xlsx_sheet( $cols, array( $lines ), $n );

	// Hoja 2: el resumen, en secciones.
	$cols2 = array(
		array( __( 'Day', 'dox-pos' ), 'name', 'text', 26 ),
		array( __( 'Sales', 'dox-pos' ), 'n', 'int', 10 ),
		array( __( 'Units', 'dox-pos' ), 'units', 'int', 10 ),
		array( __( 'Sales (no shipping)', 'dox-pos' ), 'net_sales', 'money', 18 ),
		array( __( 'Shipping', 'dox-pos' ), 'shipping', 'money', 14 ),
		array( __( 'Total', 'dox-pos' ), 'total', 'money', 14 ),
	);
	$sum = array( 'n', 'units', 'net_sales', 'shipping', 'total' );
	if ( $see ) {
		$cols2[] = array( __( 'Profit', 'dox-pos' ), 'profit', 'money', 14 );
		$sum[]   = 'profit';
	}
	$n     = 1;
	$lines = array();
	$t     = $d['totals'];
	$lines[] = dox_pos_xlsx_rows( $cols2, array_map( fn( $x ) => array( 'name' => mysql2date( 'D d/m/Y', $x['name'] . ' 12:00:00' ), 'n' => $x['n'], 'units' => $x['units'], 'net_sales' => $x['net_sales'] ?? 0.0, 'shipping' => $x['shipping'] ?? 0.0, 'total' => $x['total'], 'profit' => $x['profit'] ?? null ), $d['by_day'] ), $n, $sum );
	foreach ( array( 'by_channel' => __( 'Channel', 'dox-pos' ), 'by_payment' => __( 'Payment method', 'dox-pos' ), 'by_seller' => __( 'Salesperson', 'dox-pos' ) ) as $key => $title ) {
		if ( ! $d[ $key ] ) {
			continue;
		}
		$n      += 2;
		$c       = $cols2;
		$c[0][0] = $title;
		$lines[] = dox_pos_xlsx_header( $c, $n );
		// Una venta con el pago repartido sale en varias formas de pago: ahí sumar ventas y unidades la contaría dos veces.
		$lines[] = dox_pos_xlsx_rows( $c, $d[ $key ], $n, 'by_payment' === $key && ! empty( $t['split_n'] ) ? array_values( array_diff( $sum, array( 'n', 'units' ) ) ) : $sum );
	}
	$n      += 2;
	$extra   = array(
		array( 'name' => __( 'Not paid yet (layaways and payments to confirm)', 'dox-pos' ), 'n' => $t['pending_n'], 'units' => null, 'net_sales' => null, 'shipping' => null, 'total' => $t['pending'], 'profit' => null ),
		array( 'name' => __( 'Cancelled orders', 'dox-pos' ), 'n' => $t['cancelled_n'], 'units' => null, 'net_sales' => null, 'shipping' => null, 'total' => null, 'profit' => null ),
	);
	if ( $see ) {
		$extra[] = array( 'name' => __( 'Sales without a complete cost (not counted in the profit)', 'dox-pos' ), 'n' => $t['no_cost_n'], 'units' => null, 'net_sales' => null, 'shipping' => null, 'total' => null, 'profit' => null );
		$extra[] = array( 'name' => __( 'Margin on sales with a cost', 'dox-pos' ), 'n' => null, 'units' => null, 'net_sales' => null, 'shipping' => null, 'total' => null, 'profit' => null === $t['margin'] ? null : $t['margin'] . ' %' );
	}
	if ( ! empty( $d['losses'] ) ) {
		if ( $t['loss'] > 0 ) {
			$extra[] = array( 'name' => __( 'Losses noted on the sales', 'dox-pos' ), 'n' => $t['loss_n'], 'units' => null, 'net_sales' => null, 'shipping' => null, 'total' => $t['loss'], 'profit' => null );
		}
		if ( ( $t['writeoff_n'] ?? 0 ) > 0 ) {
			$extra[] = array( 'name' => __( 'Inventory write-offs (losses)', 'dox-pos' ), 'n' => $t['writeoff_n'], 'units' => $t['writeoff_units'] ?? null, 'net_sales' => null, 'shipping' => null, 'total' => $t['writeoff'] ?? 0.0, 'profit' => null );
		}
		if ( $t['loss'] > 0 && ( $t['writeoff_n'] ?? 0 ) > 0 ) {
			$extra[] = array( 'name' => __( 'Total losses (sales + write-offs)', 'dox-pos' ), 'n' => $t['loss_n'] + $t['writeoff_n'], 'units' => null, 'net_sales' => null, 'shipping' => null, 'total' => $t['losses_total'] ?? round( $t['loss'] + ( $t['writeoff'] ?? 0.0 ), 2 ), 'profit' => null );
		}
	}
	$c       = $cols2;
	$c[0][0] = __( 'Aside', 'dox-pos' );
	if ( $see ) {
		foreach ( $c as &$col ) {
			if ( 'profit' === $col[1] ) {
				$col[2] = 'text'; // El margen va como texto ("43 %").
			}
		}
		unset( $col );
	}
	$lines[] = dox_pos_xlsx_header( $c, $n );
	$lines[] = dox_pos_xlsx_rows( $c, $extra, $n );
	$sheet2  = dox_pos_xlsx_sheet( $cols2, $lines, 1, false, false );

	$sheets = array(
		array( 'name' => __( 'Sales', 'dox-pos' ), 'xml' => $sheet1 ),
		array( 'name' => __( 'Summary', 'dox-pos' ), 'xml' => $sheet2 ),
	);
	if ( ! empty( $d['losses'] ) && ! empty( $d['writeoffs'] ) ) {
		$sheets[] = array( 'name' => __( 'Write-offs', 'dox-pos' ), 'xml' => dox_pos_writeoffs_xlsx_sheet( $d['writeoffs'] ) );
	}
	return dox_pos_xlsx_workbook( $sheets );
}

/**
 * Hoja de bajas de inventario para los Excel de Ventas y Caja del día.
 *
 * @param array $writeoffs Filas de dox_pos_writeoffs_report()['items'].
 * @return string XML de la hoja.
 */
function dox_pos_writeoffs_xlsx_sheet( $writeoffs ) {
	$cols = array(
		array( __( 'Date', 'dox-pos' ), 'datetime', 'text', 18 ),
		array( __( 'Product', 'dox-pos' ), 'name', 'text', 36 ),
		array( __( 'SKU', 'dox-pos' ), 'sku', 'text', 14 ),
		array( __( 'Units', 'dox-pos' ), 'units', 'int', 10 ),
		array( __( 'Loss per unit', 'dox-pos' ), 'unit_cost', 'money', 14 ),
		array( __( 'Total loss', 'dox-pos' ), 'value', 'money', 14 ),
		array( __( 'Note', 'dox-pos' ), 'note', 'text', 34 ),
		array( __( 'Who', 'dox-pos' ), 'user', 'text', 18 ),
	);
	$n   = 1;
	$xml = dox_pos_xlsx_rows( $cols, $writeoffs, $n, array( 'units', 'value' ) );
	return dox_pos_xlsx_sheet( $cols, array( $xml ), max( 1, $writeoffs ? $n - 1 : $n ) );
}

/**
 * La caja: una fila por día con lo vendido, lo cobrado por cada forma de pago, lo que está por
 * cobrar y lo apartado; y una segunda hoja con los pedidos por cobrar.
 */
function dox_pos_cash_xlsx( $d ) {
	$see  = ! empty( $d['costs'] );
	$cols = array(
		array( __( 'Day', 'dox-pos' ), 'day', 'text', 16 ),
		array( __( 'Sales', 'dox-pos' ), 'n', 'int', 9 ),
		array( __( 'Sold', 'dox-pos' ), 'sold', 'money', 14 ),
	);
	$sum = array( 'n', 'sold' );
	if ( $see ) {
		$cols[] = array( __( 'Cost', 'dox-pos' ), 'cost', 'money', 14 );
		$cols[] = array( __( 'Profit', 'dox-pos' ), 'profit', 'money', 14 );
		$sum[]  = 'cost';
		$sum[]  = 'profit';
	}
	if ( ! empty( $d['losses'] ) ) {
		$cols[] = array( __( 'Losses', 'dox-pos' ), 'loss', 'money', 14 );
		$sum[]  = 'loss';
	}
	$cols[] = array( __( 'Collected', 'dox-pos' ), 'cashed', 'money', 14 );
	$sum[]  = 'cashed';
	foreach ( $d['methods'] as $i => $m ) {
		$cols[] = array( $m, 'm' . $i, 'money', 14 );
		$sum[]  = 'm' . $i;
	}
	$cols[] = array( __( 'To collect (cash on delivery)', 'dox-pos' ), 'cod', 'money', 16 );
	$cols[] = array( __( 'Unpaid layaway', 'dox-pos' ), 'holds', 'money', 16 );
	$sum[]  = 'cod';
	$sum[]  = 'holds';
	$rows   = array();
	foreach ( $d['days'] as $r ) {
		$day_loss = $r['losses_total'] ?? ( $r['loss'] ?? 0.0 );
		$row      = array( 'day' => mysql2date( 'D d/m/Y', $r['day'] . ' 12:00:00' ), 'n' => $r['n'], 'sold' => $r['sold'], 'cashed' => $r['cashed'], 'cod' => $r['cod'] ? $r['cod'] : null, 'holds' => $r['holds'] ? $r['holds'] : null, 'cost' => $r['cost'] ?? null, 'profit' => $r['profit'] ?? null, 'loss' => $day_loss > 0 ? $day_loss : null );
		foreach ( $d['methods'] as $i => $m ) {
			$row[ 'm' . $i ] = isset( $r['methods'][ $m ] ) ? $r['methods'][ $m ] : null;
		}
		$rows[] = $row;
	}
	$n      = 1;
	$xml1   = dox_pos_xlsx_rows( $cols, $rows, $n, $sum );
	// La fila Total queda fuera del autoFilter para que ordenar/filtrar en Excel no rompa la fórmula SUM().
	$sheet1 = dox_pos_xlsx_sheet( $cols, array( $xml1 ), max( 1, $rows ? $n - 1 : $n ) );

	$cols2 = array(
		array( __( 'Order', 'dox-pos' ), 'number', 'text', 9 ),
		array( __( 'Date', 'dox-pos' ), 'date', 'text', 13 ),
		array( __( 'Customer', 'dox-pos' ), 'customer', 'text', 24 ),
		array( __( 'Products', 'dox-pos' ), 'items', 'text', 40 ),
		array( __( 'What', 'dox-pos' ), 'kind', 'text', 22 ),
		array( __( 'Status', 'dox-pos' ), 'label', 'text', 18 ),
		array( __( 'Total', 'dox-pos' ), 'total', 'money', 13 ),
	);
	$rows2 = array();
	foreach ( $d['pending'] as $p ) {
		$p['kind'] = 'cod' === $p['kind'] ? __( 'Cash on delivery on its way', 'dox-pos' ) : __( 'Unpaid', 'dox-pos' );
		$rows2[]   = $p;
	}
	$n      = 1;
	$xml2   = dox_pos_xlsx_rows( $cols2, $rows2, $n, array( 'total' ) );
	$sheet2 = dox_pos_xlsx_sheet( $cols2, array( $xml2 ), max( 1, $rows2 ? $n - 1 : $n ) );

	$sheets = array(
		array( 'name' => __( 'Cash', 'dox-pos' ), 'xml' => $sheet1 ),
		array( 'name' => __( 'To collect', 'dox-pos' ), 'xml' => $sheet2 ),
	);
	if ( ! empty( $d['losses'] ) && ! empty( $d['writeoffs'] ) ) {
		$sheets[] = array( 'name' => __( 'Write-offs', 'dox-pos' ), 'xml' => dox_pos_writeoffs_xlsx_sheet( $d['writeoffs'] ) );
	}
	return dox_pos_xlsx_workbook( $sheets );
}

/**
 * Los movimientos: cada fila del kardex, y el resumen por motivo.
 */
function dox_pos_stock_xlsx( $d ) {
	$see  = dox_pos_can_see_costs() || ( dox_pos_can_see_losses() && ! empty( array_filter( (array) ( $d['items'] ?? array() ), fn( $r ) => null !== ( $r['unit_cost'] ?? null ) ) ) );
	$cols = array(
		array( __( 'When', 'dox-pos' ), 'datetime', 'text', 16 ),
		array( __( 'SKU', 'dox-pos' ), 'sku', 'text', 13 ),
		array( __( 'Product', 'dox-pos' ), 'name', 'text', 40, 'url' ), // El nombre lleva a su ficha en la tienda.
		array( __( 'Before', 'dox-pos' ), 'before', 'int', 9 ),
		array( __( 'Change', 'dox-pos' ), 'delta', 'int', 9 ),
		array( __( 'After', 'dox-pos' ), 'after', 'int', 9 ),
	);
	if ( $see ) { // El costo por unidad en ese momento (o la pérdida por unidad en bajas si costos está apagado).
		$cols[] = array( dox_pos_can_see_costs() ? __( 'Unit cost', 'dox-pos' ) : __( 'Loss per unit', 'dox-pos' ), 'unit_cost', 'money', 14 );
		$cols[] = array( __( 'Value', 'dox-pos' ), 'value', 'money', 14 );
	}
	$cols[] = array( __( 'Reason', 'dox-pos' ), 'label', 'text', 24 );
	$cols[] = array( __( 'Who', 'dox-pos' ), 'user', 'text', 18 );
	$cols[] = array( __( 'Note', 'dox-pos' ), 'note', 'text', 24 );
	$items  = $d['items'];
	$urls   = dox_pos_product_urls( array_column( $items, 'product_id' ) );
	foreach ( $items as &$it ) {
		$it['url'] = $urls[ (int) $it['product_id'] ] ?? '';
	}
	unset( $it );
	$n      = 1;
	$links  = array();
	$lines  = dox_pos_xlsx_rows( $cols, $items, $n, array(), $links );
	$sheet1 = dox_pos_xlsx_sheet( $cols, array( $lines ), $n, false, true, $links );
	$cols2  = array(
		array( __( 'Reason', 'dox-pos' ), 'label', 'text', 26 ),
		array( __( 'Movements', 'dox-pos' ), 'n', 'int', 13 ),
		array( __( 'In', 'dox-pos' ), 'in', 'int', 11 ),
		array( __( 'Out', 'dox-pos' ), 'out', 'int', 11 ),
	);
	$n      = 1;
	$xml2   = dox_pos_xlsx_rows( $cols2, $d['by_reason'], $n, array( 'n', 'in', 'out' ) );
	$sheet2 = dox_pos_xlsx_sheet( $cols2, array( $xml2 ), max( 1, ! empty( $d['by_reason'] ) ? $n - 1 : $n ) );
	return dox_pos_xlsx_workbook(
		array(
			array( 'name' => __( 'Movements', 'dox-pos' ), 'xml' => $sheet1, 'links' => $links ),
			array( 'name' => __( 'Summary', 'dox-pos' ), 'xml' => $sheet2 ),
		),
		get_woocommerce_currency() // El costo unitario y el valor del kardex están en la moneda base de la tienda.
	);
}

/* =====================================================================
 * La API
 * ===================================================================== */

/**
 * Ver el historial completo pide, además de la caja, el permiso de la tienda.
 *
 * @return bool|WP_Error
 */
function dox_pos_rest_history_permission() {
	$ok = dox_pos_rest_permission();
	if ( true !== $ok ) {
		return $ok;
	}
	if ( ! dox_pos_history_full() ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'The full history is for administrators and shop managers.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	return true;
}

/**
 * Las ventas: todas para quien ve el historial completo; para el rol Caja, solo las suyas de hoy.
 */
function dox_pos_rest_history_sales( WP_REST_Request $request ) {
	dox_pos_big_job();
	if ( dox_pos_history_full() ) {
		$out = dox_pos_history_sales( (string) $request->get_param( 'from' ), (string) $request->get_param( 'to' ) );
		return rest_ensure_response( apply_filters( 'dox_pos_history_response', $out, 'sales', $request ) );
	}
	return rest_ensure_response( dox_pos_history_sales( '', '', dox_pos_actor_id() ) );
}

function dox_pos_rest_history_cash( WP_REST_Request $request ) {
	dox_pos_big_job();
	$out = dox_pos_history_cash( (string) $request->get_param( 'from' ), (string) $request->get_param( 'to' ) );
	return rest_ensure_response( apply_filters( 'dox_pos_history_response', $out, 'cash', $request ) );
}

function dox_pos_rest_history_stock( WP_REST_Request $request ) {
	dox_pos_big_job();
	return rest_ensure_response(
		dox_pos_history_stock(
			array(
				'from'    => (string) $request->get_param( 'from' ),
				'to'      => (string) $request->get_param( 'to' ),
				'q'       => (string) $request->get_param( 'q' ),
				'product' => (int) $request->get_param( 'product' ),
				'kind'    => (string) $request->get_param( 'kind' ),
				'page'    => (int) $request->get_param( 'page' ),
			)
		)
	);
}
