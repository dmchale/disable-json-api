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
	 * Form action (and nonce action) for the logged-out visitors presets.
	 */
	const VISITOR_PRESET = 'disable_rest_api_visitor_preset';

	/**
	 * Adds the tab's form handlers.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::KEEP_FULL_ACCESS, array( self::class, 'handle_keep_full_access' ) );
		add_action( 'admin_post_' . self::VISITOR_PRESET, array( self::class, 'handle_visitor_preset' ) );
	}

	/**
	 * The quick choices for logged-out visitors, key => their rules (Overview: quick setup).
	 *
	 * @return array
	 */
	public static function visitor_presets() {
		return array(
			'users' => Settings::defaults()['logged_out'],
			'none'  => Settings::strict_defaults()['logged_out'],
		);
	}

	/**
	 * Handles the visitors preset form POST: replaces the logged-out rules with the chosen preset.
	 */
	public static function handle_visitor_preset() {
		check_admin_referer( self::VISITOR_PRESET );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}
		$presets = self::visitor_presets();
		$preset  = isset( $_POST['preset'] ) ? sanitize_key( wp_unslash( $_POST['preset'] ) ) : '';
		if ( ! isset( $presets[ $preset ] ) ) {
			wp_die( esc_html__( 'Choose one of the options.', 'disable-json-api' ), 400 );
		}

		$settings               = Settings::load();
		$settings['logged_out'] = $presets[ $preset ];
		// The form is only offered when this loses nothing (a preset or "Everything"); custom rules go to the Rules tab.
		Admin::redirect( Settings::save( $settings, 'overview' ) ? 'visitors-saved' : 'nothing-saved' );
	}

	/**
	 * Handles the "Keep full access" form POST, then goes back to the Overview tab.
	 */
	public static function handle_keep_full_access() {
		check_admin_referer( self::KEEP_FULL_ACCESS );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}

		Admin::redirect( self::keep_full_access() ? 'full-access-kept' : 'nothing-saved' );
	}

	/**
	 * Messages a form handler can ask for after redirecting back (Admin::notice()).
	 *
	 * @return array Key => array( text, type ).
	 */
	public static function notices() {
		return array(
			'full-access-kept' => array( __( 'Saved. Those roles keep full access.', 'disable-json-api' ), 'success' ),
			'nothing-saved'    => array( __( 'Nothing to save: that was already the setting.', 'disable-json-api' ), 'info' ),
			'visitors-saved'   => array( __( 'Saved the setting for logged-out visitors.', 'disable-json-api' ), 'success' ),
			'lockdown-reset'   => array( __( 'The REST API is no longer locked down: the default settings are in use. Review them below.', 'disable-json-api' ), 'success' ),
			'restored'         => array( __( 'Restored. Here\'s who can reach what now. The settings you had before are kept in History, so you can undo this.', 'disable-json-api' ), 'success' ),
			'imported'         => array( __( 'Imported. Here\'s who can reach what now. The settings you had before are kept in History, so you can undo this.', 'disable-json-api' ), 'success' ),
			'inactive-done'    => array( __( 'Removed. There are no inactive rules left, and the rules you had before are kept in History.', 'disable-json-api' ), 'success' ),
			'changed-done'     => array( __( 'You\'ve reviewed everything that changed. The settings you had before each change are kept in History.', 'disable-json-api' ), 'success' ),
			'reset-done'       => array( __( 'Reset to the defaults. Here\'s who can reach what now. The settings you had before are kept in History, so you can undo this.', 'disable-json-api' ), 'success' ),
		);
	}

	/**
	 * Stores every unconfigured role as "allow everything", so it counts as configured (rules model 7.2,
	 * Overview: "Keep full access"). Access doesn't change: unconfigured roles already have full access.
	 *
	 * @return bool False when nothing was saved.
	 */
	public static function keep_full_access() {
		$settings = Settings::load();
		// A malformed roles list denies every role; don't paper over it with full access.
		if ( ! is_array( $settings['roles'] ?? null ) ) {
			return false;
		}
		foreach ( array_keys( array_diff_key( wp_roles()->get_names(), $settings['roles'], array_flip( Admin::locked_roles() ) ) ) as $slug ) {
			$settings['roles'][ $slug ] = array(
				'default' => true,
				'all'     => true,
			);
		}
		return Settings::save( $settings, 'overview' );
	}

	/**
	 * Prints the tab: who can reach the API, one fixed text per row.
	 */
	public static function render() {
		Admin::notice( self::notices() );

		$settings = Settings::load();
		$roles    = $settings['roles'] ?? null;
		$names    = array_map( 'translate_user_role', wp_roles()->get_names() );
		$visitors = self::reach( $settings['logged_out'] ?? null );
		// Presets only replace rules when that loses nothing: a preset or "Everything". Custom rules get Manage instead.
		$presets = '' !== $visitors['preset'] || $visitors['open'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only opens the form; saving is checked.
		$changing = $presets && isset( $_GET['change'] ) && 'visitors' === $_GET['change'];
		$rows     = array();
		// Roles that can change these settings always have full access, whatever is stored for them.
		$locked = array_intersect_key( $names, array_flip( Admin::locked_roles() ) );
		// shortcut: a malformed roles list (hand-edited) shows no role rows at all; Access denies every role then.
		$roles = is_array( $roles ) ? $roles : array();
		foreach ( array_diff_key( array_intersect_key( $names, $roles ), $locked ) as $slug => $name ) {
			$rows[ $slug ] = array( $name, self::reach( $roles[ $slug ] ) );
		}
		$unmanaged = is_array( $settings['roles'] ?? null ) ? array_values( array_diff_key( $names, $roles, $locked ) ) : array();
		?>
		<section class="dra-box" aria-labelledby="dra-who">
			<div class="dra-box-h"><h2 id="dra-who"><?php esc_html_e( 'Who can reach your REST API', 'disable-json-api' ); ?></h2></div>
			<div class="dra-row">
				<div class="dra-who"><?php esc_html_e( 'Logged-out visitors', 'disable-json-api' ); ?></div>
				<div>
					<div class="dra-line">
						<?php
						// Status colour only means "needs your action": letting visitors reach everything turns the plugin off for them.
						self::state( $visitors['text'], $visitors['allow'], $visitors['open'] );
						?>
						<?php if ( ! $presets ) : ?>
							<a class="button button-small" href="<?php echo esc_url( add_query_arg( 'role', Rules_Tab::VISITORS, Admin::url( 'rules' ) ) ); ?>"><?php esc_html_e( 'Manage', 'disable-json-api' ); ?></a>
						<?php elseif ( ! $changing ) : ?>
							<a class="button button-small" href="<?php echo esc_url( add_query_arg( 'change', 'visitors', Admin::url() ) . '#dra-visitors' ); ?>"><?php esc_html_e( 'Change', 'disable-json-api' ); ?></a>
						<?php endif; ?>
					</div>
					<p class="dra-desc"><?php echo esc_html( $visitors['desc'] ); ?></p>
					<?php
					if ( $changing ) {
						self::render_visitor_presets( $visitors['preset'] );
					}
					?>
				</div>
			</div>
			<?php foreach ( $locked as $who ) : ?>
				<div class="dra-row">
					<div class="dra-who"><?php echo esc_html( $who ); ?></div>
					<div>
						<?php self::state( __( 'Always full access', 'disable-json-api' ), true, false ); ?>
						<p class="dra-desc"><?php echo Admin::locked_reason(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Admin. ?></p>
					</div>
				</div>
			<?php endforeach; ?>
			<?php foreach ( $rows as $slug => list( $who, $reach ) ) : ?>
				<div class="dra-row">
					<div class="dra-who"><?php echo esc_html( $who ); ?></div>
					<div>
						<div class="dra-line">
							<?php self::state( $reach['text'], $reach['allow'], false ); ?>
							<a class="button button-small" href="<?php echo esc_url( add_query_arg( 'role', $slug, Admin::url( 'rules' ) ) ); ?>"><?php esc_html_e( 'Manage', 'disable-json-api' ); ?></a>
						</div>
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
						<div class="dra-actions">
							<?php $confirm = __( 'Really grant full access to these user roles?', 'disable-json-api' ) . "\n\n" . __( 'This will complete your user role configuration.', 'disable-json-api' ); ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-dra-confirm="<?php echo esc_attr( $confirm ); ?>">
								<input type="hidden" name="action" value="<?php echo esc_attr( self::KEEP_FULL_ACCESS ); ?>">
								<?php wp_nonce_field( self::KEEP_FULL_ACCESS ); ?>
								<button type="submit" class="button">
									<?php
									/* translators: %s: number of roles */
									echo esc_html( sprintf( _n( 'Confirm full access for %s role', 'Confirm full access for all %s roles', count( $unmanaged ), 'disable-json-api' ), number_format_i18n( count( $unmanaged ) ) ) );
									?>
								</button>
							</form>
							<a class="button" href="<?php echo esc_url( Admin::url( 'rules' ) ); ?>"><?php esc_html_e( 'Manage a role', 'disable-json-api' ); ?></a>
						</div>
					</div>
				</div>
			<?php endif; ?>
		</section>
		<?php
		Telemetry_Tab::render_status_line();
	}

	/**
	 * Prints the visitors preset form, opened by the row's Change link. A page load rather than
	 * JavaScript, so it works without JS (admin UI transport).
	 *
	 * @param string $current The preset the current rules match, or '' for "Everything" (nothing picked).
	 */
	private static function render_visitor_presets( $current ) {
		?>
		<form id="dra-visitors" class="dra-setup" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::VISITOR_PRESET ); ?>">
			<?php wp_nonce_field( self::VISITOR_PRESET ); ?>
			<fieldset>
				<legend><?php esc_html_e( 'What can logged-out visitors reach?', 'disable-json-api' ); ?></legend>
				<label class="dra-opt">
					<input type="radio" name="preset" value="users" required <?php checked( 'users', $current ); ?>>
					<span>
						<b><?php esc_html_e( 'Everything except user accounts', 'disable-json-api' ); ?></b>
						<span class="dra-tag"><?php esc_html_e( 'Recommended', 'disable-json-api' ); ?></span><br>
						<span class="dra-desc"><?php esc_html_e( 'Blocks logged-out visitors from listing your usernames. Everything else stays reachable.', 'disable-json-api' ); ?></span>
					</span>
				</label>
				<label class="dra-opt">
					<input type="radio" name="preset" value="none" required <?php checked( 'none', $current ); ?>>
					<span>
						<b><?php esc_html_e( 'Nothing at all', 'disable-json-api' ); ?></b><br>
						<span class="dra-caution"><?php esc_html_e( 'The most private option: use with caution', 'disable-json-api' ); ?><span class="dashicons dashicons-warning" aria-hidden="true"></span></span><br>
						<span class="dra-desc"><?php esc_html_e( 'Form submissions, cart checkouts, and other features that use the REST API may stop working.', 'disable-json-api' ); ?></span>
					</span>
				</label>
			</fieldset>
			<p class="dra-desc">
				<?php
				printf(
					/* translators: %s: link to the Rules tab */
					esc_html__( 'Or set exactly what\'s allowed on the %s.', 'disable-json-api' ),
					'<a href="' . esc_url( add_query_arg( 'role', Rules_Tab::VISITORS, Admin::url( 'rules' ) ) ) . '">' . esc_html__( 'Rules tab', 'disable-json-api' ) . '</a>'
				);
				?>
			</p>
			<p class="dra-buttons">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'disable-json-api' ); ?></button>
				<a class="button" href="<?php echo esc_url( Admin::url() ); ?>"><?php esc_html_e( 'Cancel', 'disable-json-api' ); ?></a>
			</p>
		</form>
		<?php
	}

	/**
	 * Prints a status with its lock icon. The icon shows the default (open when endpoints are allowed
	 * unless blocked, closed when blocked unless allowed); the colour only means "needs your action",
	 * never "secure" (status colour).
	 *
	 * @param string $text Status text.
	 * @param bool   $open Whether the default allows.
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
	 * @return array `text`, its explanation `desc`, `open` when nothing is blocked, `allow` when the
	 *               default allows, and the visitors `preset` these rules match ('' if none).
	 */
	public static function reach( $rules ) {
		$rules = is_array( $rules ) ? $rules : array();
		$allow = true === ( $rules['default'] ?? null ); // Same as Rule_Evaluator: only true allows.
		$count = 0;
		// "Allow everything" keeps its rules on hold, so none of them count.
		$levels = Rule_Evaluator::allows_everything( $rules ) ? array() : array( 'namespaces', 'prefixes', 'routes' );
		foreach ( $levels as $level ) {
			foreach ( (array) ( $rules[ $level ] ?? array() ) as $value ) {
				$count += (int) ( ( true === $value ) !== $allow );
			}
		}
		$n      = number_format_i18n( $count );
		$preset = '';

		// The fresh-install default: the user endpoints are the one thing blocked.
		if ( $allow && 1 === $count && false === ( $rules['prefixes']['/wp/v2/users'] ?? null ) ) {
			$text   = __( 'Everything except user accounts', 'disable-json-api' );
			$desc   = __( 'The endpoints that list usernames are blocked. Everything else keeps working.', 'disable-json-api' );
			$preset = 'users';
		} elseif ( $allow && ! $count ) {
			$text = __( 'Everything', 'disable-json-api' );
			$desc = __( 'Nothing is blocked.', 'disable-json-api' );
		} elseif ( $allow ) {
			/* translators: %s: number of blocking rules */
			$text = sprintf( _n( 'Everything except %s blocked', 'Everything except %s blocked', $count, 'disable-json-api' ), $n );
			$desc = __( 'New endpoints are allowed until you block them.', 'disable-json-api' );
		} elseif ( ! $count ) {
			$text   = __( 'Nothing at all', 'disable-json-api' );
			$desc   = __( 'Every endpoint is blocked.', 'disable-json-api' );
			$preset = 'none';
		} else {
			/* translators: %s: number of allowing rules */
			$text = sprintf( _n( 'Nothing except %s allowed', 'Nothing except %s allowed', $count, 'disable-json-api' ), $n );
			$desc = __( 'New endpoints stay blocked until you allow them.', 'disable-json-api' );
		}

		return array(
			'text'   => $text,
			'desc'   => $desc,
			'open'   => $allow && ! $count,
			'allow'  => $allow,
			'preset' => $preset,
		);
	}
}
