<?php
// Standalone prefix migration and compatibility regression checks.
define( 'ABSPATH', __DIR__ );
$GLOBALS['test_options'] = array(
	'erd_db_version' => '1.3.0',
	'erd_settings' => array( 'token_expiry_hours' => 48, 'custom_option' => 'preserved' ),
	'erd_protected_migration_failed' => true,
);
function get_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['test_options'] ) ? $GLOBALS['test_options'][ $name ] : $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['test_options'][ $name ] = $value; return true; }
function delete_option( $name ) { unset( $GLOBALS['test_options'][ $name ] ); return true; }
function esc_sql( $value ) { return $value; }
function absint( $value ) { return abs( (int) $value ); }
function wp_unslash( $value ) { return stripslashes( $value ); }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }

class PrefixMigrationFixtureDB {
	public $prefix = 'fixture_';
	public $tables = array();
	public $last_error = '';
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		foreach ( $args as $arg ) {
			$query = preg_replace( '/%i/', '`' . str_replace( '`', '``', $arg ) . '`', $query, 1 );
			$query = preg_replace( '/%s/', "'" . addslashes( $arg ) . "'", $query, 1 );
		}
		return $query;
	}
	public function esc_like( $value ) { return addcslashes( $value, '_%\\\\' ); }
	public function get_col( $query ) {
		if ( preg_match( '/^DESC `?([^` ]+)`?$/', $query, $matches ) ) {
			return isset( $this->tables[ $matches[1] ] ) ? $this->tables[ $matches[1] ]['columns'] : array();
		}
		return array();
	}
	public function query( $query ) {
		if ( preg_match( '/^INSERT IGNORE INTO `?([^` ]+)`? \(([^)]+)\) SELECT .* FROM `?([^` ]+)`?$/', $query, $matches ) ) {
			$target  = $matches[1];
			$source  = $matches[3];
			$columns = array_map( function( $column ) { return trim( $column, '` ' ); }, explode( ',', $matches[2] ) );
			foreach ( $this->tables[ $source ]['rows'] as $row ) {
				$exists = false;
				foreach ( $this->tables[ $target ]['rows'] as $current ) {
					if ( $current['id'] === $row['id'] ) { $exists = true; break; }
				}
				if ( ! $exists ) {
					$this->tables[ $target ]['rows'][] = array_intersect_key( $row, array_flip( $columns ) );
				}
			}
			return 1;
		}
		if ( preg_match( '/^DROP TABLE `?([^` ]+)`?$/', $query, $matches ) ) {
			unset( $this->tables[ $matches[1] ] );
			return 1;
		}
		return 0;
	}
	public function get_var( $query ) {
		if ( preg_match( "/^SHOW TABLES LIKE '((?:[^'\\\\]|\\\\.)*)'$/", $query, $matches ) ) {
			$table = stripcslashes( $matches[1] );
			return isset( $this->tables[ $table ] ) ? $table : null;
		}
		if ( preg_match( '/FROM `?([^` ]+)`? AS legacy LEFT JOIN `?([^` ]+)`? AS current/', $query, $matches ) ) {
			$source = $this->tables[ $matches[1] ];
			$target = $this->tables[ $matches[2] ];
			foreach ( $source['rows'] as $row ) {
				$found = null;
				foreach ( $target['rows'] as $candidate ) {
					if ( $candidate['id'] === $row['id'] ) { $found = $candidate; break; }
				}
				if ( null === $found || $found !== $row ) { return $row['id']; }
			}
		}
		return null;
	}
}
$wpdb = new PrefixMigrationFixtureDB();
require dirname( __DIR__ ) . '/includes/class-erd-activator.php';

function migration_check( $condition, $label ) {
	if ( ! $condition ) { throw new Exception( $label ); }
	echo "PASS: {$label}\n";
}

$columns = array( 'id', 'title', 'created_at' );
$table_columns = new ReflectionMethod( 'ERDL_Activator', 'table_columns' );
$table_columns->setAccessible( true );
migration_check( array() === $table_columns->invoke( null, 'fixture_missing_legacy_table' ), 'A missing legacy table is detected without querying its columns' );
$row     = array( 'id' => 7, 'title' => 'Existing offer', 'created_at' => '2026-11-01 10:00:00' );
$wpdb->tables['fixture_erd_offers']  = array( 'columns' => $columns, 'rows' => array( $row ) );
$wpdb->tables['fixture_erdl_offers'] = array( 'columns' => $columns, 'rows' => array() );
$migrate = new ReflectionMethod( 'ERDL_Activator', 'migrate_legacy_tables' );
$migrate->setAccessible( true );
$table_map = array( 'fixture_erd_offers' => 'fixture_erdl_offers' );
migration_check( true === $migrate->invoke( null, $table_map ), 'Legacy table data copies and verifies before old table removal' );
migration_check( array( $row ) === $wpdb->tables['fixture_erdl_offers']['rows'], 'Migrated row content is preserved' );
migration_check( ! isset( $wpdb->tables['fixture_erd_offers'] ), 'Verified legacy table is removed' );
migration_check( true === $migrate->invoke( null, $table_map ), 'A repeated migration is safe when old tables are already gone' );

$wpdb->tables['fixture_erdl_offers']  = array( 'columns' => $columns, 'rows' => array( $row ) );
$wpdb->tables['fixture_erd_offers'] = array( 'columns' => $columns, 'rows' => array( $row ) );
$wpdb->tables['fixture_erdl_offers'] = array( 'columns' => $columns, 'rows' => array( array( 'id' => 7, 'title' => 'Conflicting row', 'created_at' => $row['created_at'] ) ) );
migration_check( false === $migrate->invoke( null, $table_map ), 'A conflicting target row stops legacy table removal' );
migration_check( isset( $wpdb->tables['fixture_erd_offers'] ), 'Conflicting migration preserves the complete legacy table' );

$GLOBALS['test_options']['erdl_settings'] = array( 'token_expiry_hours' => 24, 'new_setting' => 'current' );
$migrate_options = new ReflectionMethod( 'ERDL_Activator', 'migrate_legacy_options' );
$migrate_options->setAccessible( true );
migration_check( true === $migrate_options->invoke( null ), 'Legacy options migrate and verify' );
migration_check( 24 === $GLOBALS['test_options']['erdl_settings']['token_expiry_hours'] && 'preserved' === $GLOBALS['test_options']['erdl_settings']['custom_option'] && 'current' === $GLOBALS['test_options']['erdl_settings']['new_setting'], 'Option migration preserves legacy settings and newer values' );
migration_check( ! isset( $GLOBALS['test_options']['erd_settings'] ), 'Verified legacy option is removed' );
migration_check( '1.3.0' === $GLOBALS['test_options']['erdl_db_version'] && ! isset( $GLOBALS['test_options']['erd_db_version'] ), 'Legacy schema version is preserved under the new option name' );
migration_check( true === $migrate_options->invoke( null ), 'Option migration can be safely retried' );

class ERDL_Repository {}
$GLOBALS['registered_actions'] = array();
$GLOBALS['registered_shortcodes'] = array();
function add_action( $hook, $callback ) { $GLOBALS['registered_actions'][] = $hook; }
function add_shortcode( $tag, $callback ) { $GLOBALS['registered_shortcodes'][] = $tag; }
require dirname( __DIR__ ) . '/includes/class-erd-frontend.php';
$frontend = new ERDL_Frontend( new ERDL_Repository() );
$frontend->init();
migration_check( in_array( 'email_required_download', $GLOBALS['registered_shortcodes'], true ), 'Established shortcode remains registered' );
migration_check( in_array( 'admin_post_nopriv_erd_download', $GLOBALS['registered_actions'], true ), 'Previously emailed download action remains registered' );
migration_check( in_array( 'admin_post_nopriv_erdl_download', $GLOBALS['registered_actions'], true ), 'New prefixed download action is registered' );
$_GET = array( 'erd_status' => 'ready', 'erd_offer' => '7', 'erd_token' => 'legacy-token' );
$query_value = new ReflectionMethod( $frontend, 'query_value' );
$query_value->setAccessible( true );
migration_check( 'ready' === $query_value->invoke( $frontend, 'erdl_status', 'erd_status' ) && '7' === $query_value->invoke( $frontend, 'erdl_offer', 'erd_offer' ) && 'legacy-token' === $query_value->invoke( $frontend, 'erdl_token', 'erd_token' ), 'Previously emailed access URLs retain their old query parameters' );
$_GET = array( 'erdl_token' => '  <b>new-token</b>  ' );
migration_check( 'new-token' === $query_value->invoke( $frontend, 'erdl_token', 'erd_token' ), 'Current access query values are unslashed and sanitized' );
$_GET = array( 'erd_token' => array( 'unexpected' ) );
migration_check( null === $query_value->invoke( $frontend, 'erdl_token', 'erd_token' ), 'Non-scalar legacy query values are rejected' );
