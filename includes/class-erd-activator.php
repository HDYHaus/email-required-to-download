<?php
/**
 * Activation and schema setup.
 *
 * @package EmailRequiredDownload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Custom plugin tables require direct schema queries during activation and repair.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class ERDL_Activator {
	/**
	 * Create or update plugin tables and default options.
	 */
	public static function activate() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$offers_table    = $wpdb->prefix . 'erdl_offers';
		$files_table     = $wpdb->prefix . 'erdl_offer_files';
		$leads_table     = $wpdb->prefix . 'erdl_leads';
		$options_migrated = self::migrate_legacy_options();

		$sql_offers = "CREATE TABLE {$offers_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(255) NOT NULL,
			show_title tinyint(1) NOT NULL DEFAULT 0,
			description text NOT NULL,
			file_id bigint(20) unsigned NOT NULL DEFAULT 0,
			file_url text NOT NULL,
			button_text varchar(120) NOT NULL DEFAULT '',
			delivery_mode varchar(20) NOT NULL DEFAULT 'public',
			force_download tinyint(1) NOT NULL DEFAULT 0,
			use_button_colors tinyint(1) NOT NULL DEFAULT 0,
			button_bg_color varchar(20) NOT NULL DEFAULT '',
			button_text_color varchar(20) NOT NULL DEFAULT '',
			success_message text NOT NULL,
			name_required tinyint(1) NOT NULL DEFAULT 0,
			require_confirmation tinyint(1) NOT NULL DEFAULT 0,
			consent_text text NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id)
		) {$charset_collate};";

		$sql_leads = "CREATE TABLE {$leads_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			offer_id bigint(20) unsigned NOT NULL,
			email varchar(190) NOT NULL,
			name varchar(190) NOT NULL DEFAULT '',
			token varchar(255) NOT NULL,
			token_expires_at datetime NOT NULL,
			consent_given tinyint(1) NOT NULL DEFAULT 0,
			consent_text text NOT NULL,
			consent_at datetime DEFAULT NULL,
			submitted_at datetime NOT NULL,
			downloaded_at datetime DEFAULT NULL,
			download_count int(11) unsigned NOT NULL DEFAULT 0,
			email_status varchar(20) NOT NULL DEFAULT 'not_required',
			email_sent_at datetime DEFAULT NULL,
			referrer text NOT NULL,
			ip_hash varchar(128) NOT NULL DEFAULT '',
			user_agent text NOT NULL,
			PRIMARY KEY  (id),
			KEY offer_id (offer_id),
			KEY email (email),
			KEY token (token(191))
		) {$charset_collate};";

		$sql_files = "CREATE TABLE {$files_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			offer_id bigint(20) unsigned NOT NULL,
			file_id bigint(20) unsigned NOT NULL DEFAULT 0,
			file_url text NOT NULL,
			file_label varchar(255) NOT NULL DEFAULT '',
			protected_path text NOT NULL,
			mime_type varchar(100) NOT NULL DEFAULT '',
			sort_order int(11) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY offer_id (offer_id)
		) {$charset_collate};";

		dbDelta( $sql_offers );
		dbDelta( $sql_files );
		dbDelta( $sql_leads );
		self::ensure_required_columns( $offers_table, $files_table, $leads_table );
		$tables_migrated = self::migrate_legacy_tables(
			array(
				$wpdb->prefix . 'erd_offers'      => $offers_table,
				$wpdb->prefix . 'erd_offer_files' => $files_table,
				$wpdb->prefix . 'erd_leads'       => $leads_table,
			)
		);

		$settings = get_option( 'erdl_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$settings = wp_parse_args(
			$settings,
			array(
				'token_expiry_hours' => 24,
				'default_button_text' => __( 'Download', 'email-required-to-download' ),
				'ip_hash_salt'       => wp_generate_password( 32, true, true ),
			)
		);

		update_option( 'erdl_settings', $settings, false );
		$storage_ready = self::ensure_protected_directory();
		if ( $storage_ready && $tables_migrated ) {
			$storage_ready = self::migrate_legacy_protected_files( $files_table );
		} elseif ( ! $tables_migrated ) {
			$storage_ready = false;
		}
		if ( $tables_migrated ) {
			self::migrate_offer_files( $offers_table, $files_table );
		}
		$migration_ready = $options_migrated && $tables_migrated;
		update_option( 'erdl_migration_failed', ! $migration_ready, false );
		update_option( 'erdl_protected_migration_failed', ! $storage_ready, false );
		if ( $storage_ready && $migration_ready ) {
			update_option( 'erdl_db_version', ERDL_DB_VERSION, false );
		}
	}

	/** Migrate legacy options and remove each source only after confirming its new value. */
	private static function migrate_legacy_options() {
		$map = array(
			'erd_db_version'                 => 'erdl_db_version',
			'erd_settings'                   => 'erdl_settings',
			'erd_protected_migration_failed' => 'erdl_protected_migration_failed',
		);
		$success = true;
		foreach ( $map as $old_name => $new_name ) {
			$old_value = get_option( $old_name, null );
			if ( null === $old_value ) {
				continue;
			}

			$new_value = get_option( $new_name, null );
			if ( 'erd_settings' === $old_name && is_array( $old_value ) ) {
				if ( null !== $new_value && ! is_array( $new_value ) ) {
					$success = false;
					continue;
				}
				$new_value = is_array( $new_value ) ? array_merge( $old_value, $new_value ) : $old_value;
			} elseif ( 'erd_protected_migration_failed' === $old_name ) {
				$new_value = (bool) $old_value || (bool) $new_value;
			} elseif ( null === $new_value ) {
				$new_value = $old_value;
			}

			update_option( $new_name, $new_value, false );
			if ( get_option( $new_name, null ) !== $new_value ) {
				$success = false;
				continue;
			}

			delete_option( $old_name );
			if ( null !== get_option( $old_name, null ) ) {
				$success = false;
			}
		}

		return $success;
	}

	/** Copy legacy tables idempotently and drop each only after every source row matches. */
	private static function migrate_legacy_tables( array $table_map ) {
		global $wpdb;

		$success = true;
		foreach ( $table_map as $old_table => $new_table ) {
			$old_columns = self::table_columns( $old_table );
			if ( ! $old_columns ) {
				continue;
			}

			$new_columns = self::table_columns( $new_table );
			$columns     = array_values( array_intersect( $old_columns, $new_columns ) );
			if ( ! in_array( 'id', $columns, true ) || count( $columns ) !== count( $old_columns ) ) {
				$success = false;
				continue;
			}

			$wpdb->last_error = '';
			$column_placeholders = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );
			$copy_args           = array_merge( array( $new_table ), $columns, $columns, array( $old_table ) );
			$copied              = $wpdb->query(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- WPDB accepts this runtime-sized argument array for the generated %i placeholders.
					"INSERT IGNORE INTO %i ({$column_placeholders}) SELECT {$column_placeholders} FROM %i", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- This interpolates only a generated count of %i placeholders; every table and column identifier is bound below.
					$copy_args
				)
			);
			if ( false === $copied || ! empty( $wpdb->last_error ) ) {
				$success = false;
				continue;
			}

			$differences = array();
			foreach ( $columns as $column ) {
				$differences[] = 'NOT (BINARY legacy.%i <=> BINARY current.%i)';
			}
			$comparison_args = array( 'id', $old_table, $new_table, 'id', 'id', 'id' );
			foreach ( $columns as $column ) {
				$comparison_args[] = $column;
				$comparison_args[] = $column;
			}
			$wpdb->last_error = '';
			$mismatch = $wpdb->get_var( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $differences contains only fixed comparison syntax and %i tokens; identifiers are safely bound by prepare().
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- WPDB expands the runtime-sized identifier argument array for these %i placeholders.
					'SELECT legacy.%i FROM %i AS legacy LEFT JOIN %i AS current ON current.%i = legacy.%i WHERE current.%i IS NULL OR ' . implode( ' OR ', $differences ) . ' LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The dynamic fragments are fixed SQL syntax with %i identifier placeholders bound by prepare().
					$comparison_args
				)
			);
			if ( null !== $mismatch || ! empty( $wpdb->last_error ) ) {
				$success = false;
				continue;
			}

			$wpdb->last_error = '';
			$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $old_table ) );
			if ( ! empty( $wpdb->last_error ) || self::table_columns( $old_table ) ) {
				$success = false;
			}
		}

		return $success;
	}

	public static function protected_dir() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return false;
		}

		return trailingslashit( $uploads['basedir'] ) . 'email-required-to-download/protected';
	}

	public static function protected_url() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) {
			return '';
		}

		return trailingslashit( $uploads['baseurl'] ) . 'email-required-to-download/protected';
	}

	public static function ensure_protected_directory() {
		$dir = self::protected_dir();
		if ( ! $dir || ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		if ( ! file_exists( trailingslashit( $dir ) . 'index.php' ) ) {
			if ( false === file_put_contents( trailingslashit( $dir ) . 'index.php', "<?php\n// Silence is golden.\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return false;
			}
		}

		if ( ! file_exists( trailingslashit( $dir ) . '.htaccess' ) ) {
			if ( false === file_put_contents( trailingslashit( $dir ) . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder Allow,Deny\nDeny from all\n</IfModule>\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return false;
			}
		}

		return $dir;
	}

	/**
	 * Move files from the legacy wp-content location into uploads and update rows.
	 *
	 * WP_CONTENT_DIR is used only to locate files created by older plugin versions.
	 * New storage paths always come from wp_upload_dir().
	 *
	 * @param string $files_table Offer files table name.
	 * @return bool Whether all legacy files were migrated.
	 */
	private static function migrate_legacy_protected_files( $files_table ) {
		global $wpdb;

		$legacy_dir = trailingslashit( WP_CONTENT_DIR ) . 'erd-protected';
		$new_dir    = self::protected_dir();
		$old_real   = realpath( $legacy_dir );
		$new_real   = realpath( $new_dir );
		if ( ! $new_real ) {
			return false;
		}

		$table = esc_sql( $files_table );
		$rows  = $wpdb->get_results( "SELECT id, protected_path FROM {$table} WHERE protected_path <> ''" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $rows ) ) {
			return false;
		}

		$legacy_paths = array();
		foreach ( $rows as $row ) {
			$path = isset( $row->protected_path ) ? $row->protected_path : '';
			if ( '' === $path || ! $old_real || ! file_exists( $path ) ) {
				continue;
			}

			$real_path = realpath( $path );
			if ( $real_path && 0 === strpos( $real_path, trailingslashit( $old_real ) ) ) {
				$legacy_paths[ $path ] = true;
			}
		}

		foreach ( array_keys( $legacy_paths ) as $old_path ) {
			$old_real_path = realpath( $old_path );
			if ( ! $old_real_path || ! is_readable( $old_real_path ) || ! self::is_safe_protected_file( $old_real_path ) ) {
				return false;
			}

			$extension = sanitize_file_name( pathinfo( $old_real_path, PATHINFO_EXTENSION ) );
			$filename  = wp_generate_password( 48, false, false );
			if ( '' !== $extension ) {
				$filename .= '.' . $extension;
			}
			$new_path = trailingslashit( $new_real ) . $filename;
			while ( file_exists( $new_path ) ) {
				$filename = wp_generate_password( 48, false, false ) . ( '' !== $extension ? '.' . $extension : '' );
				$new_path = trailingslashit( $new_real ) . $filename;
			}

			if ( ! copy( $old_real_path, $new_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
				if ( file_exists( $new_path ) ) {
					unlink( $new_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
				return false;
			}

			$old_size = filesize( $old_real_path );
			$new_size = filesize( $new_path );
			$old_hash = hash_file( 'sha256', $old_real_path );
			$new_hash = hash_file( 'sha256', $new_path );
			if ( false === $old_size || $old_size !== $new_size || false === $old_hash || $old_hash !== $new_hash ) {
				unlink( $new_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				return false;
			}

			$result = $wpdb->update( $table, array( 'protected_path' => $new_path ), array( 'protected_path' => $old_path ), array( '%s' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( false === $result ) {
				unlink( $new_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				return false;
			}

			if ( file_exists( $old_real_path ) ) {
				if ( ! unlink( $old_real_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
					return false;
				}
			}
		}

		if ( is_dir( $legacy_dir ) ) {
			$visible_files = glob( trailingslashit( $legacy_dir ) . '*' );
			$hidden_files  = glob( trailingslashit( $legacy_dir ) . '.*' );
			$remaining     = array_merge( is_array( $visible_files ) ? $visible_files : array(), is_array( $hidden_files ) ? $hidden_files : array() );
			foreach ( $remaining as $legacy_file ) {
				if ( is_file( $legacy_file ) || is_link( $legacy_file ) ) {
					if ( ! unlink( $legacy_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
						return false;
					}
				}
			}
			$remaining_entries = scandir( $legacy_dir );
			if ( ! is_array( $remaining_entries ) || ! empty( array_diff( $remaining_entries, array( '.', '..' ) ) ) ) {
				return false;
			}
			if ( ! rmdir( $legacy_dir ) && is_dir( $legacy_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				return false;
			}
		}

		return true;
	}

	/** Reject executable content and archives before copying a file into protected storage. */
	public static function is_safe_protected_file( $path ) {
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$blocked   = array(
			'7z', 'apk', 'app', 'bat', 'bin', 'bz', 'bz2', 'cab', 'cgi', 'cmd', 'com', 'cpl', 'dll', 'dmg',
			'exe', 'gz', 'hta', 'htm', 'html', 'jar', 'js', 'jse', 'jsp', 'jspx', 'mjs', 'msi', 'php', 'php3',
			'php4', 'php5', 'php7', 'phar', 'phtml', 'pl', 'ps1', 'psm1', 'py', 'rb', 'reg', 'scf', 'sh',
			'shtml', 'svg', 'tar', 'tgz', 'vbs', 'wasm', 'wsf', 'xhtml', 'xsl', 'xslt', 'xz', 'zip',
		);

		return '' === $extension || ! in_array( $extension, $blocked, true );
	}

	public static function is_schema_current() {
		global $wpdb;

		$offers_table = $wpdb->prefix . 'erdl_offers';
		$files_table  = $wpdb->prefix . 'erdl_offer_files';
		$leads_table  = $wpdb->prefix . 'erdl_leads';

		return self::has_columns( $offers_table, array( 'delivery_mode', 'force_download' ) )
			&& self::has_columns( $files_table, array( 'protected_path', 'mime_type' ) )
			&& self::has_columns( $leads_table, array( 'email_status', 'email_sent_at' ) );
	}

	private static function ensure_required_columns( $offers_table, $files_table, $leads_table ) {
		global $wpdb;

		$offers_table = esc_sql( $offers_table );
		$files_table  = esc_sql( $files_table );
		$leads_table  = esc_sql( $leads_table );

		$columns = self::table_columns( $offers_table );
		if ( $columns && ! in_array( 'delivery_mode', $columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$offers_table} ADD delivery_mode varchar(20) NOT NULL DEFAULT 'public' AFTER button_text" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $columns && ! in_array( 'force_download', $columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$offers_table} ADD force_download tinyint(1) NOT NULL DEFAULT 0 AFTER delivery_mode" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$columns = self::table_columns( $files_table );
		if ( $columns && ! in_array( 'protected_path', $columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$files_table} ADD protected_path text NOT NULL AFTER file_label" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $columns && ! in_array( 'mime_type', $columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$files_table} ADD mime_type varchar(100) NOT NULL DEFAULT '' AFTER protected_path" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$columns = self::table_columns( $leads_table );
		if ( $columns && ! in_array( 'email_status', $columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$leads_table} ADD email_status varchar(20) NOT NULL DEFAULT 'not_required' AFTER download_count" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $columns && ! in_array( 'email_sent_at', $columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$leads_table} ADD email_sent_at datetime DEFAULT NULL AFTER email_status" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	private static function has_columns( $table, array $required ) {
		$columns = self::table_columns( $table );
		if ( ! $columns ) {
			return false;
		}

		foreach ( $required as $column ) {
			if ( ! in_array( $column, $columns, true ) ) {
				return false;
			}
		}

		return true;
	}

	private static function table_columns( $table ) {
		global $wpdb;

		$table   = esc_sql( $table );
		$exists  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( $table !== $exists ) {
			return array();
		}

		$columns = $wpdb->get_col( "DESC {$table}", 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $columns ) ? $columns : array();
	}

	private static function migrate_offer_files( $offers_table, $files_table ) {
		global $wpdb;

		$offers_table = esc_sql( $offers_table );
		$files_table  = esc_sql( $files_table );

		$offers = $wpdb->get_results( "SELECT id, file_id, file_url, title FROM {$offers_table} WHERE file_url <> ''" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $offers as $offer ) {
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$files_table} WHERE offer_id = %d LIMIT 1", absint( $offer->id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $exists ) {
				continue;
			}

			$wpdb->insert(
				$files_table,
				array(
					'offer_id'   => absint( $offer->id ),
					'file_id'    => absint( $offer->file_id ),
					'file_url'   => esc_url_raw( $offer->file_url ),
					'file_label' => sanitize_text_field( $offer->title ),
					'sort_order' => 0,
					'created_at' => current_time( 'mysql' ),
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		}
	}
}
