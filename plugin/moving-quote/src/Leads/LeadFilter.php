<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Leads;

use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * What the Leads screen asks for: a status, a search term, a move-date range and a sort. Pure:
 * it validates the raw request values and builds the `WHERE` and `ORDER BY` pieces, and
 * `LeadRepository` runs them through `$wpdb->prepare()`. No user value is ever concatenated into
 * SQL: values become `%s` placeholders, and the sort column and direction come from an allowlist.
 */
final class LeadFilter {
	public const DEFAULT_ORDERBY = 'received';
	public const DEFAULT_ORDER   = 'desc';
	public const SEARCH_MAX_LEN  = 100;

	/** Sort key in the URL => column. Only these can reach an `ORDER BY`. */
	private const SORT_COLUMNS = [
		'received' => 'created_at',
		'move'     => 'move_date',
		'estimate' => 'estimate_cop',
	];

	private const SEARCH_COLUMNS = [ 'customer_name', 'email', 'phone' ];

	public function __construct(
		public readonly ?LeadStatus $status = null,
		public readonly string $search = '',
		public readonly ?string $date_from = null,
		public readonly ?string $date_to = null,
		public readonly string $orderby = self::DEFAULT_ORDERBY,
		public readonly string $order = self::DEFAULT_ORDER,
	) {
	}

	/**
	 * Unknown or malformed values fall back to "not set", never an error. A range given backwards
	 * is swapped, so it still shows the leads between the two dates.
	 *
	 * @param array<array-key, mixed> $query Already unslashed request values.
	 */
	public static function from_query( array $query ): self {
		$from = self::date( $query['move_from'] ?? null );
		$to   = self::date( $query['move_to'] ?? null );
		if ( null !== $from && null !== $to && $from > $to ) {
			[ $from, $to ] = [ $to, $from ];
		}

		$orderby = $query['orderby'] ?? null;
		$order   = $query['order'] ?? null;

		return new self(
			self::status( $query['status'] ?? null ),
			self::clean_search( $query['s'] ?? null ),
			$from,
			$to,
			is_string( $orderby ) && isset( self::SORT_COLUMNS[ $orderby ] ) ? $orderby : self::DEFAULT_ORDERBY,
			is_string( $order ) && 'asc' === strtolower( $order ) ? 'asc' : self::DEFAULT_ORDER,
		);
	}

	/** The same filter without its status: what the status links count. */
	public function without_status(): self {
		return new self( null, $this->search, $this->date_from, $this->date_to, $this->orderby, $this->order );
	}

	public function is_filtered(): bool {
		return null !== $this->status || '' !== $this->search || null !== $this->date_from || null !== $this->date_to;
	}

	/**
	 * The URL arguments that rebuild this filter, left out when unset or default, so a link or a
	 * hidden field carries the search, the dates and a non-default sort. The status is separate: a
	 * status link sets its own.
	 *
	 * @return array<string, string>
	 */
	public function query_args(): array {
		$args = [
			's'         => $this->search,
			'move_from' => $this->date_from ?? '',
			'move_to'   => $this->date_to ?? '',
		];
		if ( self::DEFAULT_ORDERBY !== $this->orderby || self::DEFAULT_ORDER !== $this->order ) {
			$args['orderby'] = $this->orderby;
			$args['order']   = $this->order;
		}

		return array_filter( $args, static fn ( string $value ): bool => '' !== $value );
	}

	/** @return list<string> The sort keys a column header may offer. */
	public static function sort_keys(): array {
		return array_keys( self::SORT_COLUMNS );
	}

	/**
	 * A `WHERE` clause for `$wpdb->prepare()` (empty when nothing filters) and its arguments, in
	 * placeholder order. `$esc_like` is `$wpdb->esc_like`, so `%` and `_` in a search term match
	 * themselves.
	 *
	 * @param Closure(string): string $esc_like
	 * @return array{sql: string, args: list<string>}
	 */
	public function where( Closure $esc_like ): array {
		$clauses = [];
		$args    = [];

		if ( null !== $this->status ) {
			$clauses[] = 'status = %s';
			$args[]    = $this->status->value;
		}

		if ( '' !== $this->search ) {
			$likes = [];
			foreach ( self::SEARCH_COLUMNS as $column ) {
				$likes[] = $column . ' LIKE %s';
				$args[]  = '%' . $esc_like( $this->search ) . '%';
			}

			foreach ( self::phone_variants( $this->search ) as $digits ) {
				$likes[] = 'phone LIKE %s';
				$args[]  = '%' . $esc_like( $digits ) . '%';
			}

			$reference = self::reference_prefix( $this->search );
			if ( null !== $reference ) {
				$likes[] = 'request_uuid LIKE %s';
				$args[]  = $esc_like( $reference ) . '%';
			}

			$clauses[] = '(' . implode( ' OR ', $likes ) . ')';
		}

		if ( null !== $this->date_from ) {
			$clauses[] = 'move_date >= %s';
			$args[]    = $this->date_from;
		}
		if ( null !== $this->date_to ) {
			$clauses[] = 'move_date <= %s';
			$args[]    = $this->date_to;
		}

		return [
			'sql'  => array() === $clauses ? '' : ' WHERE ' . implode( ' AND ', $clauses ),
			'args' => $args,
		];
	}

	/**
	 * Built only from the allowlist and constants. The chosen column first, then newest first, so
	 * equal values keep a stable order across pages.
	 */
	public function order_by(): string {
		$column    = self::SORT_COLUMNS[ $this->orderby ] ?? self::SORT_COLUMNS[ self::DEFAULT_ORDERBY ];
		$direction = 'asc' === $this->order ? 'ASC' : 'DESC';

		return 'created_at' === $column
			? " ORDER BY created_at {$direction}, id {$direction}"
			: " ORDER BY {$column} {$direction}, created_at DESC, id DESC";
	}

	private static function status( mixed $value ): ?LeadStatus {
		return is_string( $value ) ? LeadStatus::tryFrom( $value ) : null;
	}

	/** Trimmed, whitespace collapsed, control characters dropped, cut to `SEARCH_MAX_LEN` characters. */
	private static function clean_search( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$text = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
		$text = preg_replace( '/\s+/u', ' ', is_string( $text ) ? $text : '' );

		return mb_substr( trim( is_string( $text ) ? $text : '' ), 0, self::SEARCH_MAX_LEN );
	}

	/** A real calendar date as `Y-m-d`, or null. */
	private static function date( mixed $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value ) ) {
			return null;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );

		return false !== $date && $date->format( 'Y-m-d' ) === $value ? $value : null;
	}

	/**
	 * The term as stored phone digits ("+57 300 123" gives "57300123"), when it is one (3+ digits)
	 * and differs from the raw term. A full Colombian number typed with its country code (57 and
	 * ten digits) also gives the ten digits, since a customer may have typed it without the code.
	 *
	 * @return list<string>
	 */
	private static function phone_variants( string $term ): array {
		$digits = preg_replace( '/[\s().+-]/', '', $term );
		if ( ! is_string( $digits ) || 1 !== preg_match( '/^\d{3,}$/D', $digits ) ) {
			return [];
		}

		$variants = $digits === $term ? [] : [ $digits ];
		if ( 1 === preg_match( '/^57(\d{10})$/D', $digits, $matches ) ) {
			$variants[] = $matches[1];
		}

		return $variants;
	}

	/**
	 * The start of a `request_uuid` that a reference ("MQ-1A2B3C4D", or its 4 to 8 hex digits)
	 * points at: a reference is the first eight hex digits of the UUID, uppercased.
	 */
	private static function reference_prefix( string $term ): ?string {
		if ( 1 !== preg_match( '/^(?:MQ-)?([0-9A-F]{4,8})$/Di', $term, $matches ) ) {
			return null;
		}

		return strtolower( $matches[1] );
	}
}
