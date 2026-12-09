<?php
/**
 * Plugin Name: Chivabox Movers: local mail
 * Description: Sends WordPress's own mail to the Compose stack's Mailpit inbox when MOVING_QUOTE_SMTP_HOST is set.
 * License: MIT
 *
 * Part of the demo site, not of the moving-quote plugin, which keeps calling `wp_mail()` as on any
 * host. The Docker images ship no mail transport, so without this the Failed-delivery alert would
 * be lost. Active only when the environment names an SMTP host (`compose.yaml` sets it); a real
 * host sends through its own mail or an SMTP plugin.
 *
 * @package Chivabox\MovingQuote
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$chivabox_smtp_host = getenv( 'MOVING_QUOTE_SMTP_HOST' );

if ( is_string( $chivabox_smtp_host ) && '' !== $chivabox_smtp_host ) {
	$chivabox_smtp_port = (int) getenv( 'MOVING_QUOTE_SMTP_PORT' );

	add_action(
		'phpmailer_init',
		/** @param \PHPMailer\PHPMailer\PHPMailer $mailer */
		static function ( $mailer ) use ( $chivabox_smtp_host, $chivabox_smtp_port ): void {
			// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's own property names.
			$mailer->isSMTP();
			$mailer->Host        = $chivabox_smtp_host;
			$mailer->Port        = $chivabox_smtp_port > 0 ? $chivabox_smtp_port : 1025;
			$mailer->SMTPAuth    = false;
			$mailer->SMTPAutoTLS = false;
			$mailer->SMTPSecure  = '';
			// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
	);

	// WordPress builds `wordpress@<site host>`, and `wordpress@localhost` fails PHPMailer's address check.
	add_filter(
		'wp_mail_from',
		static fn (): string => 'wordpress@example.com'
	);
}
