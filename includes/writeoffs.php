<?php
/**
 * Bajas de inventario: lo que se daña, se pierde o se regala sin haberse vendido. Resta las unidades,
 * queda en el kardex con el motivo y con el costo por unidad en ese momento, y así la pérdida sale de
 * esas mismas filas (no hay otra tabla).
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Los motivos de una baja.
 *
 * @return array<string,string> código => texto.
 */
function dox_pos_writeoff_reasons() {
	return array(
		'damaged' => __( 'Damaged or defective', 'dox-pos' ),
		'lost'    => __( 'Lost or stolen', 'dox-pos' ),
		'gift'    => __( 'Gift or sample', 'dox-pos' ),
		'other'   => __( 'Other', 'dox-pos' ),
	);
}

/**
 * Da de baja unidades: las resta del inventario y las apunta en el kardex como pérdida.
 *
 * @param array $data lines [ [id, qty, cost, real] ], reason (damaged|lost|gift|other), note.
 * @return array|WP_Error units, value (lo perdido, al costo), unknown (líneas sin costo) y las líneas.
 */
function dox_pos_write_off( $data ) {
	global $wpdb;
	if ( ! dox_pos_can_see_losses() ) {
		return new WP_Error( 'dox_pos_permiso', __( 'Only administrators and shop managers can write off stock.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	$reasons = dox_pos_writeoff_reasons();
	$reason  = sanitize_key( $data['reason'] ?? '' );
	if ( ! isset( $reasons[ $reason ] ) ) {
		return new WP_Error( 'dox_pos_motivo', __( 'Choose why they are being written off.', 'dox-pos' ) );
	}
	$ref      = sanitize_text_field( (string) ( $data['ref'] ?? '' ) );
	$ref_lock = '' !== $ref ? 'dox_pos_wo_ref_' . md5( $ref ) : '';
	if ( '' !== $ref_lock && ! (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $ref_lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return new WP_Error( 'dox_pos_ocupado', __( 'This stock write-off is already being recorded. Wait a moment and check Movements.', 'dox-pos' ) );
	}
	$pool_locks = array();
	try {
		// Si la misma baja ya entró (doble clic o reintento tras corte), devolvemos la misma respuesta sin restar dos veces.
		$tkey = '' !== $ref ? 'dox_pos_wo_' . md5( $ref ) : '';
		if ( '' !== $tkey ) {
			$prev = get_transient( $tkey );
			if ( is_array( $prev ) ) {
				return $prev;
			}
		}
		$base_dec  = max( 2, dox_pos_decimals( function_exists( 'dox_pos_base_currency' ) ? dox_pos_base_currency() : '' ) );
		$raw_lines = array();
		$costs     = array(); // El costo por unidad que se escribió a mano, para el kardex.
		$seen      = array();
		foreach ( (array) ( $data['lines'] ?? array() ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$pid       = (int) ( $l['id'] ?? 0 );
			$qty       = (int) ( $l['qty'] ?? 0 );
			$real_want = (int) ( $l['real'] ?? 0 );
			$seen_key  = $pid . ':' . $real_want;
			if ( $pid <= 0 || $qty < 1 || isset( $seen[ $seen_key ] ) ) {
				continue;
			}
			$p = wc_get_product( $pid );
			if ( ! $p ) {
				continue;
			}
			$seen[ $seen_key ] = true;
			$parent       = $p->is_type( 'variation' ) ? wc_get_product( $p->get_parent_id() ) : $p;
			if ( 'trash' === $p->get_status() || ( $parent && 'trash' === $parent->get_status() ) ) {
				return new WP_Error( 'dox_pos_papelera', __( 'That product is in the trash. Restore it first.', 'dox-pos' ) );
			}
			if ( ! $p->managing_stock() ) {
				return new WP_Error( 'dox_pos_sin_control', sprintf( /* translators: %s: product */ __( '%s does not track stock: turn it on in the product first.', 'dox-pos' ), dox_pos_item_name( $p ) ) );
			}
			// Distinguimos tres casos:
			// 1) no_value=true o cost=0 ("0"): la persona dejó la casilla vacía en el modal -> guardar NULL explícito sin caer al costo del producto.
			// 2) cost > 0: valor de pérdida manual.
			// 3) cost omitido o '' sin no_value (clientes antiguos): cae al costo del producto.
			$no_val   = ! empty( $l['no_value'] );
			$has_cost = array_key_exists( 'cost', $l ) && null !== $l['cost'];
			if ( $has_cost && ! is_scalar( $l['cost'] ) ) {
				return new WP_Error( 'dox_pos_valor', __( 'Write a valid loss amount.', 'dox-pos' ), array( 'status' => 400 ) );
			}
			$raw_str = $has_cost ? trim( (string) $l['cost'] ) : '';
			if ( $no_val || ( $has_cost && ( 0 === $l['cost'] || 0.0 === $l['cost'] || '0' === $raw_str ) ) ) {
				$cost          = 0.0; // Centinela interno: 0.0 = "sin valor" explícito -> NULL en kardex.
				$costs[ $pid ] = 0.0;
			} elseif ( '' !== $raw_str ) {
				$parsed = dox_pos_parse_money( $l['cost'] );
				if ( null === $parsed ) {
					return new WP_Error( 'dox_pos_valor', __( 'Write a valid loss amount.', 'dox-pos' ), array( 'status' => 400 ) );
				}
				if ( $parsed < 0 ) {
					return new WP_Error( 'dox_pos_valor', __( 'The loss amount cannot be negative.', 'dox-pos' ), array( 'status' => 400 ) );
				}
				if ( $parsed > 1e9 ) {
					return new WP_Error( 'dox_pos_valor', __( 'The loss amount is too high.', 'dox-pos' ), array( 'status' => 400 ) );
				}
				$cost          = $parsed > 0 ? round( (float) $parsed, $base_dec ) : 0.0;
				$costs[ $pid ] = $cost;
			} else {
				$cost = null; // Omitido: usar el costo del producto si existe.
			}
			$raw_lines[] = array( 'id' => $pid, 'product' => $p, 'qty' => $qty, 'cost' => $cost, 'real_want' => (int) ( $l['real'] ?? 0 ) );
		}
		if ( ! $raw_lines ) {
			return new WP_Error( 'dox_pos_sin_lineas', __( 'There is nothing to record.', 'dox-pos' ) );
		}
		// Candado de bolsas/padres compartidos ANTES de validar y descontar existencias.
		$pool_locks = function_exists( 'dox_pos_pool_lock_names' ) ? dox_pos_pool_lock_names( array_column( $raw_lines, 'product' ) ) : array();
		if ( $pool_locks && ! dox_pos_pool_lock_acquire( $pool_locks, 10 ) ) {
			$pool_locks = array();
			return new WP_Error( 'dox_pos_ocupado', __( 'That stock is being updated on another device. Try again in a moment.', 'dox-pos' ) );
		}
		dox_pos_pool_forget();
		if ( function_exists( 'dox_pos_real_forget' ) ) {
			dox_pos_real_forget();
		}
		$lines      = array();
		$qty_by_pid = array();
		foreach ( $raw_lines as $rl ) {
			clean_post_cache( $rl['id'] );
			if ( $rl['product']->is_type( 'variation' ) && $rl['product']->get_parent_id() ) {
				$rl_pid = (int) $rl['product']->get_parent_id();
				clean_post_cache( $rl_pid );
				if ( function_exists( 'dox_pos_real_size_ids' ) ) {
					foreach ( dox_pos_real_size_ids( $rl_pid ) as $rsid ) {
						clean_post_cache( (int) $rsid );
					}
				}
			}
			$p                        = wc_get_product( $rl['id'] ) ?: $rl['product'];
			$held                     = function_exists( 'wc_get_held_stock_quantity' ) ? (int) wc_get_held_stock_quantity( $p ) : 0;
			$have                     = max( 0, (int) $p->get_stock_quantity() - $held );
			$qty_by_pid[ $rl['id'] ]  = ( $qty_by_pid[ $rl['id'] ] ?? 0 ) + $rl['qty'];
			if ( $qty_by_pid[ $rl['id'] ] > $have ) {
				return new WP_Error( 'dox_pos_no_alcanza', sprintf( /* translators: 1: product, 2: units in stock */ __( '%1$s only has %2$d in stock.', 'dox-pos' ), dox_pos_item_name( $p ), $have ) );
			}
			$rl['product'] = $p;
			$lines[]       = $rl;
		}
		// Si dos tallas de la baja comparten la misma bolsa o el total del producto, su suma no puede superar el stock libre.
		if ( function_exists( 'dox_pos_shared_stock_problem' ) ) {
			$shared_err = dox_pos_shared_stock_problem( $lines, 0, false );
			if ( is_wp_error( $shared_err ) ) {
				return $shared_err;
			}
		}
		$note  = trim( $reasons[ $reason ] . ' · ' . sanitize_text_field( $data['note'] ?? '' ), ' ·' );
		$ctx   = dox_pos_stock_context( 'writeoff', 0, $note, $costs );
		$out   = array();
		$units = 0;
		$value = 0.0;
		$miss  = 0;
		try {
			foreach ( $lines as $l ) {
				// Recargamos cada línea fresca: si dos tallas comparten bolsa en la misma baja, la segunda lee el stock real ya descontado.
				clean_post_cache( $l['id'] );
				if ( $l['product']->is_type( 'variation' ) && $l['product']->get_parent_id() ) {
					$l_pid = (int) $l['product']->get_parent_id();
					clean_post_cache( $l_pid );
					if ( function_exists( 'dox_pos_real_size_ids' ) ) {
						foreach ( dox_pos_real_size_ids( $l_pid ) as $rsid ) {
							clean_post_cache( (int) $rsid );
						}
					}
				}
				dox_pos_pool_forget();
				if ( function_exists( 'dox_pos_real_forget' ) ) {
					dox_pos_real_forget();
				}
				$p       = wc_get_product( $l['id'] ) ?: $l['product'];
				$managed = (int) $p->get_stock_managed_by_id();
				$main_id = function_exists( 'dox_pos_lang_main_id' ) ? (int) dox_pos_lang_main_id( $managed ) : $managed;
				if ( 0.0 === $l['cost'] ) {
					// La persona confirmó sin valor: no caer al costo del producto ni en el toast ni en el kardex.
					$unit     = null;
					$ctx_val  = 0.0;
				} elseif ( null !== $l['cost'] ) {
					$unit    = $l['cost'];
					$ctx_val = $l['cost'];
				} else {
					// Cliente antiguo sin campo de valor: usar el mismo costo (variación o padre en stock compartido) para toast y kardex.
					$unit = dox_pos_product_cost( $p );
					if ( null === $unit && $managed !== $l['id'] ) {
						$mp   = wc_get_product( $managed );
						$unit = $mp ? dox_pos_product_cost( $mp ) : null;
					}
					$ctx_val = null === $unit ? 0.0 : $unit;
				}
				// En stock compartido (padre) o traducciones, el kardex registra bajo $managed/$main_id: propagamos siempre el valor decidido.
				if ( isset( $GLOBALS['dox_pos_stock_ctx'] ) && is_array( $GLOBALS['dox_pos_stock_ctx'] ) ) {
					$GLOBALS['dox_pos_stock_ctx']['costs'][ $l['id'] ] = $ctx_val;
					$GLOBALS['dox_pos_stock_ctx']['costs'][ $managed ] = $ctx_val;
					$GLOBALS['dox_pos_stock_ctx']['costs'][ $main_id ] = $ctx_val;
				}
				// Elegimos solo etiquetas reales con existencias (> 0) antes de bajar el stock para no dejar la bolsa en mismatch.
				$rplan = function_exists( 'dox_pos_real_writeoff_plan' ) ? dox_pos_real_writeoff_plan( $p, $l['qty'], $l['real_want'] ) : array();
				$after = wc_update_product_stock( $p, $l['qty'], 'decrease' );
				if ( $rplan ) {
					foreach ( $rplan as $rid => $rn ) {
						dox_pos_real_adjust( (int) $rid, - (int) $rn );
					}
					$rlabel = function_exists( 'dox_pos_real_plan_label' ) ? dox_pos_real_plan_label( $rplan ) : '';
					if ( '' !== $rlabel ) {
						$note_pid = function_exists( 'dox_pos_lang_main_id' ) ? (int) dox_pos_lang_main_id( (int) $p->get_id() ) : (int) $p->get_id();
						/* translators: %s: actual size of the piece written off */
						dox_pos_stock_log_note_last( $note_pid, sprintf( __( 'Piece: %s', 'dox-pos' ), $rlabel ) );
					}
				}
				$out[]  = array(
					'id'    => $p->get_id(),
					'name'  => dox_pos_item_name( $p ),
					'qty'   => $l['qty'],
					'after' => null === $after ? null : (int) $after,
					'cost'  => null === $unit ? null : round( (float) $unit, $base_dec ),
				);
				$units += $l['qty'];
				if ( null === $unit ) {
					$miss++;
				} else {
					$value += $l['qty'] * (float) $unit;
				}
			}
		} finally {
			dox_pos_stock_context_end( $ctx );
		}
		$res = array( 'units' => $units, 'value' => round( $value, $base_dec ), 'unknown' => $miss, 'lines' => $out );
		if ( '' !== $tkey ) {
			set_transient( $tkey, $res, HOUR_IN_SECONDS );
		}
		if ( function_exists( 'dox_pos_bump_dash_ver' ) ) {
			dox_pos_bump_dash_ver();
		} else {
			update_option( 'dox_pos_dash_ver', (int) get_option( 'dox_pos_dash_ver', 0 ) + 1, false );
			if ( function_exists( 'dox_pos_ai_forget' ) ) {
				dox_pos_ai_forget();
			}
		}
		return $res;
	} finally {
		if ( $pool_locks ) {
			dox_pos_pool_lock_release( $pool_locks );
		}
		if ( '' !== $ref_lock ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $ref_lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}

/**
 * Separa la nota de una baja en motivo, nota libre y etiqueta de prenda real ("Pieza: M"),
 * para poder editar solo la nota libre sin perder el motivo ni la prenda, y agrupar por motivo en Rendimiento.
 *
 * @param string $note Nota guardada en el kardex.
 * @return array{reason:string,body:string,piece:string}
 */
function dox_pos_writeoff_split_note( $note ) {
	$note   = trim( (string) $note );
	$reason = '';
	$piece  = '';
	if ( '' === $note ) {
		return array( 'reason' => '', 'body' => '', 'piece' => '' );
	}
	$parts   = array_values( array_filter( array_map( 'trim', explode( ' · ', $note ) ), fn( $x ) => '' !== $x ) );
	$reasons = array_values( dox_pos_writeoff_reasons() );
	// También reconocemos las etiquetas en inglés por si la tienda cambió de idioma después de registrar la baja.
	$known = array_merge( $reasons, array( 'Damaged or defective', 'Lost or stolen', 'Gift or sample', 'Other' ) );
	if ( $parts && in_array( $parts[0], $known, true ) ) {
		$reason = array_shift( $parts );
	}
	$piece_prefix = trim( sprintf( /* translators: %s: actual size of the piece written off */ __( 'Piece: %s', 'dox-pos' ), '' ) );
	$prefixes     = array_values( array_unique( array_filter( array( $piece_prefix, 'Piece:', 'Pieza:' ) ) ) );
	if ( $parts ) {
		$last = end( $parts );
		foreach ( $prefixes as $px ) {
			if ( 0 === stripos( $last, $px ) ) {
				$piece = array_pop( $parts );
				break;
			}
		}
	}
	return array(
		'reason' => $reason,
		'body'   => implode( ' · ', $parts ),
		'piece'  => $piece,
	);
}

/**
 * ¿Las bajas del kardex (siempre en la moneda base de la tienda) corresponden a la moneda del informe actual?
 *
 * @return bool
 */
function dox_pos_writeoffs_match_currency() {
	$cur = function_exists( 'dox_pos_report_currency' ) ? (string) dox_pos_report_currency() : '';
	if ( '' === $cur && function_exists( 'dox_pos_currency' ) ) {
		$cur = (string) dox_pos_currency();
	}
	$base = function_exists( 'dox_pos_base_currency' ) ? dox_pos_base_currency() : strtoupper( (string) get_woocommerce_currency() );
	return '' === $cur || strtoupper( $cur ) === $base;
}

/**
 * Bajas de inventario registradas en un periodo: lista individual, resumen por día y totales.
 * Vive siempre en la moneda base; si la caja o el informe están en otra divisa, devuelve vacío.
 *
 * @param string $from       AAAA-MM-DD.
 * @param string $to         AAAA-MM-DD.
 * @param bool   $with_items True para devolver el detalle individual; false solo agrega por día en SQL (Panel).
 * @param int    $limit      Tope de filas individuales (0 = todas, para Excel).
 * @return array{items:array,by_day:array,totals:array{count:int,units:int,value:float,unknown:int}}
 */
function dox_pos_writeoffs_report( $from, $to, $with_items = true, $limit = 0 ) {
	$empty = array(
		'items'  => array(),
		'by_day' => array(),
		'totals' => array( 'count' => 0, 'units' => 0, 'value' => 0.0, 'unknown' => 0 ),
	);
	if ( ! dox_pos_writeoffs_match_currency() ) {
		return $empty;
	}
	global $wpdb;
	$table = dox_pos_stock_log_table();
	if ( ! $with_items ) {
		// Camino ligero para Panel y totales sin listado: agrega por día directamente en SQL.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$agg = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT LEFT(created_at, 10) AS day, COUNT(*) AS cnt, SUM(-delta) AS units, SUM(CASE WHEN unit_cost IS NOT NULL AND unit_cost > 0 THEN ROUND((-delta) * unit_cost, 2) ELSE 0 END) AS val, SUM(CASE WHEN unit_cost IS NULL OR unit_cost <= 0 THEN 1 ELSE 0 END) AS unk FROM %i WHERE reason = %s AND delta < 0 AND created_at BETWEEN %s AND %s GROUP BY LEFT(created_at, 10) ORDER BY day ASC',
				$table,
				'writeoff',
				$from . ' 00:00:00',
				$to . ' 23:59:59'
			),
			ARRAY_A
		);
		$by_day = array();
		$totals = array( 'count' => 0, 'units' => 0, 'value' => 0.0, 'unknown' => 0 );
		foreach ( (array) $agg as $r ) {
			$day            = (string) $r['day'];
			$val            = round( (float) $r['val'], 2 );
			$by_day[ $day ] = array(
				'count'   => (int) $r['cnt'],
				'units'   => (int) $r['units'],
				'value'   => $val,
				'unknown' => (int) $r['unk'],
			);
			$totals['count']   += (int) $r['cnt'];
			$totals['units']   += (int) $r['units'];
			$totals['value']   += $val;
			$totals['unknown'] += (int) $r['unk'];
		}
		$totals['value'] = round( $totals['value'], 2 );
		return array( 'items' => array(), 'by_day' => $by_day, 'totals' => $totals );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT id, created_at, product_id, variation_id, sku, name, delta, unit_cost, user_id, user_name, note FROM %i WHERE reason = %s AND delta < 0 AND created_at BETWEEN %s AND %s ORDER BY created_at DESC, id DESC',
			$table,
			'writeoff',
			$from . ' 00:00:00',
			$to . ' 23:59:59'
		),
		ARRAY_A
	);
	$items  = array();
	$by_day = array();
	$totals = array( 'count' => 0, 'units' => 0, 'value' => 0.0, 'unknown' => 0 );
	$limit  = max( 0, (int) $limit );
	foreach ( (array) $rows as $r ) {
		$units     = max( 0, - (int) $r['delta'] );
		$has_cost  = isset( $r['unit_cost'] ) && null !== $r['unit_cost'] && '' !== $r['unit_cost'] && (float) $r['unit_cost'] > 0;
		$unit_cost = $has_cost ? round( (float) $r['unit_cost'], 2 ) : null;
		$value     = null === $unit_cost ? 0.0 : round( $units * $unit_cost, 2 );
		$day       = substr( (string) $r['created_at'], 0, 10 );
		if ( 0 === $limit || count( $items ) < $limit ) {
			$split   = dox_pos_writeoff_split_note( (string) $r['note'] );
			$items[] = array(
				'id'           => (int) $r['id'],
				'date'         => mysql2date( 'd/m H:i', $r['created_at'] ),
				'datetime'     => mysql2date( 'd/m/Y H:i', $r['created_at'] ),
				'day'          => $day,
				'product_id'   => (int) $r['product_id'],
				'variation_id' => (int) $r['variation_id'],
				'sku'          => (string) $r['sku'],
				'name'         => (string) $r['name'],
				'units'        => $units,
				'unit_cost'    => $unit_cost,
				'value'        => null === $unit_cost ? null : $value,
				'note'         => (string) $r['note'],
				'reason_label' => $split['reason'],
				'note_body'    => $split['body'],
				'piece_label'  => $split['piece'],
				'user'         => '' !== (string) $r['user_name'] ? (string) $r['user_name'] : ( (int) $r['user_id'] ? '' : __( 'Automatic', 'dox-pos' ) ),
			);
		}
		if ( ! isset( $by_day[ $day ] ) ) {
			$by_day[ $day ] = array( 'count' => 0, 'units' => 0, 'value' => 0.0, 'unknown' => 0 );
		}
		$by_day[ $day ]['count']++;
		$by_day[ $day ]['units'] += $units;
		$by_day[ $day ]['value'] += $value;
		$totals['count']++;
		$totals['units'] += $units;
		$totals['value'] += $value;
		if ( null === $unit_cost ) {
			$by_day[ $day ]['unknown']++;
			$totals['unknown']++;
		}
	}
	$totals['value'] = round( $totals['value'], 2 );
	foreach ( $by_day as &$d ) {
		$d['value'] = round( $d['value'], 2 );
	}
	unset( $d );
	return array( 'items' => $items, 'by_day' => $by_day, 'totals' => $totals );
}

/**
 * Lo dado de baja en un periodo, por día: unidades y valor al costo de cada unidad en ese momento.
 *
 * @param string $from AAAA-MM-DD.
 * @param string $to   AAAA-MM-DD.
 * @return array<string,array{count:int,units:int,value:float,unknown:int}> Por día.
 */
function dox_pos_writeoffs_by_day( $from, $to ) {
	return dox_pos_writeoffs_report( $from, $to, false )['by_day'];
}

/**
 * Actualiza el valor de pérdida por unidad (y opcionalmente la nota libre) de una baja ya registrada en el kardex.
 * No toca existencias ni fecha, preserva el motivo y la etiqueta de prenda real, y deja rastro de auditoría.
 *
 * @param int   $id   ID de la fila en dox_pos_stock_log.
 * @param array $data cost (valor por unidad; vacío o 0 lo deja sin valor), note (opcional, solo el texto libre).
 * @return array|WP_Error
 */
function dox_pos_writeoff_update( $id, $data ) {
	if ( ! dox_pos_can_see_losses() ) {
		return new WP_Error( 'dox_pos_permiso', __( 'Only administrators and shop managers can edit write-offs.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	$id = (int) $id;
	if ( $id <= 0 ) {
		return new WP_Error( 'dox_pos_id', __( 'That write-off was not found.', 'dox-pos' ), array( 'status' => 404 ) );
	}
	global $wpdb;
	$table = dox_pos_stock_log_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, delta, reason, unit_cost, note FROM %i WHERE id = %d', $table, $id ), ARRAY_A );
	if ( ! $row || 'writeoff' !== (string) $row['reason'] ) {
		return new WP_Error( 'dox_pos_id', __( 'That write-off was not found.', 'dox-pos' ), array( 'status' => 404 ) );
	}
	$old_cost = null === $row['unit_cost'] || '' === $row['unit_cost'] ? null : round( (float) $row['unit_cost'], 2 );
	if ( array_key_exists( 'cost', $data ) ) {
		$raw_cost = $data['cost'];
		if ( null !== $raw_cost && ! is_scalar( $raw_cost ) ) {
			return new WP_Error( 'dox_pos_valor', __( 'Write a valid loss amount.', 'dox-pos' ), array( 'status' => 400 ) );
		}
		$raw_str = null === $raw_cost ? '' : trim( (string) $raw_cost );
		if ( '' === $raw_str ) {
			$unit_cost = null;
		} else {
			$cost = dox_pos_parse_money( $raw_cost );
			if ( null === $cost ) {
				return new WP_Error( 'dox_pos_valor', __( 'Write a valid loss amount.', 'dox-pos' ), array( 'status' => 400 ) );
			}
			if ( $cost < 0 ) {
				return new WP_Error( 'dox_pos_valor', __( 'The loss amount cannot be negative.', 'dox-pos' ), array( 'status' => 400 ) );
			}
			if ( $cost > 1e9 ) {
				return new WP_Error( 'dox_pos_valor', __( 'The loss amount is too high.', 'dox-pos' ), array( 'status' => 400 ) );
			}
			$unit_cost = $cost <= 0 ? null : round( (float) $cost, 2 );
		}
	} else {
		// Sin clave cost: conservar el valor guardado sin volver a pasarlo por parse_money (evita multiplicar x100).
		$unit_cost = $old_cost;
	}
	$old_note = (string) $row['note'];
	if ( array_key_exists( 'note', $data ) ) {
		if ( null !== $data['note'] && ! is_scalar( $data['note'] ) ) {
			return new WP_Error( 'dox_pos_nota', __( 'Write a valid note.', 'dox-pos' ), array( 'status' => 400 ) );
		}
		$parts    = dox_pos_writeoff_split_note( $old_note );
		$new_body = sanitize_text_field( (string) ( $data['note'] ?? '' ) );
		$pieces   = array_values( array_filter( array( $parts['reason'], $new_body, $parts['piece'] ), fn( $x ) => '' !== $x ) );
		$note     = mb_substr( implode( ' · ', $pieces ), 0, 255 );
	} else {
		$note = $old_note;
	}
	if ( null === $unit_cost ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$saved = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET unit_cost = NULL, note = %s WHERE id = %d', $table, $note, $id ) );
	} else {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$saved = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET unit_cost = %f, note = %s WHERE id = %d', $table, $unit_cost, $note, $id ) );
	}
	if ( false === $saved ) {
		return new WP_Error( 'dox_pos_bd', __( 'Could not save the change. Try again.', 'dox-pos' ), array( 'status' => 500 ) );
	}
	if ( $old_cost !== $unit_cost || $old_note !== $note ) {
		$actor = function_exists( 'dox_pos_actor' ) ? dox_pos_actor() : null;
		$log   = get_option( 'dox_pos_writeoff_edits', array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'id'        => $id,
			'at'        => current_time( 'mysql' ),
			'user_id'   => $actor && isset( $actor->ID ) ? (int) $actor->ID : 0,
			'user_name' => $actor && ! empty( $actor->display_name ) ? (string) $actor->display_name : '',
			'old_cost'  => $old_cost,
			'new_cost'  => $unit_cost,
			'old_note'  => $old_note,
			'new_note'  => $note,
		);
		if ( count( $log ) > 200 ) {
			$log = array_slice( $log, -200 );
		}
		update_option( 'dox_pos_writeoff_edits', $log, false );
	}
	if ( function_exists( 'dox_pos_bump_dash_ver' ) ) {
		dox_pos_bump_dash_ver();
	} else {
		update_option( 'dox_pos_dash_ver', (int) get_option( 'dox_pos_dash_ver', 0 ) + 1, false );
		if ( function_exists( 'dox_pos_ai_forget' ) ) {
			dox_pos_ai_forget();
		}
	}
	$units = max( 0, - (int) $row['delta'] );
	$split = dox_pos_writeoff_split_note( $note );
	return array(
		'id'           => $id,
		'units'        => $units,
		'unit_cost'    => $unit_cost,
		'value'        => null === $unit_cost ? null : round( $units * $unit_cost, 2 ),
		'note'         => $note,
		'reason_label' => $split['reason'],
		'note_body'    => $split['body'],
		'piece_label'  => $split['piece'],
	);
}

function dox_pos_rest_write_off( WP_REST_Request $request ) {
	$b = (array) $request->get_json_params();
	// Con referencia, una sola vez: si se cortó con parte descontada, el reintento avisa en vez de descontar otra vez.
	return dox_pos_rest_out( dox_pos_once( 'writeoff', $b['ref'] ?? '', fn() => dox_pos_write_off( $b ) ) );
}

function dox_pos_rest_write_off_update( WP_REST_Request $request ) {
	return dox_pos_rest_out( dox_pos_writeoff_update( (int) $request->get_param( 'id' ), (array) $request->get_json_params() ) );
}
