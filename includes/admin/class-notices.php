<?php
/**
 * Notices: the plugin's notices, on our page and (a few) on every admin page.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notices for users who can change these settings, and their per-user dismissal
 * ("Prominent upgrade warning": a nonce'd link that works without JavaScript, upgraded with
 * admin-ajax; dismissals in user meta, so each admin dismisses for themselves). Only lockdown and a
 * 1.x site's upgrade notice show on every admin page; the rest only on our page (shown_here()).
 */
final class Notices {

	/**
	 * User meta: notice key => the version of it that user dismissed.
	 */
	const META = 'disable_rest_api_dismissed_notices';

	/**
	 * The admin-post and admin-ajax action, and its nonce action.
	 */
	const DISMISS = 'disable_rest_api_dismiss';

	/**
	 * The admin-post action, and its nonce action, of the lockdown notice's "Start from the defaults".
	 */
	const RESET_LOCKDOWN = 'disable_rest_api_reset_lockdown';

	/**
	 * Adds the hooks.
	 */
	public static function register() {
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_post_' . self::DISMISS, array( self::class, 'handle_dismiss' ) );
		add_action( 'wp_ajax_' . self::DISMISS, array( self::class, 'handle_dismiss' ) );
		add_action( 'admin_post_' . self::RESET_LOCKDOWN, array( self::class, 'handle_reset_lockdown' ) );
	}

	/**
	 * Whether the current user should see the lockdown notice: it can't be dismissed (6.6).
	 *
	 * @return bool
	 */
	public static function lockdown() {
		return current_user_can( Admin::CAPABILITY ) && Settings::is_lockdown( Settings::load() );
	}

	/**
	 * The dismissable notices the current user should see, key => version. A new version (a new
	 * incident) shows again even after an older one was dismissed.
	 *
	 * @return array
	 */
	public static function pending() {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			return array();
		}
		$settings = Settings::load(); // Finds unusable settings on any admin page, not only after a REST request.

		$notices  = array();
		$unusable = Settings::unusable();
		// Lockdown has its own notice; once it's fixed, the admin knows what happened.
		if ( $unusable && 'lockdown' !== $unusable['in_use'] ) {
			$notices[ 'unusable-' . get_current_blog_id() ] = (string) $unusable['at'];
		}
		// The post-upgrade notice, for this site's first run of 2.0: its date is the version.
		$since = $settings['migration']['at'] ?? $settings['installed'] ?? null;
		if ( is_int( $since ) ) {
			$notices[ 'upgrade-' . get_current_blog_id() ] = (string) $since;
		}
		// The telemetry invitation; only our settings page shows it (Telemetry_Tab::render_invitation()).
		if ( '' === Telemetry::state() ) {
			$notices[ Telemetry_Tab::NOTICE_KEY ] = '1';
		}

		$dismissed = get_user_meta( get_current_user_id(), self::META, true );
		$dismissed = is_array( $dismissed ) ? $dismissed : array();
		return array_filter(
			$notices,
			function ( $version, $key ) use ( $dismissed ) {
				return ( $dismissed[ $key ] ?? null ) !== $version;
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * The pending notices this admin page shows. Our page shows them all (the telemetry invitation is
	 * printed by its tab); other admin pages only the upgrade notice of a site carried over from 1.x,
	 * whose behavior changed without anyone choosing it ("Prominent upgrade warning").
	 *
	 * @return array
	 */
	private static function shown_here() {
		$pending = array_diff_key( self::pending(), array( Telemetry_Tab::NOTICE_KEY => '' ) );
		if ( Admin::is_page() ) {
			return $pending;
		}
		return isset( Settings::load()['migration'] ) ? array_intersect_key( $pending, array( 'upgrade-' . get_current_blog_id() => '' ) ) : array();
	}

	/**
	 * Prints the pending notices.
	 */
	public static function render() {
		if ( self::lockdown() ) {
			self::render_lockdown();
		}
		if ( Admin::is_page() && current_user_can( Admin::CAPABILITY ) ) {
			self::render_legacy_bypass();
		}
		foreach ( self::shown_here() as $key => $version ) {
			if ( 0 === strpos( $key, 'upgrade-' ) ) {
				self::render_upgrade( $key, $version );
				continue;
			}
			$unusable = Settings::unusable();
			self::dismissible(
				'<p><strong>' . esc_html( self::unusable_reason( $unusable ) ) . '</strong> ' . esc_html( self::unusable_in_use( $unusable ) ) . '</p><p>'
					. self::unusable_kept( self::dismiss_url( $key, $version, Admin::url( 'settings' ) . '#unusable' ) ) . '</p>',
				'warning',
				$key,
				$version
			);
		}
	}

	/**
	 * Prints a warning while something is hooked to the deprecated `dra_allow_rest_api`, naming what,
	 * since core's own notice needs WP_DEBUG (back-compat filter surface). Not dismissible:
	 * it goes once nothing uses the filter.
	 *
	 * Shortcut: only sees callbacks added on every page load, not ones added during REST requests only.
	 * Accepted as rare (decided 2026-11-17); recording them during REST requests would catch those.
	 */
	private static function render_legacy_bypass() {
		$hook = $GLOBALS['wp_filter']['dra_allow_rest_api'] ?? null;
		if ( ! $hook || ! $hook->has_filters() ) {
			return;
		}
		$sources = array();
		foreach ( $hook->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$sources[] = self::source_of( $callback['function'] );
			}
		}

		wp_admin_notice(
			'<p><strong>' . esc_html__( 'Something on this site uses a filter that Disable REST API 3.0 will remove.', 'disable-json-api' ) . '</strong> '
				. sprintf(
					/* translators: 1: old filter name, 2: new filter name */
					esc_html__( 'It still works for now. Ask its developer to switch from %1$s to %2$s.', 'disable-json-api' ),
					'<code>dra_allow_rest_api</code>',
					'<code>disable_rest_api_bypass</code>'
				)
				. '</p><p>'
				/* translators: %s: list of plugins, themes or files */
				. esc_html( sprintf( __( 'Used by: %s', 'disable-json-api' ), implode( ', ', array_unique( $sources ) ) ) ) . '</p>',
			array(
				'type'           => 'warning',
				'paragraph_wrap' => false,
			)
		);
	}

	/**
	 * Which plugin, must-use plugin or theme a hooked callback comes from, e.g. "Acme App (plugin)";
	 * otherwise its file, relative to the WordPress folder.
	 *
	 * @param callable $callback The hooked callback.
	 * @return string
	 */
	private static function source_of( $callback ) {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) ) {
				$reflection = new \ReflectionMethod( $callback[0], $callback[1] );
			} elseif ( is_object( $callback ) && ! $callback instanceof \Closure ) {
				$reflection = new \ReflectionMethod( $callback, '__invoke' );
			} else {
				$reflection = new \ReflectionFunction( $callback );
			}
			$file = $reflection->getFileName();
		} catch ( \ReflectionException $e ) {
			$file = false;
		}
		if ( ! $file ) {
			return __( 'unknown code', 'disable-json-api' );
		}
		$file = wp_normalize_path( $file );

		// The first folder (or file) below $dir, or null when $file isn't in $dir.
		$top = function ( $dir ) use ( $file ) {
			$dir = trailingslashit( wp_normalize_path( $dir ) );
			return 0 === strpos( $file, $dir ) ? explode( '/', substr( $file, strlen( $dir ) ) )[0] : null;
		};

		$plugin = $top( WP_PLUGIN_DIR );
		if ( null !== $plugin ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( get_plugins() as $basename => $data ) {
				if ( $basename === $plugin || 0 === strpos( $basename, $plugin . '/' ) ) {
					/* translators: %s: plugin name */
					return sprintf( __( '%s (plugin)', 'disable-json-api' ), $data['Name'] );
				}
			}
		}
		$mu = $top( WPMU_PLUGIN_DIR );
		if ( null !== $mu ) {
			if ( ! function_exists( 'get_mu_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$name = get_mu_plugins()[ $mu ]['Name'] ?? '';
			/* translators: %s: must-use plugin name or file */
			return sprintf( __( '%s (must-use plugin)', 'disable-json-api' ), '' !== $name ? $name : $mu );
		}
		$theme = $top( get_theme_root() );
		if ( null !== $theme ) {
			/* translators: %s: theme name */
			return sprintf( __( '%s (theme)', 'disable-json-api' ), wp_get_theme( $theme )->get( 'Name' ) );
		}
		return str_replace( wp_normalize_path( ABSPATH ), '', $file );
	}

	/**
	 * Prints a notice with core's × in the corner, which js/notices.js makes remember the dismissal.
	 * Without JavaScript there's no ×, so a Dismiss link shows instead (core's hide-if-js).
	 *
	 * @param string $html    The notice's paragraphs, escaped.
	 * @param string $type    Notice type.
	 * @param string $key     Notice key.
	 * @param string $version Version.
	 */
	private static function dismissible( $html, $type, $key, $version ) {
		$url = self::dismiss_url( $key, $version );
		wp_admin_notice(
			$html . '<p class="hide-if-js"><a class="button-link" href="' . esc_url( $url ) . '">' . esc_html__( 'Dismiss', 'disable-json-api' ) . '</a></p>',
			array(
				'type'               => $type,
				'dismissible'        => true,
				'paragraph_wrap'     => false,
				'additional_classes' => array( 'dra-notice' ),
				// Raw: WordPress encodes attributes itself (esc_attr() before 7.2, the HTML API since), so an
				// already-escaped URL would come out double-encoded on 7.2 and break the dismissal.
				'attributes'         => array( 'data-dra-dismiss' => esc_url_raw( wp_specialchars_decode( $url ) ) ),
			)
		);
	}

	/**
	 * Prints the post-upgrade notice, worded by how this site started on 2.0 ("Prominent
	 * upgrade warning"): its 1.x settings carried over, 1.x data that couldn't be (7.9, 7.10), or a
	 * fresh install. Shown until each admin dismisses it, so the automatic migration is never silent.
	 *
	 * @param string $key     Notice key.
	 * @param string $version Version.
	 */
	private static function render_upgrade( $key, $version ) {
		$missing = new \stdClass();
		$to      = Admin::url();
		// Until the full endpoint list has been read (Route_Catalog), What changed can't be worked out: this
		// page reads it in the background and shows the general wording; the next one knows.
		$lists = isset( Settings::load()['migration'] ) ? What_Changed::lists() : null;
		if ( isset( Settings::load()['migration'] ) && null === $lists ) {
			Route_Catalog::enqueue_refresh( false );
		}
		if ( array() === $lists ) {
			$type     = 'info';
			$headline = __( 'Disable REST API 2.0 carried your settings over.', 'disable-json-api' );
			$message  = __( 'Your rules already covered every endpoint on this site, so nothing was changed in the upgrade.', 'disable-json-api' );
			$button   = __( 'Review your settings', 'disable-json-api' );
		} elseif ( isset( Settings::load()['migration'] ) ) {
			// The What changed tab, which falls back to Overview once nothing is left to review.
			$to       = Admin::url( 'changed' );
			$type     = 'warning';
			$headline = __( 'Disable REST API 2.0 carried your settings over.', 'disable-json-api' );
			$message  = __( 'Version 2 blocks endpoints your rules don\'t cover, where version 1 let them through, so something that worked before may be blocked now. Check what that means for your site.', 'disable-json-api' );
			$button   = __( 'Review what changed', 'disable-json-api' );
		} elseif ( get_option( Settings::OPTION_1X, $missing ) !== $missing || get_option( Settings::OPTION_PRE_16, $missing ) !== $missing ) {
			$type     = 'warning';
			$headline = __( 'Disable REST API couldn\'t carry your old settings over.', 'disable-json-api' );
			$message  = __( 'They came from a version older than 1.6, or were damaged, so logged-out visitors are now blocked from the whole REST API. Every role keeps full access. Set up the rules your site needs.', 'disable-json-api' );
			$button   = __( 'Set up your rules', 'disable-json-api' );
		} else {
			$type     = 'info';
			$headline = __( 'Disable REST API is running with its default settings.', 'disable-json-api' );
			$message  = __( 'Logged-out visitors can reach everything except user accounts, and every role has full access until you manage it.', 'disable-json-api' );
			$button   = __( 'Review your settings', 'disable-json-api' );
		}

		self::dismissible(
			'<p><strong>' . esc_html( $headline ) . '</strong></p><p>' . esc_html( $message ) . '</p>'
				. '<p><a class="button button-primary" href="' . esc_url( self::dismiss_url( $key, $version, $to ) ) . '">' . esc_html( $button ) . '</a></p>',
			$type,
			$key,
			$version
		);
	}

	/**
	 * Prints the lockdown notice: what happened, who's blocked, where the unusable settings are kept,
	 * and how to fix it (6.6). Red, since it's a real problem, and not dismissable.
	 */
	private static function render_lockdown() {
		$unusable = Settings::unusable();
		$reason   = $unusable ? self::unusable_reason( $unusable ) : __( 'Disable REST API couldn\'t use its saved settings.', 'disable-json-api' );
		$confirm  = __( 'Start from the default settings? Logged-out visitors will be able to reach everything except user accounts, and every role gets full access until you manage it. The settings that couldn\'t be used stay kept.', 'disable-json-api' );

		// wp_admin_notice() runs wp_kses_post(), which strips the form; every part below is escaped.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo wp_get_admin_notice(
			'<p><strong>' . esc_html__( 'The REST API is locked down for everyone.', 'disable-json-api' ) . '</strong> '
				. esc_html( $reason ) . ' '
				. esc_html__( 'None of the earlier settings in History could be used either, so the plugin can\'t tell what you had set up. Until you fix this, logged-out visitors and every role are blocked; only users who can change these settings can still use the REST API.', 'disable-json-api' )
				. '</p><p>'
				. ( $unusable ? self::unusable_kept() . ' ' : '' )
				. esc_html__( 'To fix this, start from the default settings and set up your rules again.', 'disable-json-api' )
				. '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-dra-confirm="' . esc_attr( $confirm ) . '"><p>'
				. '<input type="hidden" name="action" value="' . esc_attr( self::RESET_LOCKDOWN ) . '">'
				. wp_nonce_field( self::RESET_LOCKDOWN, '_wpnonce', true, false )
				. '<button type="submit" class="button button-primary">' . esc_html__( 'Start from the defaults', 'disable-json-api' ) . '</button></p></form>',
			array(
				'type'               => 'error',
				'paragraph_wrap'     => false,
				'additional_classes' => array( 'dra-notice' ),
			)
		);
	}

	/**
	 * Handles "Start from the defaults": stores the fresh defaults, with the lockdown kept in History,
	 * then goes to the Overview tab. Only while locked down, so it never resets real settings.
	 */
	public static function handle_reset_lockdown() {
		check_admin_referer( self::RESET_LOCKDOWN );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}
		if ( Settings::is_lockdown( Settings::load() ) ) {
			Settings::save( Settings::defaults(), 'lockdown-reset' );
		}
		Admin::redirect( 'lockdown-reset' );
	}

	/**
	 * What was wrong with the settings.
	 *
	 * @param array $unusable Settings::unusable().
	 * @return string
	 */
	private static function unusable_reason( array $unusable ) {
		return 'newer' === $unusable['reason']
			? __( 'Disable REST API couldn\'t use its saved settings: they were saved by a newer version of the plugin, which this version can\'t read.', 'disable-json-api' )
			: __( 'Disable REST API couldn\'t use its saved settings because they were damaged.', 'disable-json-api' );
	}

	/**
	 * That nothing was deleted, linking to where the unusable settings are (Settings tab). Escaped HTML.
	 *
	 * @param string $href The link, when it should also dismiss its notice; '' links straight there.
	 * @return string
	 */
	private static function unusable_kept( $href = '' ) {
		return esc_html__( 'The saved settings weren\'t deleted.', 'disable-json-api' )
			. ' <a href="' . esc_url( $href ? $href : Admin::url( 'settings' ) . '#unusable' ) . '">' . esc_html__( 'See the settings that couldn\'t be used', 'disable-json-api' ) . '</a>';
	}

	/**
	 * What the plugin is using instead (6.6, fallback order).
	 *
	 * @param array $unusable Settings::unusable().
	 * @return string
	 */
	private static function unusable_in_use( array $unusable ) {
		switch ( $unusable['in_use'] ) {
			case 'revision':
				return sprintf(
					/* translators: %s: date and time */
					__( 'It restored the settings that were in use until %s, from History.', 'disable-json-api' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $unusable['revision_at'] )
				);
			case '1x':
				return __( 'There was nothing earlier to restore, so it carried your version 1 settings over again, the same way as when you upgraded.', 'disable-json-api' );
			case 'strict':
				return __( 'There was nothing earlier to restore, and your version 1 settings couldn\'t be carried over, so logged-out visitors are now blocked from everything. Roles keep full access.', 'disable-json-api' );
			default:
				return __( 'There was nothing earlier to restore, so it\'s using the default settings, as it already was.', 'disable-json-api' );
		}
	}

	/**
	 * The dismiss link: works as a plain link, and js/notices.js sends it with admin-ajax from the ×.
	 * With $to it's also the notice's own call to action: following it dismisses, then goes there,
	 * so the notice doesn't keep asking someone who already went.
	 *
	 * @param string $key     Notice key.
	 * @param string $version Version being dismissed.
	 * @param string $to      Where to go afterwards; '' goes back.
	 * @return string
	 */
	public static function dismiss_url( $key, $version, $to = '' ) {
		return wp_nonce_url(
			add_query_arg(
				array_filter(
					array(
						'action'  => self::DISMISS,
						'notice'  => $key,
						'version' => $version,
						'to'      => rawurlencode( $to ),
					),
					'strlen'
				),
				admin_url( 'admin-post.php' )
			),
			self::DISMISS
		);
	}

	/**
	 * Handles a dismiss link: remembers it for this user only, then goes back (or answers the ajax call).
	 * Only a notice that's showing can be dismissed, so the user meta never collects stray keys.
	 */
	public static function handle_dismiss() {
		check_admin_referer( self::DISMISS );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}
		$key     = isset( $_REQUEST['notice'] ) ? sanitize_key( wp_unslash( $_REQUEST['notice'] ) ) : '';
		$version = isset( $_REQUEST['version'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['version'] ) ) : '';

		if ( ( self::pending()[ $key ] ?? null ) === $version ) {
			$dismissed         = get_user_meta( get_current_user_id(), self::META, true );
			$dismissed         = is_array( $dismissed ) ? $dismissed : array();
			$dismissed[ $key ] = $version;
			update_user_meta( get_current_user_id(), self::META, $dismissed );
		}

		if ( wp_doing_ajax() ) {
			wp_send_json_success();
		}
		$to = isset( $_REQUEST['to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['to'] ) ) : '';
		wp_safe_redirect( $to ? $to : ( wp_get_referer() ? wp_get_referer() : admin_url() ) );
		exit;
	}

	/**
	 * Loads the notices script, on any admin page, only while a notice is showing there (on our page,
	 * the telemetry invitation too).
	 */
	public static function enqueue() {
		if ( self::shown_here() || self::lockdown() || ( Admin::is_page() && self::pending() ) ) {
			wp_enqueue_script( 'disable-rest-api-notices', plugins_url( 'js/notices.js', dirname( __DIR__ ) ), array(), VERSION, array( 'in_footer' => true ) );
		}
	}
}
