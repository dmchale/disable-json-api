<?php
/**
 * Telemetry tab: the sharing choice and what it sends.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Telemetry tab, and the invitation shown on the other tabs until someone decides
 * ("Asking undecided sites").
 */
final class Telemetry_Tab {

	/**
	 * Form action (and nonce action) of Share / No thanks / Stop sharing.
	 */
	const CHOOSE = 'disable_rest_api_telemetry';

	/**
	 * Notices::pending() key of the invitation, dismissed per admin.
	 */
	const NOTICE_KEY = 'telemetry';

	/**
	 * Adds the form handler.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::CHOOSE, array( self::class, 'handle_choose' ) );
	}

	/**
	 * Handles the choice: 'share' turns sharing on; 'decline' and 'stop' turn it off.
	 */
	public static function handle_choose() {
		check_admin_referer( self::CHOOSE );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}
		$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
		if ( 'share' === $choice ) {
			Telemetry::opt_in();
		} elseif ( in_array( $choice, array( 'decline', 'stop' ), true ) ) {
			Telemetry::opt_out();
		} else {
			wp_die( esc_html__( 'Choose one of the options.', 'disable-json-api' ), 400 );
		}
		Admin::redirect( 'telemetry-' . $choice, 'telemetry' );
	}

	/**
	 * The form's buttons, one per choice: choice => array( label, primary? ).
	 *
	 * @param array $buttons Buttons to print.
	 * @param bool  $small   Smaller buttons, for the invitation.
	 */
	private static function form( array $buttons, $small = false ) {
		?>
		<form class="dra-buttons" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::CHOOSE ); ?>">
			<?php wp_nonce_field( self::CHOOSE ); ?>
			<?php foreach ( $buttons as $choice => list( $label, $primary ) ) : ?>
				<button type="submit" name="choice" value="<?php echo esc_attr( $choice ); ?>" class="button<?php echo $primary ? ' button-primary' : ''; ?><?php echo $small ? ' button-small' : ''; ?>"><?php echo esc_html( $label ); ?></button>
			<?php endforeach; ?>
		</form>
		<?php
	}

	/**
	 * Prints the invitation above the tabs, on every tab but this one, while undecided and not dismissed.
	 */
	public static function render_invitation() {
		if ( 'telemetry' === Admin::current_tab() || ! isset( Notices::pending()[ self::NOTICE_KEY ] ) ) {
			return;
		}
		?>
		<div class="notice notice-info dra-notice">
			<p><strong><?php esc_html_e( 'Help improve Disable REST API.', 'disable-json-api' ); ?></strong> <?php esc_html_e( 'Would you share how you\'ve set it up? It\'s optional, and the Telemetry tab shows exactly what would be sent.', 'disable-json-api' ); ?></p>
			<div class="dra-line">
				<a class="button button-small button-primary" href="<?php echo esc_url( Admin::url( 'telemetry' ) ); ?>"><?php esc_html_e( 'Tell me more', 'disable-json-api' ); ?></a>
				<?php self::form( array( 'decline' => array( __( 'No thanks', 'disable-json-api' ), false ) ), true ); ?>
				<a class="button-link" href="<?php echo esc_url( Notices::dismiss_url( self::NOTICE_KEY, '1' ) ); ?>"><?php esc_html_e( 'Dismiss', 'disable-json-api' ); ?></a>
			</div>
		</div>
		<?php
	}

	/**
	 * The one-line status for the Overview tab: Sharing usage data: On / Off / Not decided yet.
	 */
	public static function render_status_line() {
		$states = array(
			'yes' => __( 'On', 'disable-json-api' ),
			'no'  => __( 'Off', 'disable-json-api' ),
			''    => __( 'Not decided yet', 'disable-json-api' ),
		);
		?>
		<p class="dra-desc">
			<?php esc_html_e( 'Sharing usage data:', 'disable-json-api' ); ?>
			<b><?php echo esc_html( $states[ Telemetry::state() ] ); ?></b> ·
			<a href="<?php echo esc_url( Admin::url( 'telemetry' ) ); ?>"><?php esc_html_e( 'Learn more', 'disable-json-api' ); ?></a>
		</p>
		<?php
	}

	/**
	 * The tab's messages after a choice.
	 *
	 * @return array
	 */
	private static function notices() {
		return array(
			'telemetry-share'   => array( __( 'Thank you! Sharing is on.', 'disable-json-api' ), 'success' ),
			'telemetry-decline' => array( __( 'Got it. Nothing will be sent, and we won\'t ask again.', 'disable-json-api' ), 'success' ),
			'telemetry-stop'    => array( __( 'Sharing is off. Nothing more will be sent.', 'disable-json-api' ), 'success' ),
		);
	}

	/**
	 * Prints the tab.
	 */
	public static function render() {
		Admin::notice( self::notices() );
		$state   = Telemetry::state();
		$stored  = get_option( Telemetry::OPTION );
		$payload = Telemetry::payload( 'yes' === $state ? $stored['install_id'] : __( '(created when you turn sharing on)', 'disable-json-api' ) );
		?>
		<section class="dra-box" aria-labelledby="dra-share">
			<div class="dra-status<?php echo 'yes' === $state ? ' is-on' : ''; ?>">
				<div>
					<?php if ( 'yes' === $state ) : ?>
						<h2 id="dra-share"><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e( 'You\'re sharing usage data', 'disable-json-api' ); ?></h2>
						<p class="dra-desc">
							<?php
							/* translators: %s: date */
							echo esc_html( sprintf( __( 'Since %s. Thank you!', 'disable-json-api' ), wp_date( get_option( 'date_format' ), Telemetry::since() ) ) );
							?>
						</p>
					<?php elseif ( 'no' === $state ) : ?>
						<h2 id="dra-share">
							<?php
							/* translators: %s: the word "not", shown in red */
							printf( esc_html__( 'You are %s sharing usage data', 'disable-json-api' ), '<span class="dra-not">' . esc_html__( 'not', 'disable-json-api' ) . '</span>' );
							?>
						</h2>
						<p class="dra-desc"><?php esc_html_e( 'Nothing is sent. You can turn sharing on here at any time.', 'disable-json-api' ); ?></p>
					<?php else : ?>
						<h2 id="dra-share"><?php esc_html_e( 'You\'re not sharing usage data', 'disable-json-api' ); ?></h2>
						<p class="dra-desc"><?php esc_html_e( 'Nothing is sent unless you turn this on.', 'disable-json-api' ); ?></p>
					<?php endif; ?>
				</div>
				<?php
				if ( 'yes' === $state ) {
					self::form( array( 'stop' => array( __( 'Stop sharing', 'disable-json-api' ), false ) ) );
				} elseif ( 'no' === $state ) {
					self::form( array( 'share' => array( __( 'Share usage data', 'disable-json-api' ), true ) ) );
				} else {
					self::form(
						array(
							'share'   => array( __( 'Share usage data', 'disable-json-api' ), true ),
							'decline' => array( __( 'No thanks', 'disable-json-api' ), false ),
						)
					);
				}
				?>
			</div>
		</section>

		<?php if ( '' === $state ) : // The pitch is only for deciding: "No thanks" is final, and sharing needs no persuading. ?>
		<section class="dra-box dra-letter" aria-label="<?php esc_attr_e( 'A note from the developer', 'disable-json-api' ); ?>">
			<p><?php esc_html_e( 'Hey there, I\'m Dave, the developer behind this plugin, and I wanted to be candid real quick about why your opt-in matters.', 'disable-json-api' ); ?></p>
			<p><?php esc_html_e( 'When you opt in, your site\'s settings help tell me how real users are using the plugin in practice. That lets me make the plugin better for everyone in future updates.', 'disable-json-api' ); ?></p>
			<p><?php esc_html_e( 'That\'s it. That\'s the pitch.', 'disable-json-api' ); ?></p>
			<p><?php esc_html_e( 'If you\'d like to opt in, please do so above. And if not, that\'s cool too. Thanks for using the plugin either way 👍', 'disable-json-api' ); ?></p>
		</section>
		<?php endif; ?>

		<section class="dra-box" aria-label="<?php esc_attr_e( 'What sharing means', 'disable-json-api' ); ?>">
			<dl class="dra-sharing">
				<dt><?php esc_html_e( 'What is sent', 'disable-json-api' ); ?></dt>
				<dd><ul>
					<li><?php esc_html_e( 'Your rules: each role\'s default and which groups, families and endpoints it allows or blocks.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( 'The names in those rules as they are, including custom endpoint and role names. These can reveal which plugins your site runs.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( 'Whether this is a multisite network.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( 'A random ID created for this site when you turn sharing on, so reports from the same site can be grouped. It isn\'t based on your site\'s address, and it\'s deleted when you stop sharing.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( 'Your WordPress, PHP and plugin versions.', 'disable-json-api' ); ?></li>
				</ul></dd>
				<dt><?php esc_html_e( 'What is never sent', 'disable-json-api' ); ?></dt>
				<dd><ul>
					<li><?php esc_html_e( 'Your site\'s address.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( 'Your content, users, email addresses or passwords.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( 'The requests your site blocked.', 'disable-json-api' ); ?></li>
				</ul></dd>
				<dt><?php esc_html_e( 'Where it goes', 'disable-json-api' ); ?></dt>
				<dd>
					<code>telemetry.binarytemplar.com</code>, <?php esc_html_e( 'run by the plugin\'s author.', 'disable-json-api' ); ?>
					<a href="<?php echo esc_url( Telemetry::PRIVACY_URL ); ?>"><?php esc_html_e( 'How we handle this data', 'disable-json-api' ); ?></a>
				</dd>
				<dt><?php esc_html_e( 'When', 'disable-json-api' ); ?></dt>
				<dd><?php esc_html_e( 'Periodically while sharing is on. Stopping takes effect immediately, and nothing more is sent.', 'disable-json-api' ); ?></dd>
			</dl>
		</section>

		<section class="dra-box">
			<details class="dra-preview">
				<summary><?php esc_html_e( 'What would be sent from this site', 'disable-json-api' ); ?></summary>
				<?php
				// The rules are shown as a placeholder: the point is everything sent besides them.
				$payload['rules'] = '__RULES__';
				$preview          = str_replace( '"__RULES__"', '{{your_saved_rules}}', wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
				?>
				<pre><?php echo esc_html( $preview ); ?></pre>
			</details>
		</section>
		<?php
	}
}
