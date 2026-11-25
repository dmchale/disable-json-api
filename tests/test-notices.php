<?php
/**
 * Tests for the admin notices (includes/admin/class-notices.php).
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Admin;
use BinaryTemplar\DisableRestApi\Notices;
use BinaryTemplar\DisableRestApi\Route_Catalog;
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
		$GLOBALS['plugin_page'] = Admin::SLUG; // On our page, where every notice shows; test_where_notices_show() covers other pages.
	}

	/**
	 * Leaves our page.
	 */
	public function tear_down() {
		unset( $GLOBALS['plugin_page'] );
		parent::tear_down();
	}

	/**
	 * Other admin pages show only lockdown and a 1.x site's upgrade notice; our page shows them all.
	 */
	public function test_where_notices_show() {
		$this->log_in( 'administrator' );
		unset( $GLOBALS['plugin_page'] );
		$this->assertSame( '', $this->render(), 'Settings that couldn\'t be used: our page only.' );

		delete_option( Settings::OPTION );
		delete_option( Settings::OPTION_REVISIONS );
		Settings::load(); // A fresh install.
		$this->assertSame( '', $this->render(), 'A fresh install: our page only.' );
		$GLOBALS['plugin_page'] = Admin::SLUG;
		$this->assertStringContainsString( 'running with its default settings', $this->render() );

		unset( $GLOBALS['plugin_page'] );
		delete_option( Settings::OPTION );
		add_option( Settings::OPTION_1X, array( 'roles' => array( 'none' => array( 'default_allow' => true ) ) ) );
		$this->assertStringContainsString( 'carried your settings over', $this->render(), 'A 1.x site: every admin page.' );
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
	 * @param string $to      Where the link goes afterwards, if anywhere.
	 * @return string
	 * @throws WPDieException When the handler refuses the request.
	 */
	private function dismiss( $key, $version, $to = '' ) {
		$_REQUEST = array_filter(
			array(
				'_wpnonce' => wp_create_nonce( Notices::DISMISS ),
				'notice'   => $key,
				'version'  => $version,
				'to'       => $to,
			)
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

		$this->assertStringContainsString( 'use its saved settings because they were damaged', $html ); // Not the apostrophe before it: WP 7.2 stopped encoding it.
		$this->assertStringContainsString( 'in use until ' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), 1700000000 ), $html );
		$this->assertStringContainsString( 'to=' . rawurlencode( Admin::url( 'settings' ) . '#unusable' ), $html, 'Following the link dismisses on the way.' );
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
	 * A 1.x site whose last save already saw every endpoint the site has: nothing to review, so the
	 * notice says so and leads to the settings instead of What changed. Until the full endpoint list
	 * has been read (Route_Catalog), the notice can't know: it shows the general wording and loads the
	 * script that reads the list.
	 */
	public function test_upgrade_notice_nothing_changed() {
		delete_option( Settings::OPTION );
		delete_option( Settings::OPTION_REVISIONS );
		$this->log_in( 'administrator' );
		unset( $GLOBALS['plugin_page'] ); // The Dashboard, say.

		$allow_list = array();
		foreach ( array_keys( rest_get_server()->get_routes() ) as $route ) {
			$allow_list[ esc_html( $route ) ] = false; // 1.x stored every route it saw, encoded.
		}
		add_option(
			Settings::OPTION_1X,
			array(
				'roles' => array(
					'none' => array(
						'default_allow' => false,
						'allow_list'    => $allow_list,
					),
				),
			)
		);

		$html = $this->render();
		$this->assertStringContainsString( 'Review what changed', $html, 'Before the endpoint list is read.' );
		$this->assertFalse( get_option( 'disable_rest_api_changed' ), 'Not frozen from an incomplete list.' );
		$this->assertTrue( wp_script_is( 'disable-rest-api-routes' ), 'Reads the list in the background.' );

		Route_Catalog::capture( rest_get_server() ); // What that background request leaves behind.
		$html = $this->render();
		$this->assertStringContainsString( 'carried your settings over', $html );
		$this->assertStringContainsString( 'nothing was changed in the upgrade', $html );
		$this->assertStringContainsString( 'notice-info', $html );
		$this->assertStringContainsString( 'to=' . rawurlencode( Admin::url() ) . '&amp;', $html );
		$this->assertStringContainsString( 'Review your settings', $html );
		$this->assertSame( array(), get_option( 'disable_rest_api_changed' )['lists'], 'Frozen, so later pages read it.' );
	}

	/**
	 * The post-upgrade notice, worded by how the site started on 2.0, until each admin dismisses it.
	 */
	public function test_upgrade_notice() {
		delete_option( Settings::OPTION );
		delete_option( Settings::OPTION_REVISIONS );
		$key = 'upgrade-' . get_current_blog_id();

		// A fresh install.
		$this->log_in( 'administrator' );
		$html = $this->render();
		$this->assertStringContainsString( 'running with its default settings', $html );
		$this->assertStringContainsString( 'notice-info', $html );
		$this->assertStringContainsString( 'is-dismissible', $html, 'Core\'s × in the corner.' );
		// Kept through wp_kses_post(), and encoded exactly once, as the browser hands it to js/notices.js.
		$this->assertMatchesRegularExpression( '/data-dra-dismiss="([^"]*)"/', $html );
		preg_match( '/data-dra-dismiss="([^"]*)"/', $html, $attribute );
		$this->assertSame( Notices::dismiss_url( $key, Notices::pending()[ $key ] ), esc_html( html_entity_decode( $attribute[1], ENT_QUOTES ) ) );
		$this->assertStringContainsString( '<p class="hide-if-js"><a class="button-link" href=', $html, 'The link only without JavaScript.' );
		$version = Notices::pending()[ $key ];
		$this->assertSame( (string) get_option( Settings::OPTION )['installed'], $version );

		// 1.x settings carried over.
		delete_option( Settings::OPTION );
		add_option(
			Settings::OPTION_1X,
			array(
				'roles' => array(
					'none' => array(
						'default_allow' => false,
						'allow_list'    => array( '/wp/v2/posts' => true ),
					),
				),
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( 'carried your settings over', $html );
		$this->assertStringContainsString( 'notice-warning', $html );

		// 1.x data that couldn't be carried over.
		delete_option( Settings::OPTION );
		update_option( Settings::OPTION_1X, 'damaged' );
		$this->assertStringContainsString( 't carry your old settings over', $this->render() );
		delete_option( Settings::OPTION );
		delete_option( Settings::OPTION_1X );
		add_option( Settings::OPTION_PRE_16, array( '/wp/v2/posts' ) );
		$this->assertStringContainsString( 't carry your old settings over', $this->render() );

		// The button dismisses on the way to the settings page, so it stops asking once followed.
		$version = Notices::pending()[ $key ];
		$this->assertStringContainsString( 'to=' . rawurlencode( Admin::url() ) . '&amp;', $this->render() );
		$this->assertSame( admin_url(), $this->dismiss( $key, 'other', 'http://evil.example/' ), 'Never redirects off-site.' );
		$this->assertSame( Admin::url(), $this->dismiss( $key, $version, Admin::url() ) );

		// Dismissed by one admin, still shown to another; editors never see it.
		$this->assertStringNotContainsString( 'old settings', $this->render() );
		$this->log_in( 'administrator' );
		$this->assertStringContainsString( 'old settings', $this->render() );
		$this->log_in( 'editor' );
		$this->assertSame( '', $this->render() );
	}

	/**
	 * An editor with a valid nonce still can't dismiss.
	 */
	public function test_dismiss_refused_for_editor() {
		$this->log_in( 'editor' );
		$this->expectException( WPDieException::class );
		$this->dismiss( 'unusable-' . get_current_blog_id(), '1' );
	}

	/**
	 * Something hooked to dra_allow_rest_api gets a warning on our page naming where it comes from:
	 * a plugin by its name, anything else by its file. Not on other admin pages, nor for editors.
	 */
	public function test_legacy_bypass_notice() {
		$this->log_in( 'administrator' );
		$this->assertStringNotContainsString( 'dra_allow_rest_api', $this->render(), 'Nothing hooked.' );

		$dir = WP_PLUGIN_DIR . '/acme-app';
		wp_mkdir_p( $dir );
		file_put_contents( "$dir/acme-app.php", "<?php\n/* Plugin Name: Acme App */\nreturn function () { return false; };\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$acme = require "$dir/acme-app.php";
		wp_cache_delete( 'plugins', 'plugins' );
		add_filter( 'dra_allow_rest_api', $acme );
		add_filter( 'dra_allow_rest_api', '__return_false', 20 );
		add_filter( 'dra_allow_rest_api', $acme, 30 ); // Listed once.

		try {
			$html = $this->render();
		} finally {
			wp_delete_file( "$dir/acme-app.php" );
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			wp_cache_delete( 'plugins', 'plugins' );
		}
		$this->assertStringContainsString( '<code>dra_allow_rest_api</code> to <code>disable_rest_api_bypass</code>', $html );
		$this->assertStringContainsString( 'Used by: Acme App (plugin), wp-includes/functions.php</p>', $html );

		unset( $GLOBALS['plugin_page'] );
		$this->assertStringNotContainsString( 'dra_allow_rest_api', $this->render(), 'Our page only.' );
		$GLOBALS['plugin_page'] = Admin::SLUG;
		$this->log_in( 'editor' );
		$this->assertStringNotContainsString( 'dra_allow_rest_api', $this->render(), 'Only for users who can change these settings.' );
	}
}
