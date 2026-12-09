<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Delivery;

final class ResponseCheck {
	public const LEAD_STATUSES = [ 'accepted', 'duplicate' ];
	public const TEST_STATUSES = [ 'test' ];

	/**
	 * True only for a 2xx whose JSON body has one of `$statuses`: `accepted` or `duplicate` for a
	 * lead, `test` for the settings page's test request.
	 *
	 * @param list<string> $statuses
	 */
	public static function acknowledged( int $status, string $body, array $statuses = self::LEAD_STATUSES ): bool {
		if ( $status < 200 || $status > 299 ) {
			return false;
		}

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['status'] ) ) {
			return false;
		}

		return in_array( $decoded['status'], $statuses, true );
	}
}
