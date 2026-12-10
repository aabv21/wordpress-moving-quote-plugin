<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Delivery;

use Chivabox\MovingQuote\Leads\SyncStatus;

/**
 * The email to the team when a lead's delivery gives up. Plain text, and only the reference and a
 * link: no name, phone or email leaves the site in it.
 */
final class FailureAlert {
	/**
	 * Once per lead: `$applied` is false when `apply_sync()` changed no row (the lead had already
	 * left `pending`), so a late duplicate write never alerts twice.
	 */
	public static function should_send( SyncUpdate $update, bool $applied ): bool {
		return $applied && SyncStatus::Failed === $update->status;
	}

	/**
	 * The wording comes in as `sprintf()` formats (`Outbox` translates them into the site language)
	 * so this class stays pure. Subject: `%1$s` site name, `%2$s` reference. Intro: `%1$s`
	 * reference. The action sentence ends in a colon and is followed by the URL.
	 *
	 * @return array{subject: string, body: string}
	 */
	public static function message( string $reference, string $leads_url, string $site_name, string $subject_format, string $intro_format, string $action_text ): array {
		return [
			'subject' => sprintf( $subject_format, $site_name, $reference ),
			'body'    => sprintf( $intro_format, $reference ) . "\n\n" . $action_text . "\n" . $leads_url . "\n",
		];
	}
}
