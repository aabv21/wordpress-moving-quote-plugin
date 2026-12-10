<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Tests\Delivery;

use Chivabox\MovingQuote\Delivery\{JwtSigner, TestPing};
use PHPUnit\Framework\TestCase;

final class TestPingTest extends TestCase {
	private const UUID   = '0b6f1c2e-3d4a-4b5c-8d6e-7f8091a2b3c4';
	private const SECRET = 'a-test-secret-of-at-least-32-characters';

	public function test_the_body_is_only_the_marker_and_a_request_uuid(): void {
		self::assertSame( '{"test":true,"request_uuid":"' . self::UUID . '"}', TestPing::body( self::UUID ) );
	}

	public function test_the_token_binds_the_body_and_the_uuid_and_verifies_with_the_secret(): void {
		$body  = TestPing::body( self::UUID );
		$token = TestPing::token( self::UUID, $body, self::SECRET, 1000 );

		[ $header, $claims, $signature ] = explode( '.', $token );
		$decoded                         = json_decode( (string) base64_decode( strtr( $claims, '-_', '+/' ), true ), true );

		self::assertIsArray( $decoded );
		self::assertSame( self::UUID, $decoded['jti'] );
		self::assertSame( hash( 'sha256', $body ), $decoded['body_sha256'] );
		self::assertSame( 1000, $decoded['iat'] );
		self::assertSame( 1300, $decoded['exp'] );
		self::assertSame( $token, JwtSigner::hs256( $decoded, self::SECRET ) );
		self::assertNotSame( $signature, explode( '.', JwtSigner::hs256( $decoded, 'another-secret-another-secret-12345' ) )[2] );
	}
}
