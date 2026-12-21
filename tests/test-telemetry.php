<?php
/**
 * Tests for telemetry: the sharing choice, the report, and the Telemetry tab.
 *
 * @package Disable_REST_API
 */

use BinaryTemplar\DisableRestApi\Admin;
use BinaryTemplar\DisableRestApi\Notices;
use BinaryTemplar\DisableRestApi\Settings;
use BinaryTemplar\DisableRestApi\Telemetry;
use BinaryTemplar\DisableRestApi\Telemetry_Tab;

/**
 * Telemetry tests.
 */
class Test_Telemetry extends WP_UnitTestCase {

	/**
	 * Requests the plugin tried to send: array( url, args ).
	 *
	 * @var array
	 */
	private $sent = array();

	/**
	 * Captures outgoing requests instead of sending them.
	 */
	public function set_up() {
		parent::set_up();
		$this->sent = array();
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				$this->sent[] = array( $url, $args );
				return array(
					'response' => array( 'code' => 204 ),
					'body'     => '',
				);
			},
			10,
			3
		);
	}

	/**
	 * Clears request data.
	 */
	public function tear_down() {
		unset( $_REQUEST['_wpnonce'], $_POST['choice'], $_GET['tab'] );
		wp_clear_scheduled_hook( Telemetry::CRON );
		parent::tear_down();
	}

	/**
	 * Runs the choice handler as this user and returns where it redirected.
	 *
	 * @param string $choice Button value.
	 * @param string $role   Role of the user.
	 * @return string
	 * @throws WPDieException When the handler refuses the request.
	 */
	private function choose( $choice, $role = 'administrator' ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Telemetry_Tab::CHOOSE );
		$_POST['choice']      = $choice;
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( $location ); // Stops before the handler's exit.
			}
		);
		try {
			Telemetry_Tab::handle_choose();
		} catch ( WPDieException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			return $e->getMessage();
		}
		$this->fail( 'Expected a redirect.' );
	}

	/**
	 * Prints the settings page on a tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	private function page( $tab ) {
		$_GET['tab']      = $tab;
		$GLOBALS['title'] = 'Disable REST API Settings'; // Set by wp-admin before a page renders.
		ob_start();
		Admin::render();
		return ob_get_clean();
	}

	/**
	 * Sharing: one report right away, with our own User-Agent and no site address anywhere; the
	 * weekly send is scheduled.
	 */
	public function test_share_sends_and_schedules() {
		$settings              = Settings::defaults();
		$settings['migration'] = array(
			'at'   => 1762300000,
			'hash' => 'abc',
		);
		$settings['installed'] = 1762300000;
		update_option( Settings::OPTION, $settings );

		$this->assertSame( '', Telemetry::state() );
		$this->assertStringContainsString( 'dra_notice=telemetry-share', $this->choose( 'share' ) );

		$this->assertSame( 'yes', Telemetry::state() );
		$this->assertArrayHasKey( Telemetry::OPTION, wp_load_alloptions(), 'Autoloaded: read on every request.' );
		$this->assertNotFalse( wp_next_scheduled( Telemetry::CRON ) );
		$this->assertCount( 1, $this->sent );
		list( $url, $args ) = $this->sent[0];
		$this->assertSame( Telemetry::ENDPOINT, $url );
		$this->assertSame( 'POST', $args['method'] );
		$this->assertStringStartsWith( 'DisableRestApi/', $args['user-agent'] );
		$this->assertStringNotContainsString( wp_parse_url( home_url(), PHP_URL_HOST ), $args['user-agent'] . $args['body'] );

		$report = json_decode( $args['body'], true );
		$this->assertSame( array( 'schema', 'install_id', 'plugin_version', 'wp_version', 'php_version', 'multisite', 'rules' ), array_keys( $report ) );
		$this->assertTrue( wp_is_uuid( $report['install_id'], 4 ) );
		$this->assertSame( get_option( Telemetry::OPTION )['install_id'], $report['install_id'] );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+$/', $report['php_version'] );
		$this->assertSame( is_multisite(), $report['multisite'] );
		$this->assertArrayNotHasKey( 'migration', $report['rules'], 'Would link install IDs across an opt-out.' );
		$this->assertArrayNotHasKey( 'installed', $report['rules'], 'Would link install IDs across an opt-out.' );
		$this->assertSame( Settings::defaults()['logged_out'], $report['rules']['logged_out'] );
	}

	/**
	 * Stopping deletes the install ID, unschedules, and sends nothing more; sharing again gets a new ID.
	 */
	public function test_stop_then_share_again() {
		$this->choose( 'share' );
		$first = get_option( Telemetry::OPTION )['install_id'];

		$this->assertStringContainsString( 'dra_notice=telemetry-stop', $this->choose( 'stop' ) );
		$this->assertSame( array( 'state' => 'no' ), get_option( Telemetry::OPTION ) );
		$this->assertFalse( wp_next_scheduled( Telemetry::CRON ) );
		Telemetry::send();
		$this->assertCount( 1, $this->sent, 'Nothing is sent while off.' );

		$this->choose( 'share' );
		$this->assertNotSame( $first, get_option( Telemetry::OPTION )['install_id'] );
	}

	/**
	 * "No thanks" is final: off, nothing sent, and no more asking.
	 */
	public function test_decline() {
		$this->assertStringContainsString( 'dra_notice=telemetry-decline', $this->choose( 'decline' ) );
		$this->assertSame( 'no', Telemetry::state() );
		$this->assertSame( array(), $this->sent );
		$this->assertStringNotContainsString( 'Help improve Disable REST API', $this->page( 'overview' ) );
		$this->assertStringNotContainsString( 'dra-dot', $this->page( 'overview' ) );
		$this->assertStringNotContainsString( 'the developer behind this plugin', $this->page( 'telemetry' ), 'No pitch after "No thanks".' );
	}

	/**
	 * Only admins with a valid nonce can choose, and only one of the three choices.
	 */
	public function test_choose_refused() {
		try {
			$this->choose( 'share', 'editor' );
			$this->fail( 'An editor was allowed.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( '', Telemetry::state() );
		}
		$this->expectException( WPDieException::class );
		$this->choose( 'maybe' );
	}

	/**
	 * The weekly send comes back after being lost (e.g. deactivate and reactivate), only while sharing.
	 */
	public function test_schedule_heals() {
		Telemetry::schedule();
		$this->assertFalse( wp_next_scheduled( Telemetry::CRON ), 'Not while undecided.' );
		$this->choose( 'share' );
		wp_clear_scheduled_hook( Telemetry::CRON );
		Telemetry::schedule();
		$this->assertNotFalse( wp_next_scheduled( Telemetry::CRON ) );
	}

	/**
	 * Deactivating drops the weekly send but keeps the choice, so reactivating brings it back.
	 */
	public function test_deactivate_clears_schedule() {
		$this->choose( 'share' );
		$this->assertNotFalse( wp_next_scheduled( Telemetry::CRON ) );
		Telemetry::deactivate();
		$this->assertFalse( wp_next_scheduled( Telemetry::CRON ) );
		$this->assertSame( 'yes', Telemetry::state(), 'Still sharing.' );
		Telemetry::schedule();
		$this->assertNotFalse( wp_next_scheduled( Telemetry::CRON ) );
	}

	/**
	 * Deactivating on one site leaves the network's other sites alone; network deactivation clears them all.
	 * Through WordPress's own hook, so it also covers the registration and the argument it passes.
	 */
	public function test_network_deactivate_clears_every_site() {
		$this->skipWithoutMultisite();
		$hook  = 'deactivate_' . plugin_basename( dirname( __DIR__ ) . '/disable-json-api.php' );
		$other = self::factory()->blog->create();
		wp_schedule_event( time() + 60, 'weekly', Telemetry::CRON );
		switch_to_blog( $other );
		wp_schedule_event( time() + 60, 'weekly', Telemetry::CRON );
		restore_current_blog();

		do_action( $hook, false ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- WordPress's hook.
		$this->assertFalse( wp_next_scheduled( Telemetry::CRON ) );
		switch_to_blog( $other );
		$this->assertNotFalse( wp_next_scheduled( Telemetry::CRON ), 'Still active there.' );
		restore_current_blog();

		do_action( $hook, true ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- WordPress's hook.
		switch_to_blog( $other );
		$this->assertFalse( wp_next_scheduled( Telemetry::CRON ) );
		restore_current_blog();
	}

	/**
	 * Undecided: the invitation on our page (not the Telemetry tab, not other admin pages), and the
	 * amber dot, which stays after the invitation is dismissed.
	 */
	public function test_invitation_and_dot() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$overview = $this->page( 'overview' );
		$this->assertStringContainsString( 'Help improve Disable REST API', $overview );
		$this->assertStringContainsString( 'dra-dot', $overview );
		$this->assertStringContainsString( 'Not decided yet', $overview );
		$telemetry = $this->page( 'telemetry' );
		$this->assertStringNotContainsString( 'Help improve Disable REST API', $telemetry );
		$this->assertStringContainsString( 'the developer behind this plugin', $telemetry, 'Dave\'s note shows while undecided.' );

		ob_start();
		Notices::render();
		$this->assertStringNotContainsString( 'Help improve', ob_get_clean(), 'Never on other admin pages.' );

		$dismissed = array( Telemetry_Tab::NOTICE_KEY => Notices::pending()[ Telemetry_Tab::NOTICE_KEY ] );
		update_user_meta( get_current_user_id(), Notices::META, $dismissed );
		$overview = $this->page( 'overview' );
		$this->assertStringNotContainsString( 'Help improve Disable REST API', $overview );
		$this->assertStringContainsString( 'dra-dot', $overview, 'Still undecided.' );
	}

	/**
	 * The kill switch: a site that had opted in is switched off as by Stop sharing (install ID
	 * deleted), nothing asks or sends, and the screens say the configuration decided.
	 * In its own process, since a constant can't be undefined.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_turned_off_by_config() {
		$this->choose( 'share' );
		$this->sent = array();
		define( 'DISABLE_REST_API_TELEMETRY', false );

		Telemetry::schedule(); // Runs on init.
		$this->assertSame( array( 'state' => 'no' ), get_option( Telemetry::OPTION ) );
		$this->assertFalse( wp_next_scheduled( Telemetry::CRON ) );

		Telemetry::opt_in();
		Telemetry::send();
		$this->assertSame( array(), $this->sent );
		$this->assertSame( 'no', Telemetry::state() );

		$telemetry = $this->page( 'telemetry' );
		$this->assertStringContainsString( 'turned off by this site&#039;s configuration', $telemetry );
		$this->assertStringNotContainsString( 'Share usage data', $telemetry );
		$overview = $this->page( 'overview' );
		$this->assertStringContainsString( 'Off (set by this site&#039;s configuration)', $overview );
		$this->assertStringNotContainsString( 'Help improve Disable REST API', $overview );
		$this->assertStringNotContainsString( 'dra-dot', $overview );
	}

	/**
	 * The preview shows the same report the sender sends, with the rules as a placeholder.
	 */
	public function test_preview_matches_report() {
		$this->choose( 'share' );
		$html = $this->page( 'telemetry' );
		$this->assertStringContainsString( 'You&#039;re sharing usage data', $html );
		$this->assertStringContainsString( get_option( Telemetry::OPTION )['install_id'], $html );
		$this->assertStringContainsString( 'Stop sharing', $html );
		$this->assertStringNotContainsString( 'the developer behind this plugin', $html, 'No pitch while sharing.' );
		preg_match( '@<pre>(.*)</pre>@s', $html, $pre );
		$shown = html_entity_decode( $pre[1], ENT_QUOTES );
		$this->assertStringContainsString( '"rules": {{your_saved_rules}}', $shown );
		$sent          = json_decode( $this->sent[0][1]['body'], true );
		$sent['rules'] = 'x';
		$this->assertSame( $sent, json_decode( str_replace( '{{your_saved_rules}}', '"x"', $shown ), true ) );
	}
}
