<?php
/**
 * wp eval-file tools/test-catalog-tools.php --user=<gerente>
 * Solo en una instalación local desechable de WooCommerce, con cupones e inventario activos.
 * Cada prueba crea sus propias referencias. Los movimientos de inventario quedan en el historial local.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() ) {
	exit( 1 );
}
if ( ! current_user_can( DOX_POS_CAP ) || ! dox_pos_tools_can_coupon() || ! dox_pos_tools_can_edit() || ! wc_coupons_enabled() || ! wc_string_to_bool( get_option( 'woocommerce_manage_stock' ) ) ) {
	WP_CLI::error( 'Usa un gerente con acceso al catálogo, inventario y cupones activos.' );
}
$count = 0;
$ids   = array();
$who   = get_current_user_id();
$check = static function ( $ok, $msg ) use ( &$count ) {
	if ( ! $ok ) {
		throw new RuntimeException( $msg );
	}
	++$count;
};
$api = static function ( $path, $body = null, $status = 200, $query = array() ) use ( $check ) {
	$r = new WP_REST_Request( null === $body ? 'GET' : 'POST', '/dox-pos/v1/catalog-tools/' . $path );
	$r->set_query_params( $query );
	if ( null !== $body ) {
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( wp_json_encode( $body ) );
	}
	$res = rest_do_request( $r );
	$out = $res->get_data();
	$check( $status === $res->get_status(), $path . ' esperaba ' . $status . ', llegó ' . $res->get_status() . ' ' . ( $out['message'] ?? '' ) );
	return $out;
};
$tag = 'POS' . wp_rand( 100000, 999999 );
$pick = static function ( $wanted, $mode, $value ) {
	return array( 'items' => array_map( 'dox_pos_bulk_item', $wanted ), 'mode' => $mode, 'value' => $value );
};
$apply = static function ( $input ) use ( $api, $check ) {
	$plan = $api( 'bulk/preview', $input );
	$input['proof'] = $plan['proof'];
	$res = $api( 'bulk/apply', $input );
	$check( ! $res['failed'] && count( $plan['changes'] ) === count( $res['done'] ), 'Resultado distinto de la vista previa' );
	return $input;
};
$failure = null;
try {
	$s = new WC_Product_Simple();
	$s->set_name( "$tag Termo" );
	$s->set_manage_stock( true );
	$s->set_stock_quantity( 12 );
	$s->set_regular_price( '100' );
	$ids[] = $sid = $s->save();
	$p = new WC_Product_Variable();
	$p->set_name( "$tag Camisa" );
	$color = new WC_Product_Attribute();
	$color->set_name( 'Color' );
	$color->set_options( array( 'Morada', 'Azul' ) );
	$color->set_variation( true );
	$p->set_attributes( array( $color ) );
	$ids[] = $pid = $p->save();
	$children = array();
	foreach ( array( 'Morada', 'Azul' ) as $name ) {
		$v = new WC_Product_Variation();
		$v->set_parent_id( $pid );
		$v->set_sku( $tag . '-' . $name );
		$v->set_attributes( array( 'color' => $name ) );
		$v->set_regular_price( '200' );
		$v->set_manage_stock( true );
		$v->set_stock_quantity( 6 );
		$ids[] = $children[] = $v->save();
	}
	WC_Product_Variable::sync( $pid );
	list( $a, $b ) = $children;
	$all = array( $sid, $a, $b );
	$rows = $api( 'bulk', null, 200, array( 'q' => $tag ) );
	$check( 3 === count( $rows['items'] ), 'Se esperaba un simple y dos variaciones' );
	$one = $api( 'bulk', null, 200, array( 'q' => $tag . '-Azul' ) );
	$check( array( $b ) === array_column( $one['items'], 'id' ), 'Búsqueda por código de variación' );
	$first = $pick( $all, 'raise', '10' );
	$proof = $api( 'bulk/preview', $first )['proof'];
	$check( 100.0 === (float) wc_get_product( $sid )->get_regular_price(), 'La vista previa escribió datos' );
	$api( 'bulk/apply', $first, 409 );
	$api( 'bulk/apply', array_merge( $first, array( 'value' => '20', 'proof' => $proof ) ), 409 );
	wc_update_product_stock( $b, 1, 'decrease' );
	$api( 'bulk/apply', $first + array( 'proof' => $proof ), 409 );
	$check( 100.0 === (float) wc_get_product( $sid )->get_regular_price() && 5 === wc_get_product( $b )->get_stock_quantity(), 'Se perdió una venta o hubo cambios parciales' );
	$retry = $apply( $pick( array( $sid, $a ), 'raise', '10' ) );
	$api( 'bulk/apply', $retry, 409 );
	$check( 110.0 === (float) wc_get_product( $sid )->get_regular_price() && 220.0 === (float) wc_get_product( $a )->get_regular_price() && 200.0 === (float) wc_get_product( $b )->get_regular_price(), 'Cambio en una referencia ajena o repetición de incremento' );
	$apply( $pick( $all, 'stock', '4' ) );
	foreach ( $all as $id ) {
		$check( 4 === wc_get_product( $id )->get_stock_quantity(), 'Cantidad errónea' );
	}
	$apply( $pick( $all, 'discount', '20' ) );
	$check( 88.0 === (float) wc_get_product( $sid )->get_sale_price() && 176.0 === (float) wc_get_product( $a )->get_sale_price(), 'Descuento erróneo' );
	$api( 'bulk/preview', $pick( $all, 'price', '85' ), 400 );
	$apply( $pick( $all, 'clear', '' ) );
	$check( '' === wc_get_product( $a )->get_sale_price(), 'La promoción seguía vigente' );
	$apply( $pick( $all, 'price', '300' ) );
	$apply( $pick( $all, 'lower', '10' ) );
	$apply( $pick( $all, 'sale', '220' ) );
	$check( 270.0 === (float) wc_get_product( $b )->get_regular_price() && 220.0 === (float) wc_get_product( $b )->get_sale_price(), 'Confusión entre oferta y precio normal' );
	$api( 'bulk/preview', $pick( $all, 'stock', '2.5' ), 400 );
	$api( 'bulk/preview', $pick( $all, 'discount', '100' ), 400 );
	$api( 'bulk/preview', $pick( $all, 'raise', '1e3' ), 400 );
	$api( 'bulk/preview', $pick( $all, 'raise', '1000.01' ), 400 );
	$api( 'bulk/preview', $pick( $all, 'price', '15.000' ), 400 );
	$api( 'bulk/preview', $pick( $all, 'sale', '1,500' ), 400 );
	$check( null === dox_pos_tools_money( '15.000', 0 ) && null === dox_pos_tools_money( '1,500', 2 ), 'Separadores de miles ambiguos' );
	$check( '15.5' === dox_pos_tools_money( '15,50', 2 ) && '15' === dox_pos_tools_money( '15.00', 0 ), 'Decimales guardados por WooCommerce' );
	$api( 'bulk/preview', $pick( array( $a, $a ), 'price', '310' ), 409 );
	$api( 'bulk/preview', $pick( array_fill( 0, 51, $a ), 'price', '310' ), 400 );
	$s = wc_get_product( $sid );
	$s->set_date_on_sale_to( time() + DAY_IN_SECONDS );
	$s->set_manage_stock( false );
	$s->save();
	$api( 'bulk/preview', $pick( $all, 'stock', '8' ), 400 );
	$api( 'bulk/preview', $pick( $all, 'clear', '' ), 400 );
	$input = array(
		'id' => 0, 'code' => $tag, 'type' => 'percent', 'amount' => '15', 'minimum' => '200',
		'limit' => '5', 'expires' => wp_date( 'Y-m-d', time() + 10 * DAY_IN_SECONDS ),
		'individual' => true, 'active' => true, 'currency' => dox_pos_base_currency(),
	);
	$save = 'coupons/save';
	$api( $save, array_merge( $input, array( 'amount' => '101' ) ), 400 );
	$api( $save, array_merge( $input, array( 'expires' => '2020-02-30' ) ), 400 );
	$api( $save, array_merge( $input, array( 'expires' => '2000-01-01' ) ), 400 );
	$api( $save, array_merge( $input, array( 'currency' => 'XXX' ) ), 409 );
	$api( $save, array_merge( $input, array( 'minimum' => '50.000' ) ), 400 );
	$api( $save, array_merge( $input, array( 'type' => 'fixed_cart', 'amount' => '1,500' ) ), 400 );
	$c = $api( $save, $input );
	$ids[] = $cid = $c['id'];
	$check( 'active' === $c['state'] && $cid === (int) wc_get_coupon_id_by_code( $tag ) && $c['expires'] === $input['expires'], 'El cupón no está disponible o la fecha cambió' );
	$api( $save, array_merge( $input, array( 'code' => strtolower( $tag ) ) ), 409 );
	// Un uso en otra petición no debe invalidar ni sobrescribir el formulario del gerente.
	$purchase = new WC_Coupon( $cid );
	$purchase->set_usage_count( 1 );
	$purchase->save();
	$c['active'] = false;
	$c['currency'] = $input['currency'];
	$paused = $api( $save, $c );
	$check( 'paused' === $paused['state'] && ! wc_get_coupon_id_by_code( $tag ), 'WooCommerce sigue aceptando un cupón pausado' );
	$check( 1 === $paused['used'], 'Pausar descartó un uso concurrente' );
	$api( $save, $input, 409 );
	$api( $save, $c, 409 );
	$paused['active'] = true;
	$paused['type'] = 'fixed_cart';
	$paused['currency'] = $input['currency'];
	$live = $api( $save, $paused );
	$check( $cid === (int) wc_get_coupon_id_by_code( $tag ) && 'fixed_cart' === $live['type'], 'El cupón no se reactivó' );
	$wc = new WC_Coupon( $cid );
	$wc->set_product_ids( array( $sid ) );
	$wc->set_usage_count( 5 );
	$wc->save();
	$page = $api( 'coupons', null, 200, array( 'q' => $tag ) );
	$item = $page['items'][0];
	$check( $item['restricted'] && 'spent' === $item['state'] && ! isset( $item['product_ids'] ), 'Límites y restricciones' );
	$item['currency'] = $input['currency'];
	$item['type'] = 'fixed_product';
	$item['limit'] = '6';
	$item['expires'] = '';
	$live = $api( $save, $item );
	$check( 'active' === $live['state'] && '' === $live['expires'] && array( $sid ) === ( new WC_Coupon( $cid ) )->get_product_ids(), 'Se perdió la restricción o se conservó una fecha eliminada' );
	$odd = $api( $save, array_merge( $input, array( 'code' => ' -' . $tag . ' ', 'amount' => ' 10 ', 'limit' => ' 8 ' ) ) );
	$ids[] = $odd['id'];
	$search = $api( 'coupons', null, 200, array( 'q' => '-' . $tag ) );
	$check( array( $odd['id'] ) === array_column( $search['items'], 'id' ), 'El guion no se buscó literalmente' );
	$old = new WC_Coupon( $odd['id'] );
	$old->set_amount( 0 );
	$old->save();
	$pause = dox_pos_coupon_item( new WC_Coupon( $odd['id'] ) );
	$pause['currency'] = $input['currency'];
	$pause['active'] = false;
	$check( 'paused' === $api( $save, $pause )['state'], 'No se pudo pausar un cupón antiguo' );
	$off = '__return_false';
	add_filter( 'woocommerce_coupons_enabled', $off );
	try {
		$check( ! $api( 'coupons' )['enabled'], 'No detectó los cupones desactivados' );
		$api( $save, $input, 400 );
	} finally {
		remove_filter( 'woocommerce_coupons_enabled', $off );
	}
	wp_set_current_user( 0 );
	$api( 'bulk', null, 401 );
	$api( $save, $input, 401 );
	wp_set_current_user( $who );
	$deny = static function ( $caps ) {
		unset( $caps['edit_products'], $caps['edit_shop_coupons'] );
		return $caps;
	};
	add_filter( 'user_has_cap', $deny, 99 );
	try {
		$api( 'bulk', null, 403 );
		$api( $save, $input, 403 );
	} finally {
		remove_filter( 'user_has_cap', $deny, 99 );
	}
} catch ( Throwable $e ) {
	$failure = $e->getMessage() . ' (' . $e->getLine() . ')';
} finally {
	wp_set_current_user( $who );
	foreach ( array_reverse( $ids ) as $id ) {
		wp_delete_post( $id, true );
	}
}
if ( $failure ) {
	WP_CLI::error( $failure );
}
WP_CLI::success( "$count comprobaciones del catálogo y los cupones." );
