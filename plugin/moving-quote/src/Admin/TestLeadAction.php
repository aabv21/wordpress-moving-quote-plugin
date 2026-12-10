<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Admin;

use Chivabox\MovingQuote\Delivery\{ResponseCheck, TestPing, WebhookClient};
use Chivabox\MovingQuote\Settings\Options;

/**
 * "Send test lead" on the Settings page: signs a marked test request with the saved secret, posts
 * it to the saved webhook URL and shows the outcome. Like every admin handler it checks
 * `manage_options` first (403), then the nonce.
 */
final class TestLeadAction {
	public const ACTION = 'moving_quote_send_test_lead';

	private const RESULT_TTL = 60;

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle' ] );
	}

	public static function handle(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'moving-quote' ), 403 );
		}
		check_admin_referer( self::ACTION );

		if ( ! Options::delivery_enabled() ) {
			self::finish( false, __( 'Set and save the webhook URL, secret and team email first.', 'moving-quote' ) );
		}

		$uuid  = wp_generate_uuid4();
		$body  = TestPing::body( $uuid );
		$token = TestPing::token( $uuid, $body, Options::webhook_secret(), time() );
		$error = WebhookClient::send( Options::webhook_url(), $token, $body, ResponseCheck::TEST_STATUSES );

		if ( null === $error ) {
			self::finish( true, __( 'n8n acknowledged the test request (HTTP 200). Nothing was recorded and no email was sent.', 'moving-quote' ) );
		}

		self::finish(
			false,
			/* translators: %s: the HTTP status and response excerpt, or the connection error */
			sprintf( __( 'The test request failed: %s', 'moving-quote' ), $error )
		);
	}

	/** Shows the stored outcome once, to the user who clicked. */
	public static function render_result(): void {
		$key    = self::result_key();
		$result = get_transient( $key );
		if ( ! is_array( $result ) || ! isset( $result['ok'], $result['message'] ) || ! is_string( $result['message'] ) ) {
			return;
		}
		delete_transient( $key );

		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			true === $result['ok'] ? 'notice-success' : 'notice-error',
			esc_html( $result['message'] )
		);
	}

	public static function render_button(): void {
		?>
		<h2><?php esc_html_e( 'Test the connection', 'moving-quote' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Sends a signed, clearly marked test request to the saved webhook URL. n8n acknowledges it and records nothing: no sheet row and no email. Save your changes first.', 'moving-quote' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<?php wp_nonce_field( self::ACTION ); ?>
			<?php submit_button( __( 'Send test lead', 'moving-quote' ), 'secondary', 'moving-quote-send-test-lead', true, Options::delivery_enabled() ? [] : [ 'disabled' => 'disabled' ] ); ?>
		</form>
		<?php
	}

	private static function finish( bool $ok, string $message ): never {
		set_transient(
			self::result_key(),
			[
				'ok'      => $ok,
				'message' => $message,
			],
			self::RESULT_TTL
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::SETTINGS_SLUG ) );
		exit;
	}

	private static function result_key(): string {
		return 'moving_quote_test_lead_' . get_current_user_id();
	}
}
