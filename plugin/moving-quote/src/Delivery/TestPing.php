<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Delivery;

/**
 * The settings page's "Send test lead": `{ test: true, request_uuid }` signed like a lead. n8n's
 * `lead-intake` answers `{ status: 'test' }` and stops, so no row is written and no email is sent.
 */
final class TestPing {
	public static function body( string $request_uuid ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure class; wp_json_encode() is unavailable without WordPress.
		return json_encode(
			[
				'test'         => true,
				'request_uuid' => $request_uuid,
			],
			JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
	}

	public static function token( string $request_uuid, string $body, string $secret, int $now ): string {
		return JwtSigner::hs256( LeadPayload::claims( $request_uuid, $body, $now ), $secret );
	}
}
