<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Delivery;

use Chivabox\MovingQuote\Admin\Menu;
use Chivabox\MovingQuote\Frontend\StatusShortcode;
use Chivabox\MovingQuote\Leads\{LeadRecord, LeadRepository};
use Chivabox\MovingQuote\Plugin;
use Chivabox\MovingQuote\Settings\Options;
use DateTimeZone;
use Throwable;
use ValueError;

/**
 * At-least-once: n8n dedupes on `jti`, and `apply_sync()`'s `pending` guard keeps a `sent` row
 * `sent`. `process_due()` claims each row with a lease first; the inline attempt skips the claim
 * because `insert()` already set `next_attempt_at = now + LEASE_SECONDS`.
 *
 * NOTE: a runner stalled past its lease can be overtaken, and its late write can mask the second
 * runner's outcome when both started from the same attempt count, since `apply_sync()` checks
 * `sync_status` and `attempts`, not the lease. Upgrade path: fence `apply_sync()` on the lease
 * value `claim()` issued.
 */
final class Outbox {
	public const LEASE_SECONDS = 120;
	public const BATCH_SIZE    = 20;

	public static function deliver( LeadRecord $lead ): SyncUpdate {
		$now = time();

		try {
			// blogname is stored entity-encoded (`&amp;`, `&#039;`); the payload needs real characters.
			$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			$business  = Options::business();
			$context   = new PayloadContext( $site_name, Options::team_email(), $business->phone, $business->whatsapp, StatusShortcode::url_for( $lead ) );
			$body      = LeadPayload::body( $lead, $context, new DateTimeZone( Plugin::TIMEZONE ) );
			$claims    = LeadPayload::claims( $lead->request_uuid, $body, $now );
			$jwt       = JwtSigner::hs256( $claims, Options::webhook_secret() );

			$error  = WebhookClient::send( Options::webhook_url(), $jwt, $body );
			$update = SyncTransition::after_attempt( $lead->attempts, null === $error, $error ?? '', $now );
		} catch ( Throwable $e ) {
			// Counts as an attempt, so a persistent fault backs off to `failed`. Only the class is
			// recorded: the message could carry the lead's PII.
			$update = SyncTransition::after_attempt( $lead->attempts, false, 'Internal error: ' . get_class( $e ), $now );
		}

		$applied = ( new LeadRepository() )->apply_sync( $lead->id, $update );
		if ( FailureAlert::should_send( $update, $applied ) ) {
			self::alert_failed( $lead );
		}
		return $update;
	}

	/**
	 * One plain-text email to the team email when a lead turns Failed, in the site language (cron
	 * runs in it; WordPress can't see n8n's `team_locale`). A mail failure, even a throw from a
	 * mail filter, never affects delivery or the rest of the batch; it is logged with no personal data.
	 */
	private static function alert_failed( LeadRecord $lead ): void {
		$to = Options::team_email();
		if ( '' === $to ) {
			return;
		}

		try {
			$message = FailureAlert::message(
				$lead->reference(),
				admin_url( 'admin.php?page=' . Menu::SLUG ),
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				/* translators: 1: site name, 2: lead reference such as MQ-1A2B3C4D */
				__( '[%1$s] Lead %2$s could not be delivered', 'moving-quote' ),
				/* translators: %s: lead reference such as MQ-1A2B3C4D */
				__( 'Lead %s could not be delivered to n8n after repeated attempts, so it is marked Failed.', 'moving-quote' ),
				__( 'Find it in the Leads list (its delivery shows Failed) and use Retry delivery once the cause is fixed:', 'moving-quote' )
			);
			$sent = wp_mail( $to, $message['subject'], $message['body'] );
		} catch ( Throwable ) {
			$sent = false;
		}

		if ( ! $sent ) {
			error_log( 'moving-quote: failed-delivery alert not sent for ' . $lead->reference() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- no dedicated logging service exists; the line carries only the reference.
		}
	}

	/** Returns 0 without querying when delivery is off. */
	public static function process_due(): int {
		if ( ! Options::delivery_enabled() ) {
			return 0;
		}

		$repository = new LeadRepository();
		$rows       = $repository->due( time(), self::BATCH_SIZE );
		$delivered  = 0;

		foreach ( $rows as $row ) {
			try {
				$lead = LeadRecord::from_row( $row );
			} catch ( ValueError $e ) {
				// An unparseable row (likely another version's status) counts as a failed attempt,
				// like a Throwable in deliver(), and never blocks the rest of the batch.
				self::record_poison_row( $repository, $row, $e );
				continue;
			}

			// Lease from claim time, not batch start, so a slow batch never claims with a spent lease.
			if ( ! $repository->claim( $lead->id, $lead->next_attempt_at, time() + self::LEASE_SECONDS ) ) {
				// Claimed by another run, or no longer pending.
				continue;
			}

			self::deliver( $lead );
			++$delivered;
		}

		return $delivered;
	}

	/** @param array<string, string|null> $row a raw due() row that LeadRecord::from_row() rejected */
	private static function record_poison_row( LeadRepository $repository, array $row, ValueError $e ): void {
		$id       = (int) $row['id'];
		$attempts = (int) $row['attempts'];
		$update   = SyncTransition::after_attempt( $attempts, false, 'Internal error: ' . get_class( $e ), time() );
		$repository->apply_sync( $id, $update );
		// NOTE: no alert for a row too broken to parse (no LeadRecord to name); the stuck-delivery notice still counts it.
	}
}
