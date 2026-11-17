<?php
/**
 * Telemetry: the opt-in usage report.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The site's sharing choice, the report, and sending it ("Opt-in usage telemetry").
 * Undecided until an admin picks: 'yes' sends once right away and then weekly; 'no' sends nothing.
 */
final class Telemetry {

	/**
	 * Option: array( 'state' => 'yes' or 'no', and while sharing 'install_id', 'since', 'last_sent' ).
	 * Missing means undecided. Autoloaded: schedule() reads it on every request.
	 */
	const OPTION = 'disable_rest_api_telemetry';

	/**
	 * Report format. 1 = 2.0.0 (initial).
	 */
	const SCHEMA = 1;

	const ENDPOINT = 'https://telemetry.binarytemplar.com/disable-rest-api/v1/report';

	/**
	 * WP-Cron hook of the weekly send.
	 */
	const CRON = 'disable_rest_api_telemetry_send';

	/**
	 * Adds the hooks.
	 */
	public static function register() {
		add_action( self::CRON, array( self::class, 'send' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	/**
	 * The site's choice: 'yes', 'no', or '' while nobody has decided.
	 *
	 * @return string
	 */
	public static function state() {
		if ( self::turned_off_by_config() ) {
			return 'no';
		}
		$stored = get_option( self::OPTION );
		return in_array( $stored['state'] ?? '', array( 'yes', 'no' ), true ) ? $stored['state'] : '';
	}

	/**
	 * Whether the site's configuration turned sharing off for good, for hosts and agencies:
	 * `define( 'DISABLE_REST_API_TELEMETRY', false );`, usually in wp-config.php. The site is then
	 * a "no" that the admin screen can't change.
	 *
	 * @return bool
	 */
	public static function turned_off_by_config() {
		return defined( 'DISABLE_REST_API_TELEMETRY' ) && ! DISABLE_REST_API_TELEMETRY;
	}

	/**
	 * When sharing was turned on, or null when it's off.
	 *
	 * @return int|null
	 */
	public static function since() {
		return 'yes' === self::state() ? (int) get_option( self::OPTION )['since'] : null;
	}

	/**
	 * Turns sharing on with a new install ID, and sends the first report right away.
	 */
	public static function opt_in() {
		if ( 'yes' === self::state() || self::turned_off_by_config() ) {
			return;
		}
		update_option(
			self::OPTION,
			array(
				'state'      => 'yes',
				'install_id' => wp_generate_uuid4(),
				'since'      => time(),
				'last_sent'  => null,
			),
			true
		);
		self::send();
		self::schedule();
	}

	/**
	 * Turns sharing off ("No thanks" or "Stop sharing"). Deletes the install ID, so opting in again
	 * can't be linked to the reports already sent.
	 */
	public static function opt_out() {
		update_option( self::OPTION, array( 'state' => 'no' ), true );
		wp_clear_scheduled_hook( self::CRON );
	}

	/**
	 * Keeps the weekly send scheduled while sharing, e.g. after the plugin was deactivated and reactivated.
	 */
	public static function schedule() {
		// A site that opted in before the constant was set: the same as Stop sharing, install ID deleted.
		if ( self::turned_off_by_config() && 'yes' === ( get_option( self::OPTION )['state'] ?? '' ) ) {
			self::opt_out();
		}
		if ( 'yes' === self::state() && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', self::CRON );
		}
	}

	/**
	 * The report. The rules leave out when the site was migrated or installed: those survive an
	 * opt-out, so they would link a new install ID to the old one.
	 *
	 * @param string $install_id The site's install ID.
	 * @return array
	 */
	public static function payload( $install_id ) {
		return array(
			'schema'         => self::SCHEMA,
			'install_id'     => $install_id,
			'plugin_version' => VERSION,
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'multisite'      => is_multisite(),
			'rules'          => array_diff_key( Settings::load(), array_flip( array( 'migration', 'installed' ) ) ),
		);
	}

	/**
	 * Sends the report, while sharing. One-way: the response is never read, and a failure just waits
	 * for next week. Sets its own User-Agent, since WordPress's default includes the site's address.
	 */
	public static function send() {
		$stored = get_option( self::OPTION );
		if ( 'yes' !== self::state() ) {
			return;
		}
		wp_remote_post(
			self::ENDPOINT,
			array(
				'blocking'   => false,
				'user-agent' => 'DisableRestApi/' . VERSION,
				'headers'    => array( 'Content-Type' => 'application/json' ),
				'body'       => wp_json_encode( self::payload( $stored['install_id'] ) ),
			)
		);
		$stored['last_sent'] = time();
		update_option( self::OPTION, $stored, true );
	}
}
