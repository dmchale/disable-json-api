<?php
/**
 * Tests for the Settings tab (includes/admin/class-settings-tab.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Denied_Log;
use BinaryTemplar\DisableRestApi\Notices;
use BinaryTemplar\DisableRestApi\Preferences;
use BinaryTemplar\DisableRestApi\Settings;
use BinaryTemplar\DisableRestApi\Settings_Tab;

/**
 * Settings tab: "Settings that couldn't be used" (6.6 and "Settings tab details").
 */
class Test_Settings_Tab extends WP_UnitTestCase {

	/**
	 * Stores a revision and damaged settings, so the next load restores the revision and keeps a backup.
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
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Clears request data.
	 */
	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Prints the tab.
	 *
	 * @param array $get Query args.
	 * @return string
	 */
	private function render( array $get = array() ) {
		$_GET = $get;
		Settings::load();
		ob_start();
		Settings_Tab::render();
		return ob_get_clean();
	}

	/**
	 * Calls a handler with this nonce and returns where it redirected.
	 *
	 * @param string      $handler Method name.
	 * @param string|null $nonce   Nonce, or null for none.
	 * @return string
	 * @throws WPDieException When the handler refuses the request.
	 */
	private function call( $handler, $nonce ) {
		$_REQUEST['_wpnonce'] = $nonce;
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location ); // Stops before the handler's exit.
			}
		);
		try {
			Settings_Tab::$handler();
		} catch ( WPDieException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			return $e->getMessage();
		}
		$this->fail( 'Expected a redirect.' );
	}

	/**
	 * Asserts the handler refuses a missing nonce, and an editor with a valid one, changing nothing.
	 *
	 * @param string $handler Method name.
	 * @param string $action  Nonce action.
	 */
	private function assert_refused( $handler, $action ) {
		Settings::load();
		foreach ( array( null, 'editor' ) as $editor ) {
			if ( $editor ) {
				wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			}
			try {
				$this->call( $handler, $editor ? wp_create_nonce( $action ) : null );
				$this->fail( 'Expected the request to be refused.' );
			} catch ( WPDieException $e ) {
				$this->assertNotNull( Settings::unusable() );
			}
		}
	}

	/**
	 * No backup, no section.
	 */
	public function test_no_section_without_backup() {
		update_option( Settings::OPTION, Settings::defaults() );
		$this->assertStringNotContainsString( 'id="unusable"', $this->render() );
	}

	/**
	 * The section says what happened, when, and what's in use instead, with Download and a confirmed Delete.
	 */
	public function test_section_shows_backup() {
		$html   = $this->render();
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		$this->assertStringContainsString( 'id="unusable"', $html );
		$this->assertStringContainsString( 'damaged and couldn&#039;t be read', $html );
		$this->assertStringContainsString( wp_date( $format, Settings::unusable()['at'] ), $html );
		$this->assertStringContainsString( 'in use until ' . wp_date( $format, 1700000000 ) . ', from History', $html );
		$this->assertStringContainsString( 'action=' . Settings_Tab::DOWNLOAD_UNUSABLE, $html );
		$this->assertStringContainsString( 'value="' . Settings_Tab::DELETE_UNUSABLE . '"', $html );
		$this->assertStringContainsString( 'The notice about them goes away too.', $html );
		$this->assertStringNotContainsString( 'If you contact support', $html );
	}

	/**
	 * Settings from a newer version say so.
	 */
	public function test_newer_says_so() {
		update_option( Settings::OPTION, array( 'schema' => Settings::SCHEMA + 1 ) );
		$this->assertStringContainsString( 'saved by a newer version of this plugin', $this->render() );
	}

	/**
	 * In lockdown there's no "Instead using" (the lockdown notice says it), and the support hint shows.
	 */
	public function test_lockdown() {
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
		$html = $this->render();
		$this->assertStringNotContainsString( 'Instead using', $html );
		$this->assertStringContainsString( 'If you contact support', $html );
	}

	/**
	 * Delete needs a nonce and an admin, then removes the backup, and the restore notice goes with it.
	 */
	public function test_delete() {
		$this->assert_refused( 'handle_delete_unusable', Settings_Tab::DELETE_UNUSABLE );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNotEmpty( Notices::pending() );
		$location = $this->call( 'handle_delete_unusable', wp_create_nonce( Settings_Tab::DELETE_UNUSABLE ) );

		$this->assertStringContainsString( 'tab=settings', $location );
		$this->assertStringContainsString( 'dra_notice=unusable-deleted', $location );
		$this->assertFalse( get_option( Settings::OPTION_UNUSABLE ) );
		$this->assertSame( array(), Notices::pending() );
		$this->assertSame( Settings::strict_defaults(), get_option( Settings::OPTION ), 'The settings in use don\'t change.' );
		$this->assertStringContainsString( 'Deleted the settings', $this->render( array( 'dra_notice' => 'unusable-deleted' ) ) );
	}

	/**
	 * Posts the Preferences form as an admin and returns where it redirected.
	 *
	 * @param array $post Form fields.
	 * @return string
	 */
	private function save_preferences( array $post ) {
		$_POST = $post;
		$url   = $this->call( 'handle_preferences', wp_create_nonce( Settings_Tab::PREFERENCES ) );
		$_POST = array();
		return $url;
	}

	/**
	 * The form shows what's in effect: WordPress's revision setting (up to 50) and the Normal log level.
	 */
	public function test_preferences_show_effective_values() {
		$html = $this->render();
		$this->assertStringContainsString( 'name="revisions"', $html );
		$this->assertStringContainsString( 'value="' . Settings::revisions_to_keep() . '"', $html );
		$this->assertMatchesRegularExpression( '/value="normal"[^>]*checked/', $html );
	}

	/**
	 * Anything but a whole number from 1 to 50 refuses the whole save, never clamped (6.6).
	 */
	public function test_invalid_revisions_refused() {
		foreach ( array( '0', '51', 'abc', '5.5', '' ) as $bad ) {
			$url = $this->save_preferences(
				array(
					'revisions'  => $bad,
					'denied_log' => 'off',
				)
			);
			$this->assertStringContainsString( 'dra_notice=revisions-invalid', $url, $bad );
		}
		$this->assertFalse( get_option( Preferences::OPTION ) );
	}

	/**
	 * Saving the form untouched writes nothing, so the count keeps following WordPress's setting.
	 */
	public function test_untouched_save_writes_nothing() {
		$url = $this->save_preferences(
			array(
				'revisions'  => (string) Settings::revisions_to_keep(),
				'denied_log' => 'normal',
			)
		);
		$this->assertStringContainsString( 'dra_notice=no-changes', $url );
		$this->assertFalse( get_option( Preferences::OPTION ) );
	}

	/**
	 * Changed values are stored and take effect; an unknown log level is ignored.
	 */
	public function test_save_preferences() {
		$this->assertStringContainsString(
			'dra_notice=preferences-saved',
			$this->save_preferences(
				array(
					'revisions'  => '7',
					'denied_log' => 'vigilant',
				)
			)
		);
		$this->assertSame( 7, Settings::revisions_to_keep() );
		$this->assertSame( 'vigilant', Denied_Log::level() );

		$this->save_preferences(
			array(
				'revisions'  => '3',
				'denied_log' => 'bogus',
			)
		);
		$this->assertSame( 3, Settings::revisions_to_keep() );
		$this->assertSame( 'vigilant', Denied_Log::level() );
	}

	/**
	 * Preferences needs a nonce and an admin.
	 */
	public function test_preferences_refused() {
		$_POST = array( 'revisions' => '7' );
		$this->assert_refused( 'handle_preferences', Settings_Tab::PREFERENCES );
		$this->assertFalse( get_option( Preferences::OPTION ) );
	}

	/**
	 * Download needs a nonce and an admin; with no backup left it goes back with a message.
	 * (The download itself ends with exit, so it's checked by hand, not here.)
	 */
	public function test_download_refused_or_gone() {
		$this->assert_refused( 'handle_download_unusable', Settings_Tab::DOWNLOAD_UNUSABLE );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_option( Settings::OPTION_UNUSABLE );
		$location = $this->call( 'handle_download_unusable', wp_create_nonce( Settings_Tab::DOWNLOAD_UNUSABLE ) );
		$this->assertStringContainsString( 'dra_notice=unusable-gone', $location );
	}
}
