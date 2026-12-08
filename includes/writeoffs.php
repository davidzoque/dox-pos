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
		$raw_lines = array();
		$costs     = array(); // El costo por unidad que se escribió a mano, para el kardex.
		$seen      = array();
		foreach ( (array) ( $data['lines'] ?? array() ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$pid = (int) ( $l['id'] ?? 0 );
			$qty = (int) ( $l['qty'] ?? 0 );
			if ( $pid <= 0 || $qty < 1 || isset( $seen[ $pid ] ) ) {
				continue;
			}
			$p = wc_get_product( $pid );
			if ( ! $p ) {
				continue;
			}
			$seen[ $pid ] = true;
			$parent       = $p->is_type( 'variation' ) ? wc_get_product( $p->get_parent_id() ) : $p;
			if ( 'trash' === $p->get_status() || ( $parent && 'trash' === $parent->get_status() ) ) {
				return new WP_Error( 'dox_pos_papelera', __( 'That product is in the trash. Restore it first.', 'dox-pos' ) );
			}
			if ( ! $p->managing_stock() ) {
				return new WP_Error( 'dox_pos_sin_control', sprintf( /* translators: %s: product */ __( '%s does not track stock: turn it on in the product first.', 'dox-pos' ), dox_pos_item_name( $p ) ) );
			}
			$cost = isset( $l['cost'] ) && '' !== $l['cost'] ? dox_pos_parse_money( $l['cost'] ) : null;
			$cost = null === $cost || $cost <= 0 ? null : round( $cost, 2 );
			if ( null !== $cost ) {
				$costs[ $pid ] = $cost;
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
		$lines = array();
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
			$p    = wc_get_product( $rl['id'] ) ?: $rl['product'];
			$held = function_exists( 'wc_get_held_stock_quantity' ) ? (int) wc_get_held_stock_quantity( $p ) : 0;
			$have = max( 0, (int) $p->get_stock_quantity() - $held );
			if ( $rl['qty'] > $have ) {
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
				$p    = wc_get_product( $l['id'] ) ?: $l['product'];
				$unit = null !== $l['cost'] ? $l['cost'] : dox_pos_product_cost( $p );
				// Elegimos solo etiquetas reales con existencias (> 0) antes de bajar el stock para no dejar la bolsa en mismatch.
				$rplan = function_exists( 'dox_pos_real_writeoff_plan' ) ? dox_pos_real_writeoff_plan( $p, $l['qty'], $l['real_want'] ) : array();
				$after = wc_update_product_stock( $p, $l['qty'], 'decrease' );
				if ( $rplan ) {
					foreach ( $rplan as $rid => $rn ) {
						dox_pos_real_adjust( (int) $rid, -(int) $rn );
					}
					$rlabel = function_exists( 'dox_pos_real_plan_label' ) ? dox_pos_real_plan_label( $rplan ) : '';
					if ( '' !== $rlabel ) {
						/* translators: %s: actual size of the piece written off */
						dox_pos_stock_log_note_last( (int) $p->get_id(), sprintf( __( 'Piece: %s', 'dox-pos' ), $rlabel ) );
					}
				}
				$out[]  = array(
					'id'    => $p->get_id(),
					'name'  => dox_pos_item_name( $p ),
					'qty'   => $l['qty'],
					'after' => null === $after ? null : (int) $after,
					'cost'  => null === $unit ? null : round( (float) $unit, 2 ),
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
		$res = array( 'units' => $units, 'value' => round( $value, 2 ), 'unknown' => $miss, 'lines' => $out );
		if ( '' !== $tkey ) {
			set_transient( $tkey, $res, HOUR_IN_SECONDS );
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
 * Lo dado de baja en un periodo, por día: unidades y valor al costo de cada unidad en ese momento.
 *
 * @param string $from AAAA-MM-DD.
 * @param string $to   AAAA-MM-DD.
 * @return array<string,array{units:int,value:float,unknown:int}> Por día.
 */
function dox_pos_writeoffs_by_day( $from, $to ) {
	global $wpdb;
	$table = dox_pos_stock_log_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT DATE(created_at) AS day, SUM(-delta) AS units, SUM(-delta * COALESCE(unit_cost, 0)) AS value, SUM(unit_cost IS NULL) AS unknown FROM %i WHERE reason = %s AND created_at BETWEEN %s AND %s GROUP BY DATE(created_at)', $table, 'writeoff', $from . ' 00:00:00', $to . ' 23:59:59' ) );
	$out  = array();
	foreach ( (array) $rows as $r ) {
		$out[ $r->day ] = array( 'units' => (int) $r->units, 'value' => round( (float) $r->value, 2 ), 'unknown' => (int) $r->unknown );
	}
	return $out;
}

function dox_pos_rest_write_off( WP_REST_Request $request ) {
	return dox_pos_rest_out( dox_pos_write_off( (array) $request->get_json_params() ) );
}
