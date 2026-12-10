<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Tests\Leads;

use Chivabox\MovingQuote\Leads\LeadFilter;
use Chivabox\MovingQuote\Leads\LeadStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LeadFilterTest extends TestCase {
	private static function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * @param array<string, mixed> $query
	 * @return array{sql: string, args: list<string>}
	 */
	private static function where( array $query ): array {
		return LeadFilter::from_query( $query )->where( static fn ( string $t ): string => self::esc_like( $t ) );
	}

	public function test_no_filter_means_no_where_and_newest_first(): void {
		$filter = LeadFilter::from_query( [] );

		self::assertFalse( $filter->is_filtered() );
		self::assertSame( [ 'sql' => '', 'args' => [] ], self::where( [] ) );
		self::assertSame( ' ORDER BY created_at DESC, id DESC', $filter->order_by() );
	}

	public function test_search_covers_name_email_and_phone_with_escaped_wildcards(): void {
		$where = self::where( [ 's' => '50%_off' ] );

		self::assertSame( ' WHERE (customer_name LIKE %s OR email LIKE %s OR phone LIKE %s)', $where['sql'] );
		self::assertSame( [ '%50\\%\\_off%', '%50\\%\\_off%', '%50\\%\\_off%' ], $where['args'] );
	}

	public function test_search_is_trimmed_collapsed_and_cut(): void {
		self::assertSame( 'ana perez', LeadFilter::from_query( [ 's' => "  ana \n\t perez\x00 " ] )->search );
		self::assertSame( LeadFilter::SEARCH_MAX_LEN, mb_strlen( LeadFilter::from_query( [ 's' => str_repeat( 'ñ', 300 ) ] )->search ) );
		self::assertSame( '', LeadFilter::from_query( [ 's' => [ 'x' ] ] )->search );
	}

	public function test_a_formatted_phone_also_matches_the_stored_digits(): void {
		$where = self::where( [ 's' => '+57 000 000 0001' ] );

		self::assertStringContainsString( 'OR phone LIKE %s)', $where['sql'] );
		self::assertSame( '%570000000001%', $where['args'][3] );
	}

	public function test_a_reference_matches_the_start_of_the_uuid(): void {
		$where = self::where( [ 's' => 'MQ-1A2B3C4D' ] );

		self::assertStringContainsString( 'request_uuid LIKE %s', $where['sql'] );
		self::assertSame( '1a2b3c4d%', $where['args'][3] );
		self::assertCount( 4, self::where( [ 's' => 'mq-1a2b' ] )['args'] );
		self::assertCount( 3, self::where( [ 's' => 'MQ-12' ] )['args'] );
	}

	public function test_the_status_and_dates_combine_with_the_search(): void {
		$where = self::where( [ 'status' => 'won', 's' => 'ana', 'move_from' => '2027-01-01', 'move_to' => '2027-01-31' ] );

		self::assertSame( ' WHERE status = %s AND (customer_name LIKE %s OR email LIKE %s OR phone LIKE %s) AND move_date >= %s AND move_date <= %s', $where['sql'] );
		self::assertSame( [ 'won', '%ana%', '%ana%', '%ana%', '2027-01-01', '2027-01-31' ], $where['args'] );
	}

	public function test_without_status_keeps_the_rest(): void {
		$filter = LeadFilter::from_query( [ 'status' => 'won', 's' => 'ana' ] )->without_status();

		self::assertNull( $filter->status );
		self::assertSame( 'ana', $filter->search );
	}

	public function test_an_unknown_status_is_ignored(): void {
		self::assertNull( LeadFilter::from_query( [ 'status' => 'bogus' ] )->status );
		self::assertSame( LeadStatus::Lost, LeadFilter::from_query( [ 'status' => 'lost' ] )->status );
	}

	/** @return array<string, array{mixed}> */
	public static function invalid_dates(): array {
		return [
			'not a date'   => [ 'tomorrow' ],
			'month 13'     => [ '2027-13-01' ],
			'february 30'  => [ '2027-02-30' ],
			'wrong format' => [ '01/02/2027' ],
			'trailing'     => [ "2027-01-01\n" ],
			'array'        => [ [ '2027-01-01' ] ],
			'null'         => [ null ],
		];
	}

	#[DataProvider( 'invalid_dates' )]
	public function test_an_invalid_date_is_dropped( mixed $value ): void {
		$filter = LeadFilter::from_query( [ 'move_from' => $value, 'move_to' => $value ] );

		self::assertNull( $filter->date_from );
		self::assertNull( $filter->date_to );
	}

	public function test_a_backwards_range_is_swapped(): void {
		$filter = LeadFilter::from_query( [ 'move_from' => '2027-03-01', 'move_to' => '2027-02-01' ] );

		self::assertSame( '2027-02-01', $filter->date_from );
		self::assertSame( '2027-03-01', $filter->date_to );
	}

	public function test_sorting_uses_the_allowlist_only(): void {
		self::assertSame( ' ORDER BY move_date ASC, created_at DESC, id DESC', LeadFilter::from_query( [ 'orderby' => 'move', 'order' => 'asc' ] )->order_by() );
		self::assertSame( ' ORDER BY estimate_cop DESC, created_at DESC, id DESC', LeadFilter::from_query( [ 'orderby' => 'estimate', 'order' => 'DESC' ] )->order_by() );
		self::assertSame( ' ORDER BY created_at ASC, id ASC', LeadFilter::from_query( [ 'orderby' => 'received', 'order' => 'ASC' ] )->order_by() );
	}

	public function test_an_injected_sort_falls_back_to_the_default(): void {
		$filter = LeadFilter::from_query( [ 'orderby' => 'id; DROP TABLE x', 'order' => 'asc; --' ] );

		self::assertSame( ' ORDER BY created_at DESC, id DESC', $filter->order_by() );
		self::assertSame( ' ORDER BY created_at DESC, id DESC', LeadFilter::from_query( [ 'orderby' => 'phone' ] )->order_by() );
	}

	public function test_query_args_carry_only_what_is_set(): void {
		self::assertSame( [], LeadFilter::from_query( [ 'status' => 'won' ] )->query_args() );
		self::assertSame(
			[ 's' => 'ana', 'move_from' => '2027-01-01', 'orderby' => 'move', 'order' => 'asc' ],
			LeadFilter::from_query( [ 's' => 'ana', 'move_from' => '2027-01-01', 'orderby' => 'move', 'order' => 'asc' ] )->query_args()
		);
		self::assertSame( [ 'orderby' => 'received', 'order' => 'asc' ], LeadFilter::from_query( [ 'orderby' => 'received', 'order' => 'asc' ] )->query_args() );
	}

	public function test_a_number_typed_with_the_country_code_also_matches_the_ten_digits_stored_without_it(): void {
		$where = self::where( [ 's' => '+57 300 123 4567' ] );

		self::assertCount( 5, $where['args'] );
		self::assertSame( '%3001234567%', $where['args'][4] );
		self::assertSame( '%573001234567%', $where['args'][3] );
	}

	public function test_a_bare_country_code_number_matches_its_ten_digits_once(): void {
		$where = self::where( [ 's' => '573001234567' ] );

		self::assertSame( [ '%573001234567%', '%573001234567%', '%573001234567%', '%3001234567%' ], $where['args'] );
	}

	public function test_a_ten_digit_number_adds_no_variant(): void {
		self::assertCount( 3, self::where( [ 's' => '3001234567' ] )['args'] );
	}
}
