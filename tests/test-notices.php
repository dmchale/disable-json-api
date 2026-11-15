<?php
/**
 * Tests for the admin notices (includes/admin/class-notices.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Notices;
use BinaryTemplar\DisableRestApi\Settings;

/**
 * Notice tests (6.6 and "Prominent upgrade warning": who sees it and per-user dismissal).
 */
class Test_Notices extends WP_UnitTestCase {

	/**
	 * Stores a revision and damaged settings, so the next load restores the revision.
	 */
	public function set_up() {
		parent::set_up();
		add_option(
			Settings::OPTION_REVISIONS,
			array(
				array(
					'at'       => 1700000000,
					'user'     => 1,
					'settings' => Settings::strict_defaults(),
				),
			)
		);
		add_option( Settings::OPTION, 'damaged' );
		add_option( 'disable_rest_api_telemetry', array( 'state' => 'no' ) ); // Keeps the telemetry invitation out of these counts.
	}

	/**
	 * Prints the notices.
	 *
	 * @return string
	 */
	private function render() {
		ob_start();
		Notices::render();
		return ob_get_clean();
	}

	/**
	 * Logs in a new user with this role.
	 *
	 * @param string $role Role slug.
	 * @return int User ID.
	 */
	private function log_in( $role ) {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );
		return $user;
	}

	/**
	 * Dismisses as the current user through the plain link, and returns where it went back to.
	 *
	 * @param string $key     Notice key.
	 * @param string $version Version.
	 * @return string
	 * @throws WPDieException When the handler refuses the request.
	 */
	private function dismiss( $key, $version ) {
		$_REQUEST = array(
			'_wpnonce' => wp_create_nonce( Notices::DISMISS ),
			'notice'   => $key,
			'version'  => $version,
		);
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location ); // Stops before the handler's exit.
			}
		);
		try {
			Notices::handle_dismiss();
		} catch ( WPDieException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			return $e->getMessage();
		}
		$this->fail( 'Expected a redirect.' );
	}

	/**
	 * Admins see what happened, what's in use instead and where the unusable settings are kept;
	 * users who can't change the settings see nothing.
	 */
	public function test_admin_sees_restore_notice() {
		$this->log_in( 'administrator' );
		$html = $this->render();

		$this->assertStringContainsString( 'couldn&#039;t use its saved settings because they were damaged', $html );
		$this->assertStringContainsString( 'in use until ' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), 1700000000 ), $html );
		$this->assertStringContainsString( 'tab=settings#unusable', $html );
		$this->assertStringContainsString( 'dra-dismiss', $html );

		$this->log_in( 'editor' );
		$this->assertSame( '', $this->render() );
	}

	/**
	 * Settings from a newer version say so instead of "damaged".
	 */
	public function test_newer_schema_says_so() {
		update_option( Settings::OPTION, array( 'schema' => Settings::SCHEMA + 1 ) );
		$this->log_in( 'administrator' );
		$this->assertStringContainsString( 'saved by a newer version of the plugin', $this->render() );
	}

	/**
	 * A dismissal hides the notice for that admin only, and a later incident shows again.
	 */
	public function test_dismiss_is_per_user_and_per_incident() {
		$this->log_in( 'administrator' );
		$pending = Notices::pending();
		$this->assertCount( 1, $pending );
		$key     = key( $pending );
		$version = current( $pending );

		$this->dismiss( $key, $version );
		$this->assertSame( '', $this->render() );

		$this->log_in( 'administrator' );
		$this->assertNotSame( '', $this->render(), 'Another admin still sees it.' );

		$backup       = Settings::unusable();
		$backup['at'] = $backup['at'] + 60;
		update_option( Settings::OPTION_UNUSABLE, $backup );
		$this->log_in( 'administrator' );
		$this->dismiss( $key, $version ); // The old version: ignored.
		$this->assertNotSame( '', $this->render(), 'A new incident shows again.' );
	}

	/**
	 * Through admin-ajax (js/notices.js), dismissing answers with JSON success instead of redirecting.
	 */
	public function test_dismiss_by_ajax() {
		$this->log_in( 'administrator' );
		$pending  = Notices::pending();
		$_REQUEST = array(
			'_wpnonce' => wp_create_nonce( Notices::DISMISS ),
			'notice'   => key( $pending ),
			'version'  => current( $pending ),
		);
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function () {
					throw new WPDieException( 'ajax done' ); // Stops where admin-ajax would exit.
				};
			}
		);

		ob_start();
		try {
			Notices::handle_dismiss();
			$this->fail( 'Expected the ajax response to end the request.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( '{"success":true}', ob_get_clean() );
		}
		$this->assertSame( array(), Notices::pending() );
	}

	/**
	 * The dismiss link needs a valid nonce and the capability.
	 */
	public function test_dismiss_refused_without_nonce_or_capability() {
		$this->log_in( 'administrator' );
		$pending  = Notices::pending();
		$_REQUEST = array(
			'notice'  => key( $pending ),
			'version' => current( $pending ),
		);
		$this->expectException( WPDieException::class );
		Notices::handle_dismiss();
	}

	/**
	 * Puts the site in lockdown: History has entries, none usable.
	 */
	private function lock_down() {
		update_option(
			Settings::OPTION_REVISIONS,
			array(
				array(
					'at'       => 1,
					'user'     => 1,
					'settings' => 'garbage',
				),
			)
		);
		$this->assertTrue( Settings::is_lockdown( Settings::load() ) );
	}

	/**
	 * Lockdown shows its own notice with the reset form, not the restore notice, and nothing to dismiss.
	 */
	public function test_lockdown_notice() {
		$this->lock_down();
		$this->log_in( 'administrator' );
		$html = $this->render();

		$this->assertStringContainsString( 'The REST API is locked down for everyone.', $html );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'name="action" value="' . Notices::RESET_LOCKDOWN . '"', $html );
		$this->assertStringContainsString( 'data-dra-confirm=', $html );
		$this->assertStringContainsString( 'tab=settings#unusable', $html );
		$this->assertStringNotContainsString( 'dra-dismiss', $html );
		$this->assertSame( array(), Notices::pending() );

		$this->log_in( 'editor' );
		$this->assertSame( '', $this->render() );
	}

	/**
	 * Calls the reset handler as an admin and returns where it redirected.
	 *
	 * @return string
	 * @throws WPDieException When the handler refuses the request.
	 */
	private function reset_lockdown() {
		$this->log_in( 'administrator' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Notices::RESET_LOCKDOWN );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location ); // Stops before the handler's exit.
			}
		);
		try {
			Notices::handle_reset_lockdown();
		} catch ( WPDieException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			return $e->getMessage();
		}
		$this->fail( 'Expected a redirect.' );
	}

	/**
	 * "Start from the defaults" stores the defaults with the lockdown kept in History, and the notice goes.
	 */
	public function test_reset_lockdown() {
		$this->lock_down();
		$this->assertStringContainsString( 'dra_notice=lockdown-reset', $this->reset_lockdown() );

		$this->assertSame( Settings::defaults(), get_option( Settings::OPTION ) );
		$this->assertSame( Settings::lockdown(), get_option( Settings::OPTION_REVISIONS )[0]['settings'] );
		$this->assertSame( '', $this->render() );
	}

	/**
	 * Outside lockdown the reset does nothing, so it can never reset real settings.
	 */
	public function test_reset_ignored_outside_lockdown() {
		Settings::load(); // Restores the revision from set_up().
		$this->reset_lockdown();
		$this->assertSame( Settings::strict_defaults(), get_option( Settings::OPTION ) );
	}

	/**
	 * An editor with a valid nonce still can't dismiss.
	 */
	public function test_dismiss_refused_for_editor() {
		$this->log_in( 'editor' );
		$this->expectException( WPDieException::class );
		$this->dismiss( 'unusable-' . get_current_blog_id(), '1' );
	}
}
