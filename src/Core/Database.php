<?php
/**
 * Database management for custom tables.
 *
 * @package Carticy\CheckoutShield\Core
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles database table creation and management.
 */
final class Database {

	/**
	 * Database version option key.
	 */
	private const DB_VERSION_KEY = 'carticy_checkout_shield_db_version';

	/**
	 * Current database version.
	 *
	 * 1.0.0 - Initial blocklist table.
	 * 1.1.0 - Added events table (attack timeline) and blocklist expires_at column.
	 */
	private const DB_VERSION = '1.1.0';

	/**
	 * Get the blocklist table name.
	 *
	 * @return string
	 */
	public static function get_blocklist_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'carticy_ccs_blocklist';
	}

	/**
	 * Get the events table name (attack timeline / enforcement log).
	 *
	 * @return string
	 */
	public static function get_events_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'carticy_ccs_events';
	}

	/**
	 * Whether the plugin's schema has ever been installed on this site.
	 *
	 * Every load runs maybe_upgrade(), so this is true on any site the plugin
	 * has already run on, and false only before its first run.
	 *
	 * @return bool
	 */
	public static function is_installed(): bool {
		return false !== get_option( self::DB_VERSION_KEY );
	}

	/**
	 * Check if database needs upgrade and run it.
	 */
	public static function maybe_upgrade(): void {
		$installed_version = get_option( self::DB_VERSION_KEY, '0' );

		if ( version_compare( $installed_version, self::DB_VERSION, '<' ) ) {
			self::create_tables();
			update_option( self::DB_VERSION_KEY, self::DB_VERSION );
		}
	}

	/**
	 * Create database tables.
	 */
	public static function create_tables(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$blocklist_table = self::get_blocklist_table();
		$events_table    = self::get_events_table();

		// Blocklist table. The expires_at column (added in 1.1.0) lets an entry
		// auto-release: NULL means permanent, a timestamp means the checker
		// ignores it once that moment passes. dbDelta adds the column in place
		// on existing installs.
		$blocklist_sql = "CREATE TABLE {$blocklist_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			type VARCHAR(20) NOT NULL,
			value VARCHAR(255) NOT NULL,
			value_secondary VARCHAR(255) DEFAULT NULL,
			reason TEXT DEFAULT NULL,
			source_order_id BIGINT UNSIGNED DEFAULT NULL,
			created_by BIGINT UNSIGNED DEFAULT NULL,
			created_at DATETIME NOT NULL,
			expires_at DATETIME DEFAULT NULL,
			PRIMARY KEY (id),
			INDEX idx_type_value (type, value(100)),
			INDEX idx_type (type),
			INDEX idx_source_order (source_order_id),
			INDEX idx_expires_at (expires_at)
		) {$charset_collate};";

		// Events table, the enforcement timeline behind the Activity tab and the
		// live panel. Records blocks/bans only (never routine passes), so it stays
		// small; a daily prune keeps it bounded. All personal data is stored
		// pre-masked, so no row ever holds a full IP or raw email.
		$events_sql = "CREATE TABLE {$events_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			surface VARCHAR(20) NOT NULL,
			reason VARCHAR(40) NOT NULL,
			email_masked VARCHAR(255) DEFAULT NULL,
			ip_masked VARCHAR(64) DEFAULT NULL,
			payment_method VARCHAR(50) DEFAULT NULL,
			proof_group CHAR(16) DEFAULT NULL,
			PRIMARY KEY (id),
			INDEX idx_created_at (created_at),
			INDEX idx_surface (surface)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $blocklist_sql );
		dbDelta( $events_sql );
	}

	/**
	 * Drop database tables (for uninstall).
	 */
	public static function drop_tables(): void {
		global $wpdb;

		$blocklist_table = self::get_blocklist_table();
		$events_table    = self::get_events_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is safe internal constant.
		$wpdb->query( "DROP TABLE IF EXISTS {$blocklist_table}" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is safe internal constant.
		$wpdb->query( "DROP TABLE IF EXISTS {$events_table}" );

		delete_option( self::DB_VERSION_KEY );
	}
}
