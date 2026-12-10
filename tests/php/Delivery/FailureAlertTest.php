<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Tests\Delivery;

use Chivabox\MovingQuote\Delivery\{Backoff, FailureAlert, SyncTransition};
use PHPUnit\Framework\TestCase;

final class FailureAlertTest extends TestCase {
	private const NOW = 1000;

	public function test_the_attempt_that_gives_up_alerts_once_when_the_row_was_updated(): void {
		$update = SyncTransition::after_attempt( Backoff::MAX_ATTEMPTS - 1, false, 'HTTP 500', self::NOW );
		self::assertTrue( FailureAlert::should_send( $update, true ) );
	}

	public function test_a_late_write_that_changed_no_row_never_alerts_again(): void {
		$update = SyncTransition::after_attempt( Backoff::MAX_ATTEMPTS - 1, false, 'HTTP 500', self::NOW );
		self::assertFalse( FailureAlert::should_send( $update, false ) );
	}

	public function test_a_retry_that_will_run_again_does_not_alert(): void {
		$update = SyncTransition::after_attempt( 0, false, 'HTTP 500', self::NOW );
		self::assertFalse( FailureAlert::should_send( $update, true ) );
	}

	public function test_a_success_does_not_alert(): void {
		$update = SyncTransition::after_attempt( 3, true, '', self::NOW );
		self::assertFalse( FailureAlert::should_send( $update, true ) );
	}

	public function test_the_message_is_plain_text_with_the_reference_and_the_link_only(): void {
		$message = self::build( 'https://example.com/wp-admin/admin.php?page=moving-quote' );

		self::assertSame( '[Chivabox Movers] Lead MQ-0B6F1C2E could not be delivered', $message['subject'] );
		self::assertStringContainsString( 'MQ-0B6F1C2E', $message['body'] );
		self::assertStringContainsString( "\nhttps://example.com/wp-admin/admin.php?page=moving-quote\n", $message['body'] );
		self::assertStringNotContainsString( '<', $message['body'] );
	}

	public function test_the_wording_comes_from_the_formats_it_is_given(): void {
		$message = FailureAlert::message(
			'MQ-0B6F1C2E',
			'https://example.com/wp-admin/admin.php?page=moving-quote',
			'Chivabox Movers',
			'[%1$s] No se pudo entregar la solicitud %2$s',
			'La solicitud %s no se pudo entregar.',
			'Reintente el envío:'
		);

		self::assertSame( '[Chivabox Movers] No se pudo entregar la solicitud MQ-0B6F1C2E', $message['subject'] );
		self::assertStringStartsWith( "La solicitud MQ-0B6F1C2E no se pudo entregar.\n\nReintente el envío:\n", $message['body'] );
	}

	/** @return array{subject: string, body: string} */
	private static function build( string $url ): array {
		return FailureAlert::message(
			'MQ-0B6F1C2E',
			$url,
			'Chivabox Movers',
			'[%1$s] Lead %2$s could not be delivered',
			'Lead %s could not be delivered to n8n after repeated attempts, so it is marked Failed.',
			'Find it in the Leads list and use Retry delivery once the cause is fixed:'
		);
	}
}
