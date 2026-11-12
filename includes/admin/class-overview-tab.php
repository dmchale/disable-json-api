<?php
/**
 * Overview tab: who can reach the API.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The landing tab ("Admin screen: structure", Overview details).
 */
final class Overview_Tab {

	/**
	 * Form action (and nonce action) for "Keep full access".
	 */
	const KEEP_FULL_ACCESS = 'disable_rest_api_keep_full_access';

	/**
	 * Adds the tab's form handlers.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::KEEP_FULL_ACCESS, array( self::class, 'handle_keep_full_access' ) );
	}

	/**
	 * Handles the "Keep full access" form POST, then goes back to the Overview tab.
	 */
	public static function handle_keep_full_access() {
		check_admin_referer( self::KEEP_FULL_ACCESS );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}

		self::keep_full_access();
		wp_safe_redirect( add_query_arg( 'dra_saved', '1', Admin::url() ) );
		exit;
	}

	/**
	 * Stores every unconfigured role as "allow everything", so it counts as configured (rules model 7.2,
	 * Overview: "Keep full access"). Access doesn't change: unconfigured roles already have full access.
	 */
	public static function keep_full_access() {
		$settings = Settings::load();
		// A malformed roles list denies every role; don't paper over it with full access.
		if ( ! is_array( $settings['roles'] ?? null ) ) {
			return;
		}
		foreach ( array_keys( array_diff_key( wp_roles()->get_names(), $settings['roles'] ) ) as $slug ) {
			$settings['roles'][ $slug ] = array( 'default' => true );
		}
		// shortcut: no History entry yet; record one here when revisions land (6.6).
		update_option( Settings::OPTION, $settings, true );
	}

	/**
	 * Prints the tab: who can reach the API, one fixed text per row.
	 */
	public static function render() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a message after our own redirect.
		if ( isset( $_GET['dra_saved'] ) ) {
			// WordPress moves notices up under the page title.
			wp_admin_notice(
				__( 'Saved. Those roles keep full access.', 'disable-json-api' ),
				array(
					'type'        => 'success',
					'dismissible' => true,
				)
			);
		}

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
					<div class="dra-actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( self::KEEP_FULL_ACCESS ); ?>">
							<?php wp_nonce_field( self::KEEP_FULL_ACCESS ); ?>
							<button type="submit" class="button">
								<?php
								/* translators: %s: number of roles */
								echo esc_html( sprintf( _n( 'Keep full access for %s role', 'Keep full access for all %s roles', count( $unmanaged ), 'disable-json-api' ), number_format_i18n( count( $unmanaged ) ) ) );
								?>
							</button>
						</form>
						<a class="button" href="<?php echo esc_url( Admin::url( 'rules' ) ); ?>"><?php esc_html_e( 'Manage a role', 'disable-json-api' ); ?></a>
					</div>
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
