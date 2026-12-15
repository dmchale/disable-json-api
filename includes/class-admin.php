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
 * The settings page under Settings, with its tabs. Same menu location, slug and capability as 1.x,
 * so bookmarks keep working. Owns the page frame; each tab's content and form handling lives in its
 * own class under includes/admin/.
 */
final class Admin {

	const SLUG = 'disable_rest_api_settings';

	const CAPABILITY = 'manage_options';

	/**
	 * Query arg naming the message to show after a form handler redirects back.
	 */
	const NOTICE = 'dra_notice';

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
		add_filter( 'removable_query_args', array( self::class, 'removable_query_args' ) );
		Overview_Tab::register();
		Rules_Tab::register();
		What_Changed_Tab::register();
		Inactive_Rules_Tab::register();
		Denied_Tab::register();
		Telemetry_Tab::register();
		Settings_Tab::register();
		Notices::register();
	}

	/**
	 * Lets WordPress drop the message key from the address bar, so a reload or bookmark doesn't show it again.
	 *
	 * @param string[] $args Query args WordPress removes after the page loads.
	 * @return string[]
	 */
	public static function removable_query_args( $args ) {
		$args[] = self::NOTICE;
		return $args;
	}

	/**
	 * Sends a form handler back to the page with a message key, and stops.
	 *
	 * @param string $notice Key of one of the tab's messages.
	 * @param string $tab    Tab slug, or '' for the landing tab.
	 * @param array  $args   More query args, e.g. which role the tab shows.
	 * @param string $anchor Element id to scroll to, e.g. a panel that opens further down; '' for none.
	 */
	public static function redirect( $notice, $tab = '', array $args = array(), $anchor = '' ) {
		wp_safe_redirect( add_query_arg( array( self::NOTICE => $notice ) + $args, self::url( $tab ) ) . ( '' === $anchor ? '' : '#' . $anchor ) );
		exit;
	}

	/**
	 * Prints the message the redirect asked for, if it's one of the tab's own; anything else shows nothing.
	 * Messages are fixed texts chosen by key, never text from the URL.
	 *
	 * @param array $notices The tab's messages: key => array( text, type ), type as for wp_admin_notice().
	 */
	public static function notice( array $notices ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks one of our fixed messages.
		$key = isset( $_GET[ self::NOTICE ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE ] ) ) : '';
		if ( ! isset( $notices[ $key ] ) ) {
			return;
		}
		// WordPress moves notices up under the page title.
		wp_admin_notice(
			$notices[ $key ][0],
			array(
				'type'        => $notices[ $key ][1],
				'dismissible' => true,
			)
		);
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
	 * Whether the current admin page is ours (core sets $plugin_page from `?page=`).
	 *
	 * @return bool
	 */
	public static function is_page() {
		return isset( $GLOBALS['plugin_page'] ) && self::SLUG === $GLOBALS['plugin_page'];
	}

	/**
	 * Loads the admin stylesheet and script on this page only.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public static function enqueue( $hook_suffix ) {
		if ( $hook_suffix !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'disable-rest-api-admin', plugins_url( 'css/admin.css', __DIR__ ), array(), VERSION );
		wp_enqueue_script( 'disable-rest-api-admin', plugins_url( 'js/admin.js', __DIR__ ), array( 'wp-i18n' ), VERSION, array( 'in_footer' => true ) );
		wp_set_script_translations( 'disable-rest-api-admin', 'disable-json-api' );
		Route_Catalog::enqueue_refresh( true );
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
	 * Roles that can change these settings. Their users always get full access (Dispatch_Guard), so
	 * the tabs show them as "always full access" and never as something to configure.
	 *
	 * @return string[] Role slugs.
	 */
	public static function locked_roles() {
		$locked = array();
		foreach ( wp_roles()->role_objects as $slug => $role ) {
			if ( $role->has_cap( self::CAPABILITY ) ) {
				$locked[] = $slug;
			}
		}
		return $locked;
	}

	/**
	 * A friendly term as a small dashed button that reveals the technical detail behind it on hover,
	 * keyboard focus and tap, rather than a hover-only tooltip.
	 *
	 * @param string $label  Friendly text shown in the sentence.
	 * @param string $detail Technical detail it reveals, e.g. a capability or a route pattern.
	 * @return string Escaped HTML.
	 */
	public static function chip( $label, $detail ) {
		static $count = 0;
		$id           = 'dra-chip-' . ( ++$count );
		return sprintf(
			'<span class="dra-w"><button type="button" class="dra-chip" aria-expanded="false" aria-describedby="%1$s">%2$s</button><code class="dra-pop" role="tooltip" id="%1$s">%3$s</code></span>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_html( $detail )
		);
	}

	/**
	 * Why a role that can change these settings is never blocked, with the capability behind a chip.
	 *
	 * @return string Escaped HTML.
	 */
	public static function locked_reason() {
		return sprintf(
			/* translators: %s: the words "site's settings", shown as a button that reveals the capability check */
			esc_html__( 'Users with this role can manage your %s, so they\'re never blocked.', 'disable-json-api' ),
			self::chip( __( 'site\'s settings', 'disable-json-api' ), "current_user_can( '" . self::CAPABILITY . "' )" )
		);
	}

	/**
	 * The tabs in display order, slug => label.
	 *
	 * @return array
	 */
	public static function tabs() {
		// After a 1.x upgrade, while anything is left to review: the What changed tab.
		$changed = What_Changed::to_review() ? array( 'changed' => __( 'What changed', 'disable-json-api' ) ) : array();
		// While any stored rule matches no endpoint: the Inactive rules tab.
		$inactive = Inactive_Rules_Tab::counts()[0] ? array( 'inactive' => __( 'Inactive rules', 'disable-json-api' ) ) : array();
		return array(
			'overview' => __( 'Overview', 'disable-json-api' ),
			'rules'    => __( 'Rules', 'disable-json-api' ),
		) + $changed + $inactive + ( 'off' === Denied_Log::level() ? array() : array( 'denied' => __( 'Denied', 'disable-json-api' ) ) ) + array(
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
	 * Prints a sortable column heading in core's list-table markup.
	 *
	 * @param string $label   Heading text.
	 * @param string $url     Where a click goes: the list sorted by this column, in $next order.
	 * @param string $current 'asc' or 'desc' when the list is sorted by this column, otherwise ''.
	 * @param string $next    The order a click gives: 'asc' or 'desc'.
	 * @param string $classes Extra classes.
	 * @param string $column  The column's key, for a list that sorts in the browser too (js/admin.js).
	 */
	public static function render_sort_heading( $label, $url, $current, $next, $classes = '', $column = '' ) {
		// Core's classes: "sorted <order>" for the current column, otherwise "sortable" plus the order a click won't give.
		$class = '' !== $current ? 'sorted ' . $current : 'sortable ' . ( 'asc' === $next ? 'desc' : 'asc' );
		?>
		<th scope="col" class="manage-column <?php echo esc_attr( trim( $class . ' ' . $classes ) ); ?>"<?php echo '' !== $current ? ' aria-sort="' . ( 'asc' === $current ? 'ascending' : 'descending' ) . '"' : ''; ?><?php echo '' !== $column ? ' data-dra-sort="' . esc_attr( $column ) . '"' : ''; ?>>
			<a href="<?php echo esc_url( $url ); ?>">
				<span><?php echo esc_html( $label ); ?></span>
				<span class="sorting-indicators"><span class="sorting-indicator asc" aria-hidden="true"></span><span class="sorting-indicator desc" aria-hidden="true"></span></span>
				<span class="screen-reader-text"><?php echo 'asc' === $next ? esc_html__( 'Sort ascending.', 'disable-json-api' ) : esc_html__( 'Sort descending.', 'disable-json-api' ); ?></span>
			</a>
		</th>
		<?php
	}

	/**
	 * Prints a list's pager in core's list-table markup, only when there's more than one page.
	 *
	 * @param int      $total    Items in the list.
	 * @param int      $per_page Items per page.
	 * @param int      $paged    Current page.
	 * @param string   $label    The pager's accessible name, e.g. "History pages".
	 * @param callable $url      Page number => URL of that page.
	 */
	public static function render_pager( $total, $per_page, $paged, $label, callable $url ) {
		$pages = (int) ceil( $total / $per_page );
		if ( $pages < 2 ) {
			return;
		}
		?>
		<div class="tablenav bottom">
			<nav class="tablenav-pages" aria-label="<?php echo esc_attr( $label ); ?>">
				<span class="displaying-num">
					<?php
					/* translators: 1: first entry shown, 2: last entry shown, 3: total entries */
					echo esc_html( sprintf( __( '%1$s–%2$s of %3$s', 'disable-json-api' ), number_format_i18n( ( $paged - 1 ) * $per_page + 1 ), number_format_i18n( min( $total, $paged * $per_page ) ), number_format_i18n( $total ) ) );
					?>
				</span>
				<span class="pagination-links">
					<?php if ( $paged > 1 ) : ?>
						<a class="prev-page button" href="<?php echo esc_url( $url( $paged - 1 ) ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Previous page', 'disable-json-api' ); ?></span><span aria-hidden="true">&lsaquo;</span></a>
					<?php else : ?>
						<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&lsaquo;</span>
					<?php endif; ?>
					<span class="paging-input">
						<?php
						/* translators: 1: current page, 2: total pages */
						echo esc_html( sprintf( __( '%1$s of %2$s', 'disable-json-api' ), number_format_i18n( $paged ), number_format_i18n( $pages ) ) );
						?>
					</span>
					<?php if ( $paged < $pages ) : ?>
						<a class="next-page button" href="<?php echo esc_url( $url( $paged + 1 ) ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Next page', 'disable-json-api' ); ?></span><span aria-hidden="true">&rsaquo;</span></a>
					<?php else : ?>
						<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&rsaquo;</span>
					<?php endif; ?>
				</span>
			</nav>
		</div>
		<?php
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
			<?php Telemetry_Tab::render_invitation(); ?>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Settings tabs', 'disable-json-api' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<?php
					// Amber dot on Telemetry until someone decides, even after the invitation is dismissed.
					$dot = 'telemetry' === $slug && '' === Telemetry::state()
						? '<span class="dra-dot" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( '(not decided yet)', 'disable-json-api' ) . '</span>'
						: '';
					// A temporary tab: dashed, with how many are left in a grey badge.
					$extra = in_array( $slug, array( 'changed', 'inactive' ), true ) ? ' dra-tab-extra' : '';
					if ( 'changed' === $slug ) {
						$left = What_Changed::to_review();
						$dot  = '<span class="dra-count" aria-hidden="true">' . esc_html( number_format_i18n( $left ) ) . '</span><span class="screen-reader-text">'
							/* translators: %s: number of endpoints */
							. esc_html( sprintf( _n( '(%s left to review)', '(%s left to review)', $left, 'disable-json-api' ), number_format_i18n( $left ) ) ) . '</span>';
					} elseif ( 'inactive' === $slug ) {
						// Grey normally, red while any rule needs checking.
						list( $total, $risky ) = Inactive_Rules_Tab::counts();
						$dot                   = '<span class="dra-count' . ( $risky ? ' is-risky' : '' ) . '" aria-hidden="true">' . esc_html( number_format_i18n( $total ) ) . '</span><span class="screen-reader-text">'
							. esc_html(
								$risky
									/* translators: 1: number of rules, 2: how many need checking */
									? sprintf( _n( '(%1$s inactive rule, %2$s needs checking)', '(%1$s inactive rules, %2$s need checking)', $total, 'disable-json-api' ), number_format_i18n( $total ), number_format_i18n( $risky ) )
									/* translators: %s: number of rules */
									: sprintf( _n( '(%s inactive rule)', '(%s inactive rules)', $total, 'disable-json-api' ), number_format_i18n( $total ) )
							) . '</span>';
					}
					?>
					<?php if ( $slug === $current ) : ?>
						<a href="<?php echo esc_url( self::url( $slug ) ); ?>" class="nav-tab nav-tab-active<?php echo esc_attr( $extra ); ?>" aria-current="page"><?php echo esc_html( $label ) . $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $dot is escaped above. ?></a>
					<?php else : ?>
						<a href="<?php echo esc_url( self::url( $slug ) ); ?>" class="nav-tab<?php echo esc_attr( $extra ); ?>"><?php echo esc_html( $label ) . $dot; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $dot is escaped above. ?></a>
					<?php endif; ?>
				<?php endforeach; ?>
			</nav>
			<?php if ( ! Route_Catalog::is_complete() ) : ?>
				<?php // Hidden while js/routes.js refreshes the list; shown without JavaScript, or when that fails. ?>
				<div class="notice notice-warning inline dra-routes-incomplete">
					<p><?php esc_html_e( 'This page may be missing some endpoints. Some plugins only add their endpoints when the REST API itself is asked, and the REST API couldn\'t be reached from this page to get the full list (another plugin or a firewall may be blocking it). Until it can, Inactive rules and What changed wait for the full list.', 'disable-json-api' ); ?></p>
				</div>
			<?php endif; ?>
			<?php if ( 'overview' === $current ) : ?>
				<?php Overview_Tab::render(); ?>
			<?php elseif ( 'rules' === $current ) : ?>
				<?php Rules_Tab::render(); ?>
			<?php elseif ( 'changed' === $current ) : ?>
				<?php What_Changed_Tab::render(); ?>
			<?php elseif ( 'inactive' === $current ) : ?>
				<?php Inactive_Rules_Tab::render(); ?>
			<?php elseif ( 'denied' === $current ) : ?>
				<?php Denied_Tab::render(); ?>
			<?php elseif ( 'telemetry' === $current ) : ?>
				<?php Telemetry_Tab::render(); ?>
			<?php else : ?>
				<?php Settings_Tab::render(); ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
