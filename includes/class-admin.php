<?php
/**
 * Admin: the settings page.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The settings page under Settings, with its tabs ("Admin screen: structure"). Same
 * menu location, slug and capability as 1.x, so bookmarks keep working.
 */
final class Admin {

	const SLUG = 'disable_rest_api_settings';

	const CAPABILITY = 'manage_options';

	/**
	 * The page's hook suffix, once added.
	 *
	 * @var string|false
	 */
	private static $hook = false;

	/**
	 * Adds the hooks.
	 *
	 * @param string $basename Plugin basename, for the Plugins screen link.
	 */
	public static function register( $basename ) {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_filter( "plugin_action_links_{$basename}", array( self::class, 'action_links' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Adds the page under Settings.
	 *
	 * @return string|false The page's hook suffix, or false when the user can't see it.
	 */
	public static function add_page() {
		self::$hook = add_options_page(
			__( 'Disable REST API Settings', 'disable-json-api' ),
			__( 'Disable REST API', 'disable-json-api' ),
			self::CAPABILITY,
			self::SLUG,
			array( self::class, 'render' )
		);
		return self::$hook;
	}

	/**
	 * Loads the admin stylesheet on this page only.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public static function enqueue( $hook_suffix ) {
		if ( $hook_suffix !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'disable-rest-api-admin', plugins_url( 'css/admin.css', __DIR__ ), array(), VERSION );
	}

	/**
	 * Puts a Settings link first in the plugin's row on the Plugins screen.
	 *
	 * @param array $links Action links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'disable-json-api' ) . '</a>' );
		return $links;
	}

	/**
	 * The tabs in display order, slug => label.
	 *
	 * @return array
	 */
	public static function tabs() {
		return array(
			'overview'  => __( 'Overview', 'disable-json-api' ),
			'rules'     => __( 'Rules', 'disable-json-api' ),
			'denied'    => __( 'Denied', 'disable-json-api' ),
			'telemetry' => __( 'Telemetry', 'disable-json-api' ),
			'settings'  => __( 'Settings', 'disable-json-api' ),
		);
	}

	/**
	 * The requested tab, or Overview when none or an unknown one is asked for.
	 *
	 * @return string
	 */
	public static function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which tab to show.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		return array_key_exists( $tab, self::tabs() ) ? $tab : 'overview';
	}

	/**
	 * URL of the page, optionally on a tab.
	 *
	 * @param string $tab Tab slug, or '' for the landing tab.
	 * @return string
	 */
	public static function url( $tab = '' ) {
		$url = admin_url( 'options-general.php?page=' . self::SLUG );
		return '' === $tab ? $url : add_query_arg( 'tab', $tab, $url );
	}

	/**
	 * Prints the page. WordPress has already checked the capability before calling this.
	 */
	public static function render() {
		$tabs    = self::tabs();
		$current = self::current_tab();
		?>
		<div class="wrap dra-wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Settings tabs', 'disable-json-api' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<?php if ( $slug === $current ) : ?>
						<a href="<?php echo esc_url( self::url( $slug ) ); ?>" class="nav-tab nav-tab-active" aria-current="page"><?php echo esc_html( $label ); ?></a>
					<?php else : ?>
						<a href="<?php echo esc_url( self::url( $slug ) ); ?>" class="nav-tab"><?php echo esc_html( $label ); ?></a>
					<?php endif; ?>
				<?php endforeach; ?>
			</nav>
			<?php if ( 'overview' === $current ) : ?>
				<?php self::render_overview(); ?>
			<?php else : ?>
				<h2><?php echo esc_html( $tabs[ $current ] ); ?></h2>
				<p><?php esc_html_e( 'This tab is not built yet.', 'disable-json-api' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Prints the Overview tab: who can reach the API, one fixed text per row.
	 */
	private static function render_overview() {
		$settings = Settings::load();
		$roles    = $settings['roles'] ?? null;
		$names    = array_map( 'translate_user_role', wp_roles()->get_names() );
		$visitors = self::reach( $settings['logged_out'] ?? null );
		// Status colour only means "needs your action": letting visitors reach everything turns the plugin off for them.
		$visitors['warn'] = $visitors['open'];
		$rows             = array( __( 'Logged-out visitors', 'disable-json-api' ) => $visitors );
		// shortcut: a malformed roles list (hand-edited) shows no role rows at all; Access denies every role then.
		$roles = is_array( $roles ) ? $roles : array();
		foreach ( array_intersect_key( $names, $roles ) as $slug => $name ) {
			$rows[ $name ] = self::reach( $roles[ $slug ] );
		}
		$unmanaged = is_array( $settings['roles'] ?? null ) ? array_values( array_diff_key( $names, $roles ) ) : array();
		?>
		<section class="dra-box" aria-labelledby="dra-who">
			<div class="dra-box-h"><h2 id="dra-who"><?php esc_html_e( 'Who can reach your REST API', 'disable-json-api' ); ?></h2></div>
			<?php foreach ( $rows as $who => $reach ) : ?>
				<div class="dra-row">
					<div class="dra-who"><?php echo esc_html( $who ); ?></div>
					<div>
						<?php self::state( $reach['text'], $reach['open'], ! empty( $reach['warn'] ) ); ?>
						<p class="dra-desc"><?php echo esc_html( $reach['desc'] ); ?></p>
					</div>
				</div>
			<?php endforeach; ?>
			<?php if ( $unmanaged ) : ?>
				<div class="dra-row">
					<div class="dra-who">
						<?php
						/* translators: %s: number of roles */
						echo esc_html( sprintf( _n( '%s role not configured yet', '%s roles not configured yet', count( $unmanaged ), 'disable-json-api' ), number_format_i18n( count( $unmanaged ) ) ) );
						?>
					</div>
					<div>
						<?php self::state( __( 'Full access for now', 'disable-json-api' ), true, true ); ?>
						<p class="dra-desc"><?php echo esc_html( wp_sprintf( '%l', $unmanaged ) ); ?></p>
					</div>
					<div class="dra-actions"><a class="button" href="<?php echo esc_url( self::url( 'rules' ) ); ?>"><?php esc_html_e( 'Manage a role', 'disable-json-api' ); ?></a></div>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Prints a status with its lock icon. The icon shows the shape (open when nothing is blocked); the
	 * colour only means "needs your action", never "secure" (status colour).
	 *
	 * @param string $text Status text.
	 * @param bool   $open Whether everything gets through.
	 * @param bool   $warn Whether the admin should act on it.
	 */
	private static function state( $text, $open, $warn ) {
		printf(
			'<span class="dra-state%1$s"><span class="dashicons %2$s" aria-hidden="true"></span>%3$s</span>',
			$warn ? ' is-warn' : '',
			$open ? 'dashicons-unlock' : 'dashicons-lock',
			esc_html( $text )
		);
	}

	/**
	 * What one role (or logged-out visitors) can reach, as one of a few fixed texts
	 * (status text is chosen, never composed). The count is the rules that go against the default;
	 * a rule matching the default changes nothing, so it isn't counted.
	 *
	 * @param mixed $rules One role's rules.
	 * @return array `text`, its explanation `desc`, and `open` when nothing is blocked.
	 */
	public static function reach( $rules ) {
		$rules = is_array( $rules ) ? $rules : array();
		$allow = true === ( $rules['default'] ?? null ); // Same as Rule_Evaluator: only true allows.
		$count = 0;
		foreach ( array( 'namespaces', 'prefixes', 'routes' ) as $level ) {
			foreach ( (array) ( $rules[ $level ] ?? array() ) as $value ) {
				$count += (int) ( ( true === $value ) !== $allow );
			}
		}
		$n = number_format_i18n( $count );

		// The fresh-install default: the user endpoints are the one thing blocked.
		if ( $allow && 1 === $count && false === ( $rules['prefixes']['/wp/v2/users'] ?? null ) ) {
			$text = __( 'Everything except user accounts', 'disable-json-api' );
			$desc = __( 'The endpoints that list usernames are blocked. Everything else keeps working.', 'disable-json-api' );
		} elseif ( $allow && ! $count ) {
			$text = __( 'Everything', 'disable-json-api' );
			$desc = __( 'Nothing is blocked.', 'disable-json-api' );
		} elseif ( $allow ) {
			/* translators: %s: number of blocking rules */
			$text = sprintf( _n( 'Everything except %s blocked', 'Everything except %s blocked', $count, 'disable-json-api' ), $n );
			$desc = __( 'New endpoints are allowed until you block them.', 'disable-json-api' );
		} elseif ( ! $count ) {
			$text = __( 'Nothing at all', 'disable-json-api' );
			$desc = __( 'Every endpoint is blocked.', 'disable-json-api' );
		} else {
			/* translators: %s: number of allowing rules */
			$text = sprintf( _n( 'Nothing except %s allowed', 'Nothing except %s allowed', $count, 'disable-json-api' ), $n );
			$desc = __( 'New endpoints stay blocked until you allow them.', 'disable-json-api' );
		}

		return array(
			'text' => $text,
			'desc' => $desc,
			'open' => $allow && ! $count,
		);
	}
}
