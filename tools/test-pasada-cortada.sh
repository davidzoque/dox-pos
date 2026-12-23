#!/usr/bin/env bash
# La pasada de includes/stock-sync.php cuando el proceso se corta de verdad (SIGKILL), en un lote del medio y en
# el último, una vez o siempre. Fuera del zip. SOLO en una tienda local de pruebas: crea 45 productos y un
# mu-plugin, y al terminar los borra.
#
#     WP="wp --path=/ruta/a/la/tienda" bash tools/test-pasada-cortada.sh
set -u
WP=${WP:-wp}
D=$(mktemp -d)
$WP eval 'exit( preg_match( "#//(localhost|127\.0\.0\.1|[^/]+\.test)([:/]|$)#", home_url() ) ? 0 : 1 );' >/dev/null 2>&1 || { echo "Solo en una tienda local de pruebas."; exit 1; }
MU=$($WP eval 'echo WPMU_PLUGIN_DIR;' 2>/dev/null)
mkdir -p "$MU"
trap 'rm -rf "$MU/dox-pos-test-kill.php" "$D"' EXIT

cat > "$MU/dox-pos-test-kill.php" <<PHP
<?php
// De la prueba: corta el proceso al revisar un producto dentro de la pasada ("id once" o "id always").
add_filter( 'woocommerce_product_variation_get_stock_status', function ( \$st, \$v ) {
	\$f = '$D/kill.txt';
	if ( is_file( \$f ) && doing_action( 'dox_pos_stock_terms_batch' ) ) {
		list( \$id, \$mode ) = explode( ' ', trim( file_get_contents( \$f ) ) );
		if ( (int) \$v->get_parent_id() === (int) \$id ) {
			file_put_contents( '$D/kills.log', "x\n", FILE_APPEND );
			if ( 'once' === \$mode ) {
				unlink( \$f );
			}
			posix_kill( getmypid(), 9 );
		}
	}
	return \$st;
}, 99, 2 );
PHP

# 45 productos con su talla en existencia marcada como agotada, y la pasada encolada. La tienda puede traer otros
# productos que la pasada también revisa y que corren los lotes: se cuentan aquí, talla por talla, para saber en qué
# lote cae cada uno de los 45. Devuelve, para el caso pedido, el producto que mata, cuántos de los 45 van en su lote
# desde él, su lote y cuántos lotes hay.
cat > "$D/make.php" <<'PHP'
<?php
global $wpdb;
wp_set_current_user( 1 );
$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE 'pasada cortada %' AND post_type = 'product' ORDER BY ID" );
for ( $i = count( $ids ); $i < 45; $i++ ) {
	$p = new WC_Product_Variable();
	$p->set_name( "pasada cortada {$i}" );
	$p->set_status( 'publish' );
	$p->set_manage_stock( true );
	$p->set_stock_quantity( 1 );
	$pid = $p->save();
	$v   = new WC_Product_Variation();
	$v->set_parent_id( $pid );
	$v->set_regular_price( '5' );
	$v->save();
	WC_Product_Variable::sync( $pid );
	$ids[] = $pid;
}
dox_pos_stock_flush();
foreach ( $ids as $pid ) {
	foreach ( wc_get_product( $pid )->get_children() as $vid ) {
		wp_set_object_terms( $vid, 'outofstock', 'product_visibility' );
	}
}
remove_action( 'shutdown', 'dox_pos_stock_flush', 20 );
as_unschedule_all_actions( DOX_POS_STOCK_FIX_HOOK );
dox_pos_stock_fix_start();
$ids = array_map( 'intval', $ids );
$all = array();
foreach ( $wpdb->get_results( "SELECT ID, post_parent FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_parent > 0" ) as $v ) {
	$pid = (int) $v->post_parent;
	$in  = 'instock' === get_post_meta( $v->ID, '_stock_status', true ) || ( 'yes' === get_post_meta( $pid, '_manage_stock', true ) && 'instock' === get_post_meta( $pid, '_stock_status', true ) );
	if ( 'yes' === get_post_meta( $v->ID, DOX_POS_REAL_SIZE_META, true ) || ( $in && has_term( 'outofstock', 'product_visibility', (int) $v->ID ) ) ) {
		$all[ $pid ] = $pid;
	}
}
sort( $all );
$lots = array_chunk( $all, 20 );
$lot  = array();
foreach ( $lots as $n => $chunk ) {
	foreach ( $chunk as $pid ) {
		$lot[ $pid ] = $n;
	}
}
// "middle": uno que no esté en el último lote. "last": uno del último, sin ser el primero si se puede.
$last = count( $lots ) - 1;
$want = 'last' === $args[0] ? array( 43, 44 ) : array( 25, 24 );
$kill = $ids[ $want[0] ];
foreach ( array_reverse( $want ) as $n ) {
	if ( ( 'last' === $args[0] ) === ( $lot[ $ids[ $n ] ] === $last ) ) {
		$kill = $ids[ $n ];
	}
}
$left = count( array_filter( $ids, fn( $id ) => $id >= $kill && $lot[ $id ] === $lot[ $kill ] ) );
echo $kill, ' ', $left, ' ', $lot[ $kill ] + 1, ' ', count( $lots ), "\n";
PHP
cat > "$D/state.php" <<'PHP'
<?php
global $wpdb;
$bad = 0;
foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE 'pasada cortada %' AND post_type = 'product'" ) as $pid ) {
	foreach ( wc_get_product( $pid )->get_children() as $vid ) {
		$bad += has_term( 'outofstock', 'product_visibility', $vid ) ? 1 : 0;
	}
}
echo get_option( DOX_POS_STOCK_FIX_OPTION ), ' ', $bad, "\n";
PHP

fail=0
for case in "middle once" "middle always" "last once" "last always"; do
	read -r where mode <<< "$case"
	read -r id left lot lots <<< "$($WP eval-file "$D/make.php" "$where" 2>/dev/null | tail -1)"
	: > "$D/kills.log"
	echo "$id $mode" > "$D/kill.txt"
	for (( i = 0; i < lots + 9; i++ )); do
		$WP transient delete dox_pos_stock_terms_retry >/dev/null 2>&1 # Como si hubiera pasado una hora.
		$WP action-scheduler run --hooks=dox_pos_stock_terms_batch --batch-size=1 --batches=1 --force >/dev/null 2>&1
		read -r state bad <<< "$($WP eval-file "$D/state.php" 2>/dev/null | tail -1)"
		[ "$state" = 1 ] && break
	done
	kills=$(wc -l < "$D/kills.log" | tr -d ' ')
	rm -f "$D/kill.txt"
	# Una vez: todo corregido. Siempre: tres intentos, se cierra y solo queda lo de ese lote desde el que mata.
	if [ "$mode" = once ]; then want_kills=1; want_bad=0; else want_kills=3; want_bad=$left; fi
	if [ "$state" = 1 ] && [ "$kills" = "$want_kills" ] && [ "$bad" = "$want_bad" ]; then r=OK; else r=FAIL; fail=1; fi
	echo "  [$r] lote $lot de $lots, muere $mode: estado $state, cortes $kills, sin corregir $bad (se esperaban $want_bad)"
done
$WP post delete $($WP eval 'global $wpdb; echo implode( " ", $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE \"pasada cortada %\"" ) );' 2>/dev/null) --force >/dev/null 2>&1
exit $fail
