<?php
// Package placement comes from the release (plugin header), so a new package needs no server change;
// a package switched off in the panel is not served to any site.
require_once __DIR__ . '/../lib/i18n.php';
require_once __DIR__ . '/../lib/server.php';
use FLXUpdate\CatalogMeta;
use FLXUpdate\Server;
function same( $actual, $expected, string $message ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
	}
}

$ref   = new ReflectionClass( Server::class );
$parse = $ref->getMethod( 'parse_release' );
$parse->setAccessible( true );
$release = function ( string $tag, array $meta ) use ( $parse, $ref ) {
	return $parse->invoke(
		$ref->newInstanceWithoutConstructor(),
		array(
			'tag_name'     => $tag,
			'body'         => "Notes\n\n<!-- flx-meta " . json_encode( $meta ) . ' -->',
			'published_at' => '2026-12-04T10:00:00Z',
			'assets'       => array( array( 'name' => explode( '-v', $tag )[0] . '.zip', 'id' => 7, 'size' => 10 ) ),
		)
	);
};

/* --- Release meta ----------------------------------------------------- */
$new = $release( 'flx-brandnew-v1.0.0', array( 'name' => 'Flux New', 'category' => 'Sales', 'order' => '7', 'rec' => 'yes' ) );
same( array( $new['meta_category'], $new['meta_order'], $new['meta_rec'] ), array( 'sales', 7, true ), 'The release carries the header placement' );
same( CatalogMeta::package( array(), 'flx-brandnew', $new ), array( 'category' => 'sales', 'order' => 7, 'rec' => true, 'off' => false ), 'An unknown package is placed from its release, no table entry needed' );

$plain = $release( 'flx-other-v2.0.0', array( 'name' => 'Flux Other' ) );
same( CatalogMeta::package( array(), 'flx-other', $plain ), array( 'category' => '', 'order' => 999, 'rec' => false, 'off' => false ), 'Without a header the package lands in Other' );

$old = $release( 'flx-donate-v2.0.0', array( 'name' => 'Flux Donate' ) );
same( CatalogMeta::package( array(), 'flx-donate', $old )['category'], 'sales', 'An older release without the header keeps the legacy placement' );

$moved = $release( 'flx-donate-v2.1.0', array( 'category' => 'contact', 'order' => 3, 'rec' => false ) );
same( CatalogMeta::package( array(), 'flx-donate', $moved )['category'], 'contact', 'The header wins over the legacy table' );

$cfg = array( 'pkg_meta' => array( 'flx-brandnew' => array( 'category' => 'grow', 'order' => 1, 'rec' => false ) ) );
same( CatalogMeta::package( $cfg, 'flx-brandnew', $new ), array( 'category' => 'grow', 'order' => 1, 'rec' => false, 'off' => false ), 'A panel override wins over the header' );

$cfg = array( 'pkg_meta' => array( 'flx-brandnew' => array( 'off' => true ) ) );
same( CatalogMeta::package( $cfg, 'flx-brandnew', $new ), array( 'category' => 'sales', 'order' => 7, 'rec' => true, 'off' => true ), 'Switching a package off keeps its header placement' );

/* --- Off: not listed, no rollback versions, no download ---------------- */
$dir = sys_get_temp_dir() . '/flx-catmeta-' . bin2hex( random_bytes( 4 ) );
mkdir( $dir );
$s   = $ref->newInstanceWithoutConstructor();
$set = function ( string $name, $value ) use ( $ref, $s ) {
	$p = $ref->getProperty( $name );
	$p->setAccessible( true );
	$p->setValue( $s, $value );
};
$repos = $ref->getMethod( 'repos' );
$repos->setAccessible( true );
$items = array();
foreach ( array( $new, $plain ) as $r ) {
	$items[] = $r + array( 'repo' => 'Org/core', 'public' => true );
}
$set( 'data_dir', $dir );
$set( 'config', array( 'cache_ttl' => 300, 'repo' => 'Org/core', 'public_repos' => 'Org/core', 'public_packages' => '' ) );
$sig = md5( json_encode( $repos->invoke( $s ) ) );
file_put_contents( $dir . '/releases.json', json_encode( array( 'at' => time(), 'sig' => $sig, 'items' => $items ) ) );
file_put_contents( $dir . '/owners.json', json_encode( array( 'owners' => array( 'flx-brandnew' => array( 'repo' => 'Org/core' ), 'flx-other' => array( 'repo' => 'Org/core' ) ), 'blocked' => array() ) ) );

$site = array( 'name' => 't', 'packages' => '*', 'channel' => 'stable' );
same( array_keys( $s->catalog( 'stable', $site ) ), array( 'flx-brandnew', 'flx-other' ), 'Both packages are served while on' );

$set( 'config', array( 'cache_ttl' => 300, 'repo' => 'Org/core', 'public_repos' => 'Org/core', 'public_packages' => '', 'pkg_meta' => array( 'flx-brandnew' => array( 'off' => true ) ) ) );
same( array_keys( $s->catalog( 'stable', $site ) ), array( 'flx-other' ), 'An off package is not listed for sites' );
same( array_keys( $s->catalog( 'stable', array( 'anon' => true, 'channel' => 'stable' ) ) ), array( 'flx-other' ), 'Nor for keyless sites' );
same( isset( $s->versions( 'stable', $site )['flx-brandnew'] ), false, 'Nor offered for rollback' );
same( $s->can_see( $site, $items[0] ), false, 'Nor downloadable' );
same( array_keys( $s->catalog( 'stable' ) ), array( 'flx-brandnew', 'flx-other' ), 'The panel still lists it' );

array_map( 'unlink', glob( $dir . '/*' ) );
rmdir( $dir );
echo "catalog-meta: ok\n";
