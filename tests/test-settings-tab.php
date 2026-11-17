<?php
/**
 * Tests for the Settings tab (includes/admin/class-settings-tab.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Denied_Log;
use BinaryTemplar\DisableRestApi\Notices;
use BinaryTemplar\DisableRestApi\Overview_Tab;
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
		update_option( 'disable_rest_api_telemetry', array( 'state' => 'no' ) ); // Keeps the telemetry invitation out of pending().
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
				'ask_ignore' => '1',
			)
		);
		$this->assertStringContainsString( 'dra_notice=no-changes', $url );
		$this->assertFalse( get_option( Preferences::OPTION ) );
		$this->assertSame( '', get_user_meta( get_current_user_id(), Preferences::USER_META, true ) );
	}

	/**
	 * "Ask before ignoring" is on by default, labelled "Just for you", and unticking it changes only
	 * that admin's own preference, not the site's or another admin's.
	 */
	public function test_ask_before_ignoring_is_per_admin() {
		$html = $this->render();
		$this->assertStringContainsString( 'Just for you', $html );
		$this->assertMatchesRegularExpression( '/name="ask_ignore"[^>]*checked/', $html );

		$url = $this->save_preferences(
			array(
				'revisions'  => (string) Settings::revisions_to_keep(),
				'denied_log' => 'normal',
			)
		);
		$this->assertStringContainsString( 'dra_notice=preferences-saved', $url );
		$this->assertFalse( Preferences::ask_before_ignoring() );
		$this->assertFalse( get_option( Preferences::OPTION ), 'Site preferences untouched.' );
		$this->assertDoesNotMatchRegularExpression( '/name="ask_ignore"[^>]*checked/', $this->render() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( Preferences::ask_before_ignoring(), 'Another admin still gets asked.' );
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
	 * Turning the log off clears what it had recorded, Ignored flags included; saving it off again
	 * (or anything else) doesn't touch the log.
	 */
	public function test_log_off_clears_it() {
		update_option( Denied_Log::OPTION, array( '~logged-out /wp/v2/users' => array( 'count' => 3 ) ) );
		update_option( Denied_Log::IGNORED, array( '~logged-out /wp/v2/users' => true ) );
		$this->save_preferences(
			array(
				'revisions'  => (string) Settings::revisions_to_keep(),
				'denied_log' => 'vigilant',
			)
		);
		$this->assertNotFalse( get_option( Denied_Log::OPTION ), 'Another level keeps the log.' );

		$this->save_preferences(
			array(
				'revisions'  => (string) Settings::revisions_to_keep(),
				'denied_log' => 'off',
			)
		);
		$this->assertFalse( get_option( Denied_Log::OPTION ) );
		$this->assertFalse( get_option( Denied_Log::IGNORED ) );
		$this->assertStringContainsString( 'Turning it off clears the current log.', $this->render() );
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

	/**
	 * Starts History from a fresh install on these settings, with nothing kept and no backup.
	 *
	 * @param array|null $settings Version 1; the defaults, installed at 1000000000, when null.
	 */
	private function fresh_history( $settings = null ) {
		update_option( Settings::OPTION, $settings ?? Settings::defaults() + array( 'installed' => 1000000000 ) );
		delete_option( Settings::OPTION_REVISIONS );
		delete_option( Settings::OPTION_UNUSABLE );
	}

	/**
	 * Before any save, History shows version 1: how the site started, dated by the install or the migration.
	 */
	public function test_history_version_1() {
		$this->fresh_history();
		$rows = Settings_Tab::history_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 1, $rows[0]['n'] );
		$this->assertSame( 1000000000, $rows[0]['at'] );
		$this->assertSame( '', $rows[0]['by'] );
		$this->assertSame( array( 'Starting settings' ), $rows[0]['changes'] );
		$this->assertStringContainsString( 'class="dra-current"', $this->render() );

		$this->fresh_history(
			Settings::strict_defaults() + array(
				'migration' => array(
					'at'   => 1100000000,
					'hash' => 'x',
				),
			)
		);
		$rows = Settings_Tab::history_rows();
		$this->assertSame( 1100000000, $rows[0]['at'] );
		$this->assertSame( array( 'Carried over from version 1.x of the plugin' ), $rows[0]['changes'] );
	}

	/**
	 * What changed: a new default, a count of changed rules, roles that changed alike on one line, a
	 * role no longer configured, and versions that can't be read.
	 */
	public function test_changes() {
		$before = Settings::defaults();
		$after  = $before;

		$after['logged_out'] = array(
			'default' => false,
			'routes'  => array( '/wp/v2/posts' => true ),
		);
		$after['roles']      = array(
			'editor'     => array(
				'default' => true,
				'all'     => true,
			),
			'subscriber' => array(
				'default' => true,
				'all'     => true,
			),
		);
		$this->assertSame(
			array(
				'Logged-out visitors: default is now "Block all except what I allow"',
				'Logged-out visitors: 2 rules changed',
				'Editor, Subscriber: default is now "Allow everything"',
			),
			Settings_Tab::changes( $before, $after )
		);

		$this->assertSame( array( 'Editor, Subscriber: no longer configured (full access)' ), Settings_Tab::changes( $after, array( 'roles' => array() ) + $after ) );
		$this->assertSame( array( 'No change to who can reach what' ), Settings_Tab::changes( $before, $before ) );
		$this->assertStringContainsString( 'can&#039;t be read', esc_html( Settings_Tab::changes( 'garbage', $before )[0] ) );
	}

	/**
	 * Each save makes the next numbered version, with who made it, where, and what it changed.
	 */
	public function test_history_rows() {
		$this->fresh_history();
		$admin = wp_get_current_user();
		Settings::save( Settings::strict_defaults(), 'overview' );
		Settings::save( Settings::defaults(), 'rules' );

		$rows = Settings_Tab::history_rows();
		$this->assertSame( array( 3, 2, 1 ), array_column( $rows, 'n' ) );
		$this->assertSame( $admin->display_name, $rows[0]['by'] );
		$this->assertSame( array( 'Logged-out visitors: default is now "Allow all except what I block"', 'Logged-out visitors: 1 rule changed' ), $rows[0]['changes'] );
		$this->assertStringEndsWith( '(from Overview)', end( $rows[1]['changes'] ) );
		$this->assertSame( array( 'Starting settings' ), $rows[2]['changes'] );
		$this->assertSame( 1000000000, $rows[2]['at'] );

		$html = $this->render();
		$this->assertStringNotContainsString( 'versions kept', $html );
		$this->assertSame( 1, substr_count( $html, 'class="dra-current"' ) );
	}

	/**
	 * Once the oldest versions are no longer kept, numbers stay put, and the oldest kept version
	 * still shows when and by whom it was made, just not what it changed.
	 */
	public function test_history_numbers_survive_trimming() {
		$this->fresh_history();
		Preferences::set( array( 'revisions' => 2 ) );
		Settings::save( Settings::strict_defaults(), 'rules' );
		Settings::save( Settings::defaults(), 'overview' );
		Settings::save( Settings::strict_defaults(), 'rules' );

		$rows = Settings_Tab::history_rows();
		$this->assertSame( array( 4, 3, 2 ), array_column( $rows, 'n' ) );
		$this->assertSame( wp_get_current_user()->display_name, $rows[2]['by'] );
		$this->assertNotNull( $rows[2]['at'] );
		$this->assertStringStartsWith( 'What changed isn&#039;t shown', esc_html( $rows[2]['changes'][0] ) );
	}

	/**
	 * The automatic restore is a numbered version of its own, without writing to History; the version
	 * before it, which couldn't be used, shows as not kept.
	 */
	public function test_history_automatic_version() {
		Settings::load(); // Restores the revision from set_up() (saved before versions were numbered: 1).
		$this->assertCount( 1, Settings::revisions(), 'The restore writes no revision.' );

		$rows = Settings_Tab::history_rows();
		$this->assertSame( array( 3, 2, 1 ), array_column( $rows, 'n' ) );
		$this->assertSame( 'Automatic', $rows[0]['by'] );
		$this->assertStringContainsString( 'Went back to the settings in use until', $rows[0]['changes'][0] );
		$this->assertSame( array( 'These settings couldn\'t be used later, so they weren\'t kept' ), $rows[1]['changes'] );

		// A save after the restore records it as how the version it replaced was made.
		Settings::save( Settings::defaults(), 'rules' );
		$this->assertSame( 'automatic', Settings::revisions()[0]['made']['source'] );
		$this->assertSame( array( 4, 3, 2, 1 ), array_column( Settings_Tab::history_rows(), 'n' ) );
	}

	/**
	 * 10 rows per page, with core's pager linking back to History.
	 */
	public function test_history_pages() {
		$this->fresh_history();
		foreach ( range( 1, 11 ) as $i ) {
			Settings::save( 0 === $i % 2 ? Settings::defaults() : Settings::strict_defaults(), 'rules' );
		}
		// Version rows: every row but the header and the restore panels.
		$versions = function ( $html ) {
			return substr_count( $html, '<tr' ) - substr_count( $html, '<tr class="dra-quick"' ) - 1;
		};
		$html     = $this->render();
		$this->assertSame( 10, $versions( $html ) );
		$this->assertStringContainsString( 'History pages', $html );
		$this->assertStringContainsString( 'history_page=2#dra-history', $html );

		$html = $this->render( array( 'history_page' => '2' ) );
		$this->assertSame( 2, $versions( $html ) );
		$this->assertStringContainsString( 'Starting settings', $html );
		$this->assertStringNotContainsString( 'class="dra-current"', $html );
	}

	/**
	 * Posts Restore for a version as an admin and returns where it redirected.
	 *
	 * @param int $n Version number.
	 * @return string
	 */
	private function restore( $n ) {
		$_POST = array( 'version' => (string) $n );
		$url   = $this->call( 'handle_restore', wp_create_nonce( Settings_Tab::RESTORE ) );
		$_POST = array();
		return $url;
	}

	/**
	 * Every kept, readable version but the current one gets Restore; lockdown never does.
	 */
	public function test_restore_links() {
		$this->fresh_history();
		Settings::save( Settings::lockdown(), 'rules' );
		Settings::save( Settings::strict_defaults(), 'rules' );

		$this->assertSame( array( false, false, true ), array_column( Settings_Tab::history_rows(), 'restorable' ) );
		$html = $this->render();
		$this->assertSame( 1, substr_count( $html, 'restore=1#dra-quick-1' ) );
	}

	/**
	 * A version identical to now says "Same as now", with no Restore link and no panel.
	 */
	public function test_same_as_now() {
		$this->fresh_history();
		Settings::save( Settings::strict_defaults(), 'rules' );
		Settings::save( get_option( Settings::OPTION_REVISIONS )[0]['settings'], 'rules' ); // Back to version 1.

		$this->assertSame( array( false, false, true ), array_column( Settings_Tab::history_rows(), 'same' ) );
		$html = $this->render();
		$this->assertStringContainsString( 'Same as now', $html );
		$this->assertStringNotContainsString( 'id="dra-quick-1"', $html );
		$this->assertStringContainsString( 'id="dra-quick-2"', $html );
	}

	/**
	 * Each Restore has its panel under its row, hidden until opened: with JavaScript by a click, without
	 * it by the link (restore=N), which shows that panel and turns the link into Close. Nothing changes
	 * until the panel's nonce'd form is posted.
	 */
	public function test_restore_panel() {
		$this->fresh_history();
		Settings::save( Settings::strict_defaults(), 'rules' );

		$this->assertStringContainsString( 'id="dra-quick-1" hidden>', $this->render() );

		$html = $this->render( array( 'restore' => '1' ) );
		$this->assertStringContainsString( 'id="dra-quick-1">', $html );
		$this->assertStringContainsString( 'is-open"', $html );
		$this->assertStringContainsString( 'aria-expanded="true"', $html );
		$this->assertStringContainsString( 'Restore version 1, from', $html );
		$this->assertStringContainsString( '<li>Logged-out visitors: default is now &quot;Allow all except what I block&quot;</li>', $html );
		$this->assertStringContainsString( 'name="version" value="1"', $html );
		$this->assertStringContainsString( 'value="' . Settings_Tab::RESTORE . '"', $html );
		$this->assertSame( Settings::strict_defaults(), get_option( Settings::OPTION ) );
	}

	/**
	 * Restore makes the old version current as a new version, keeps the replaced one, and says so in History.
	 */
	public function test_restore() {
		$this->assert_refused( 'handle_restore', Settings_Tab::RESTORE );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->fresh_history();
		$v1 = get_option( Settings::OPTION );
		Settings::save( Settings::strict_defaults(), 'rules' );

		$location = $this->restore( 1 );
		$this->assertStringContainsString( 'dra_notice=restored', $location );
		$this->assertStringNotContainsString( 'tab=', $location, 'Goes to Overview, which sums up the rules now.' );
		$this->assertArrayHasKey( 'restored', Overview_Tab::notices() );
		$this->assertSame( $v1, get_option( Settings::OPTION ) );
		$rows = Settings_Tab::history_rows();
		$this->assertSame( array( 3, 2, 1 ), array_column( $rows, 'n' ) );
		$this->assertSame( 'Restored version 1', $rows[0]['changes'][0] );
		$this->assertSame( Settings::strict_defaults(), Settings::version( 2 ), 'The replaced version is kept.' );

		$this->assertStringContainsString( 'dra_notice=no-changes', $this->restore( 1 ), 'Same as now: nothing to write.' );
		$this->assertCount( 2, Settings::revisions() );
		$this->assertStringContainsString( 'dra_notice=restore-unavailable', $this->restore( 99 ) );
	}

	/**
	 * A lockdown version can't be restored even by posting the form by hand.
	 */
	public function test_restore_refuses_lockdown() {
		$this->fresh_history();
		Settings::save( Settings::lockdown(), 'rules' );
		Settings::save( Settings::defaults(), 'rules' );
		$this->assertStringContainsString( 'dra_notice=restore-unavailable', $this->restore( 2 ) );
		$this->assertFalse( Settings::is_lockdown( Settings::load() ) );
	}

	/**
	 * The export file is named disable-rest-api_<x.y.z digits>_<time>.json and carries the version,
	 * schema, time and the rules, without this site's migration record and install date.
	 */
	public function test_export_file() {
		$rules                         = $this->custom_migrated();
		$rules['logged_out']['routes'] = array( '/wp/v2/users' => false );
		$this->fresh_history( $rules + array( 'installed' => 1000000000 ) );
		list( $name, $contents ) = Settings_Tab::export_file( 1794374562 );

		$this->assertSame( 'disable-rest-api_200_1794374562.json', $name, 'From 2.0-alpha: 2, 0, and 0 for the missing part.' );
		$file = json_decode( $contents, true );
		$this->assertSame( 'disable-json-api', $file['plugin'] );
		$this->assertSame( BinaryTemplar\DisableRestApi\VERSION, $file['plugin_version'] );
		$this->assertSame( Settings::SCHEMA, $file['schema'] );
		$this->assertSame( 1794374562, $file['exported_at'] );
		$expected = $rules;
		unset( $expected['migration'] );
		$this->assertSame( $expected, $file['settings'] );
		$this->assertStringContainsString( '"/wp/v2/users"', $contents, 'Slashes unescaped, so it reads like the routes.' );
	}

	/**
	 * Export needs a nonce and an admin; the tab links to it with one.
	 */
	public function test_export_refused_and_linked() {
		$this->assert_refused( 'handle_export', Settings_Tab::EXPORT );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString( 'action=' . Settings_Tab::EXPORT . '&#038;_wpnonce=', $this->render() );
	}

	/**
	 * Custom rules on a site upgraded from 1.x, with a role configured.
	 *
	 * @return array
	 */
	private function custom_migrated() {
		$settings                    = Settings::strict_defaults();
		$settings['migration']       = array(
			'at'   => 1100000000,
			'hash' => 'abc',
		);
		$settings['roles']['editor'] = array( 'default' => false );
		return $settings;
	}

	/**
	 * Start over offers Reset with a hidden panel listing what changes; without JavaScript, reset=1
	 * opens it. Nothing is offered when the rules already are the defaults.
	 */
	public function test_start_over_panel() {
		$this->fresh_history( $this->custom_migrated() );
		$html = $this->render();
		$this->assertStringContainsString( 'id="dra-quick-reset" hidden>', $html );
		$this->assertStringContainsString( 'Editor: no longer configured (full access)', $html );
		$this->assertStringContainsString( 'denied log don&#039;t change', $html );
		$this->assertStringContainsString( 'value="' . Settings_Tab::RESET . '"', $html );

		$this->assertStringContainsString( 'id="dra-quick-reset">', $this->render( array( 'reset' => '1' ) ) );

		$this->fresh_history();
		$html = $this->render();
		$this->assertStringContainsString( 'Your rules already are the defaults.', $html );
		$this->assertStringNotContainsString( 'dra-quick-reset', $html );
	}

	/**
	 * Reset needs a nonce and an admin, then stores the defaults as a new version "(from Start over)",
	 * keeping the migration record and install date; doing it again writes nothing.
	 */
	public function test_reset() {
		$this->assert_refused( 'handle_reset', Settings_Tab::RESET );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->fresh_history( $this->custom_migrated() );
		$location = $this->call( 'handle_reset', wp_create_nonce( Settings_Tab::RESET ) );
		$this->assertStringContainsString( 'dra_notice=reset-done', $location );
		$this->assertStringNotContainsString( 'tab=', $location, 'Goes to Overview, which sums up the rules now.' );
		$this->assertArrayHasKey( 'reset-done', Overview_Tab::notices() );

		$stored = get_option( Settings::OPTION );
		$this->assertSame( $this->custom_migrated()['migration'], $stored['migration'], 'Keeps the migration record (7.8).' );
		unset( $stored['migration'] );
		$this->assertSame( Settings::defaults(), $stored );
		$this->assertSame( $this->custom_migrated(), Settings::version( 1 ), 'The replaced settings are in History.' );
		$this->assertStringEndsWith( '(from Start over)', end( Settings_Tab::history_rows()[0]['changes'] ) );

		$this->assertStringContainsString( 'dra_notice=no-changes', $this->call( 'handle_reset', wp_create_nonce( Settings_Tab::RESET ) ) );
		$this->assertCount( 1, Settings::revisions() );
	}

	/**
	 * An export file wrapping these settings.
	 *
	 * @param mixed $settings The file's settings.
	 * @param array $extra    More top-level keys.
	 * @return string
	 */
	private function import_json( $settings, array $extra = array() ) {
		return wp_json_encode(
			$extra + array(
				'plugin'         => 'disable-json-api',
				'plugin_version' => '2.0.0',
				'schema'         => 1,
				'exported_at'    => 1794374562,
				'settings'       => $settings,
			)
		);
	}

	/**
	 * What we export, we import unchanged, with where it came from.
	 */
	public function test_import_reads_an_export() {
		$rules                         = $this->custom_migrated();
		$rules['logged_out']['routes'] = array( '/wp/v2/users' => false );
		$this->fresh_history( $rules );

		$read     = Settings_Tab::read_import( Settings_Tab::export_file( 1794374562 )[1] );
		$expected = $rules;
		unset( $expected['migration'] );
		$this->assertSame( $expected, $read['settings'] );
		$this->assertSame( BinaryTemplar\DisableRestApi\VERSION, $read['plugin_version'] );
		$this->assertSame( 1794374562, $read['exported_at'] );
	}

	/**
	 * Anything that isn't one of our exports, can't be read, or would lock everyone out is refused;
	 * a file from a newer version says so.
	 */
	public function test_import_refuses_bad_files() {
		$good = Settings::defaults();
		$this->assertSame( 'import-invalid', Settings_Tab::read_import( 'not json' ) );
		$this->assertSame( 'import-invalid', Settings_Tab::read_import( $this->import_json( $good, array( 'plugin' => 'other-plugin' ) ) ) );
		$this->assertSame( 'import-invalid', Settings_Tab::read_import( $this->import_json( 'garbage' ) ) );
		$this->assertSame( 'import-invalid', Settings_Tab::read_import( $this->import_json( array( 'roles' => array() ) ) ), 'No schema.' );
		$this->assertSame( 'import-invalid', Settings_Tab::read_import( $this->import_json( Settings::lockdown() ) ), 'Lockdown would block everyone.' );
		$this->assertSame( 'import-newer', Settings_Tab::read_import( $this->import_json( array( 'schema' => Settings::SCHEMA + 1 ) + $good ) ) );
	}

	/**
	 * The newer-version message names the file's version, but only plain version text gets through
	 * from the URL; anything else gets the message without it.
	 */
	public function test_import_newer_names_the_version() {
		$this->assertSame( '2.3.0', Settings_Tab::import_version( '2.3.0' ) );
		$this->assertSame( '2.0-alpha', Settings_Tab::import_version( '2.0-alpha' ) );
		foreach ( array( '', 'abc', '2.3<script>', '2 3', str_repeat( '9', 21 ), 230 ) as $bad ) {
			$this->assertSame( '', Settings_Tab::import_version( $bad ) );
		}

		$_GET = array( 'import_version' => '2.3.0' );
		$this->assertStringContainsString( 'newer version of Disable REST API (2.3.0).', Settings_Tab::notices()['import-newer'][0] );
		$_GET = array( 'import_version' => '<b>x</b>' );
		$this->assertStringContainsString( 'newer version of Disable REST API. Update', Settings_Tab::notices()['import-newer'][0] );
	}

	/**
	 * Only what the plugin stores survives: unknown keys, non-true/false values, empty or odd keys and
	 * badly named roles are dropped, and the file can't bring a migration record or install date.
	 */
	public function test_import_keeps_only_known_rules() {
		$raw = array(
			'schema'     => 1,
			'migration'  => array(
				'at'   => 1,
				'hash' => 'x',
			),
			'installed'  => 1,
			'extra'      => 'dropped',
			'logged_out' => array(
				'default' => 'yes',
				'evil'    => '<script>',
				'routes'  => array(
					'/wp/v2/posts' => true,
					'/wp/v2/pages' => 1,
					''             => true,
				),
			),
			'roles'      => array(
				'editor'   => array(
					'default'    => false,
					'namespaces' => array( 'wp/v2' => true ),
				),
				'Bad Role' => array( 'default' => true ),
				'author'   => 'garbage',
			),
		);
		$this->assertSame(
			array(
				'schema'     => 1,
				'logged_out' => array( 'routes' => array( '/wp/v2/posts' => true ) ),
				'roles'      => array(
					'editor' => array(
						'default'    => false,
						'namespaces' => array( 'wp/v2' => true ),
					),
				),
			),
			Settings_Tab::read_import( $this->import_json( $raw ) )['settings']
		);
	}

	/**
	 * Holds a checked file for the current admin, as an upload does.
	 *
	 * @param array $settings Its rules.
	 */
	private function hold_import( array $settings ) {
		set_transient(
			'disable_rest_api_import_' . get_current_user_id(),
			array(
				'plugin_version' => '2.0.0',
				'exported_at'    => 1794374562,
				'settings'       => $settings,
				'name'           => 'disable-rest-api_200_1794374562.json',
			),
			600
		);
	}

	/**
	 * After an upload, the tab opens the confirm panel under Import with the file, where it came from
	 * and what would change; a file that matches now has nothing to import.
	 */
	public function test_import_panel() {
		$this->fresh_history( $this->custom_migrated() );
		$this->hold_import( Settings::defaults() );
		$this->assertStringNotContainsString( 'dra-quick-import', $this->render(), 'Only right after an upload.' );

		$html = $this->render( array( 'import' => 'review' ) );
		$this->assertStringContainsString( 'id="dra-quick-import"', $html );
		$this->assertStringContainsString( 'disable-rest-api_200_1794374562.json', $html );
		$this->assertStringContainsString( 'Exported from version 2.0.0 on', $html );
		$this->assertStringContainsString( 'Editor: no longer configured (full access)', $html );
		$this->assertStringContainsString( 'value="' . Settings_Tab::IMPORT . '"', $html );

		$this->hold_import( array_diff_key( $this->custom_migrated(), array( 'migration' => 0 ) ) );
		$this->assertStringContainsString( 'nothing to import', $this->render( array( 'import' => 'review' ) ) );
	}

	/**
	 * Import stores the file's rules as a new version "(from Import)", keeps this site's migration record,
	 * lands on Overview and forgets the file; Cancel and an expired upload store nothing.
	 */
	public function test_import() {
		$this->assert_refused( 'handle_import', Settings_Tab::IMPORT );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->fresh_history( $this->custom_migrated() );
		$nonce = wp_create_nonce( Settings_Tab::IMPORT );

		$this->hold_import( Settings::defaults() );
		$_POST = array( 'cancel' => '1' );
		$this->call( 'handle_import', $nonce );
		$_POST = array();
		$this->assertSame( $this->custom_migrated(), get_option( Settings::OPTION ), 'Cancel stores nothing.' );
		$this->assertStringContainsString( 'dra_notice=import-expired', $this->call( 'handle_import', $nonce ), 'Cancel forgot the file.' );

		$this->hold_import( Settings::defaults() );
		$location = $this->call( 'handle_import', $nonce );
		$this->assertStringContainsString( 'dra_notice=imported', $location );
		$this->assertStringNotContainsString( 'tab=', $location );
		$this->assertArrayHasKey( 'imported', Overview_Tab::notices() );
		$this->assertSame( Settings::defaults() + array( 'migration' => $this->custom_migrated()['migration'] ), get_option( Settings::OPTION ) );
		$this->assertStringEndsWith( '(from Import)', end( Settings_Tab::history_rows()[0]['changes'] ) );
		$this->assertFalse( get_transient( 'disable_rest_api_import_' . get_current_user_id() ) );
	}

	/**
	 * An upload with no file goes back asking for one.
	 */
	public function test_import_upload_without_file() {
		$_FILES = array();
		$this->assertStringContainsString( 'dra_notice=import-no-file', $this->call( 'handle_import_upload', wp_create_nonce( Settings_Tab::IMPORT_UPLOAD ) ) );
	}
}
