<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Leads;

use Chivabox\MovingQuote\Delivery\SyncUpdate;
use Chivabox\MovingQuote\Pricing\Estimate;
use ValueError;

/**
 * Reads and writes the leads table directly, uncached: the admin list and the outbox always need
 * the latest state.
 */
final class LeadRepository {
	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'moving_quote_leads';
	}

	/**
	 * Returns the inserted row, or null when `request_uuid` already exists (the unique index makes a
	 * duplicate submission safe to retry). Any other failure throws `RuntimeException`, so a
	 * database error is never mistaken for a duplicate.
	 */
	public function insert( LeadDraft $draft, Estimate $estimate, int $now, int $next_attempt_at, string $locale = '' ): ?LeadRecord {
		global $wpdb;

		$extras = implode( ',', array_map( static fn ( $extra ): string => $extra->value, $draft->quote->extras ) );

		$previous_suppress = $wpdb->suppress_errors( true );
		$inserted          = $wpdb->insert(
			$this->table(),
			[
				'request_uuid'      => $draft->submission_id,
				'created_at'        => gmdate( 'Y-m-d H:i:s', $now ),
				'status'            => LeadStatus::New->value,
				'move_type'         => $draft->quote->type->value,
				'rooms'             => $draft->quote->rooms,
				'origin_city'       => $draft->quote->origin,
				'destination_city'  => $draft->quote->destination,
				'distance_km'       => $estimate->distance_km,
				'move_date'         => $draft->move_date,
				'extras'            => $extras,
				'customer_name'     => $draft->name,
				'phone'             => $draft->phone,
				'email'             => $draft->email,
				'consent_at'        => gmdate( 'Y-m-d H:i:s', $now ),
				'estimate_cop'      => $estimate->amount,
				'estimate_low_cop'  => $estimate->low,
				'estimate_high_cop' => $estimate->high,
				'sync_status'       => SyncStatus::Pending->value,
				'attempts'          => 0,
				'next_attempt_at'   => $next_attempt_at,
				'last_error'        => '',
				'sent_at'           => null,
				'locale'            => $locale,
			],
			[ '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%s' ]
		);
		$wpdb->suppress_errors( $previous_suppress );

		if ( false !== $inserted ) {
			return $this->find_by_uuid( $draft->submission_id );
		}

		$existing = $this->find_by_uuid( $draft->submission_id );
		if ( null !== $existing ) {
			return null;
		}

		// NOTE: $wpdb->last_error carries no PII only while no unique or check constraint covers
		// phone or email; such a constraint could echo the rejected value, so revisit this then.
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never rendered as HTML; logged without PII by the caller.
		throw new \RuntimeException( 'Lead insert failed: ' . $wpdb->last_error );
	}

	public function find_by_uuid( string $uuid ): ?LeadRecord {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %i interpolates the table name inside prepare() itself.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE request_uuid = %s', $this->table(), $uuid ), ARRAY_A );
		return self::typed_row( $row );
	}

	public function find( int $id ): ?LeadRecord {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %i interpolates the table name inside prepare() itself.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );
		return self::typed_row( $row );
	}

	/**
	 * Every lead with this exact `email`, newest first, for the personal-data exporter. Skips an
	 * unparseable row, like `page()` and `chunk_after()`.
	 *
	 * @return list<LeadRecord>
	 */
	public function find_by_email( string $email ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %i interpolates the table name inside prepare() itself.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY created_at DESC, id DESC', $this->table(), $email ),
			ARRAY_A
		);

		/** @var list<array<string, string|null>>|null $rows ARRAY_A always keys by column name */
		return self::parseable_rows( $rows ?? [] );
	}

	/**
	 * Every `request_uuid` for this exact `email`, newest first, whether or not its `status`
	 * parses. The eraser reads these before deleting, to name the copies it can't reach (the
	 * sheet row, the sent emails, a failed n8n execution).
	 *
	 * @return list<string>
	 */
	public function uuids_by_email( string $email ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %i interpolates the table name inside prepare() itself.
		$uuids = $wpdb->get_col( $wpdb->prepare( 'SELECT request_uuid FROM %i WHERE email = %s ORDER BY created_at DESC, id DESC', $this->table(), $email ) );

		/** @var list<string> $uuids get_col() returns a plain list of column values */
		return $uuids;
	}

	/**
	 * Deletes exactly these rows in one statement and returns the count. It never parses a row, so
	 * one with an unparseable `status` is still erased.
	 *
	 * @param list<string> $uuids
	 */
	public function delete_by_uuids( array $uuids ): int {
		global $wpdb;

		if ( [] === $uuids ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $uuids ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- %i interpolates the table name inside prepare() itself, and the placeholders are one `%s` per UUID.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE request_uuid IN ( {$placeholders} )", $this->table(), ...$uuids ) );

		return false === $deleted ? 0 : $deleted;
	}

	private static function typed_row( mixed $row ): ?LeadRecord {
		if ( ! is_array( $row ) ) {
			return null;
		}
		/** @var array<string, string|null> $row ARRAY_A always keys by column name */
		return LeadRecord::from_row( $row );
	}

	/**
	 * Pending rows with `next_attempt_at <= $now`, oldest first. Returned raw, not as `LeadRecord`,
	 * so a row with an unknown `status` still reaches the caller, which records the failure and
	 * moves on instead of losing the batch.
	 *
	 * @return list<array<string, string|null>>
	 */
	public function due( int $now, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %i interpolates the table name inside prepare() itself.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE sync_status = %s AND next_attempt_at <= %d ORDER BY next_attempt_at ASC, id ASC LIMIT %d',
				$this->table(),
				SyncStatus::Pending->value,
				$now,
				$limit
			),
			ARRAY_A
		);

		/** @var list<array<string, string|null>>|null $rows ARRAY_A always keys by column name */
		return $rows ?? [];
	}

	/**
	 * Claims a due row: an UPDATE guarded by `id`, the current `next_attempt_at`, and
	 * `sync_status = 'pending'`. True only when exactly one row changed.
	 *
	 * Callers must keep `$expected_next_attempt_at < $lease_until` (always true for a row from
	 * `due()`): a same-value UPDATE reports 0 rows changed, which would read as a failed claim.
	 */
	public function claim( int $id, int $expected_next_attempt_at, int $lease_until ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %i interpolates the table name inside prepare() itself.
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET next_attempt_at = %d WHERE id = %d AND next_attempt_at = %d AND sync_status = %s',
				$this->table(),
				$lease_until,
				$id,
				$expected_next_attempt_at,
				SyncStatus::Pending->value
			)
		);

		return 1 === $changed;
	}

	/**
	 * Stores a delivery attempt's result, only while `sync_status = 'pending'` and `attempts` is
	 * still the count this attempt started from, so a stale-lease worker never overwrites a row
	 * another run marked `sent`, or one a Retry has since reset. A write that matches nothing is
	 * skipped; the row keeps its lease and cron retries it. True when the row changed.
	 */
	public function apply_sync( int $id, SyncUpdate $update ): bool {
		global $wpdb;

		$updated = $wpdb->update(
			$this->table(),
			[
				'sync_status'     => $update->status->value,
				'attempts'        => $update->attempts,
				'next_attempt_at' => $update->next_attempt_at,
				'last_error'      => $update->last_error,
				'sent_at'         => null === $update->sent_at ? null : gmdate( 'Y-m-d H:i:s', $update->sent_at ),
			],
			[
				'id'          => $id,
				'sync_status' => SyncStatus::Pending->value,
				'attempts'    => $update->attempts - 1,
			],
			[ '%s', '%d', '%d', '%s', '%s' ],
			[ '%d', '%s', '%d' ]
		);

		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * One page of leads matching `$filter`, in its sort order (newest first by default). `$page` is
	 * 1-based.
	 *
	 * @return list<LeadRecord>
	 */
	public function page( LeadFilter $filter, int $page, int $per_page ): array {
		global $wpdb;

		$where = $filter->where( $wpdb->esc_like( ... ) );
		$args  = [ $this->table(), ...$where['args'], $per_page, max( 0, $page - 1 ) * $per_page ];

		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- %i is the table; LeadFilter's WHERE holds only %s placeholders and its ORDER BY comes from a column allowlist.
		$sql = $wpdb->prepare( 'SELECT * FROM %i' . $where['sql'] . $filter->order_by() . ' LIMIT %d OFFSET %d', $args );

		/** @var list<array<string, string|null>>|null $rows ARRAY_A always keys by column name */
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		return self::parseable_rows( $rows ?? [] );
	}

	/**
	 * The count for every `LeadStatus` (zero included) plus `all`, from one `GROUP BY` query. With a
	 * `$filter`, only the leads matching its search and dates count (its status is ignored), so the
	 * status links show how many each would list.
	 *
	 * @return array<string, int>
	 */
	public function count_by_status( ?LeadFilter $filter = null ): array {
		global $wpdb;

		$where = ( $filter?->without_status() ?? new LeadFilter() )->where( $wpdb->esc_like( ... ) );

		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- %i is the table; LeadFilter's WHERE holds only %s placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i' . $where['sql'] . ' GROUP BY status', [ $this->table(), ...$where['args'] ] ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		$counts = [ 'all' => 0 ];
		foreach ( LeadStatus::cases() as $case ) {
			$counts[ $case->value ] = 0;
		}

		/** @var list<array{status: string, total: string}> $typed_rows ARRAY_A always keys by column name */
		$typed_rows = $rows ?? [];
		foreach ( $typed_rows as $row ) {
			$total                    = (int) $row['total'];
			$counts[ $row['status'] ] = $total;
			$counts['all']           += $total;
		}

		return $counts;
	}

	/** Leads created at or after `$utc_datetime` (a `Y-m-d H:i:s` string in UTC). */
	public function count_created_since( string $utc_datetime ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %i interpolates the table name inside prepare() itself.
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created_at >= %s', $this->table(), $utc_datetime ) );

		return (int) $count;
	}

	/**
	 * Trimmed, control characters other than the line feed removed, cut to 2,000 characters.
	 */
	public static function clean_notes( string $notes ): string {
		$notes = str_replace( "\r\n", "\n", $notes );
		$notes = (string) preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]/', '', $notes );

		return mb_substr( trim( $notes ), 0, 2000 );
	}

	/**
	 * Stamps the customer's date confirmation once: a lead already confirmed, or lost, is left as
	 * it is. True only when this call changed the row.
	 */
	public function confirm_date( string $request_uuid, string $now_utc ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %i interpolates the table name inside prepare() itself.
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET date_confirmed_at = %s WHERE request_uuid = %s AND date_confirmed_at IS NULL AND status <> %s',
				$this->table(),
				$now_utc,
				$request_uuid,
				LeadStatus::Lost->value
			)
		);

		return 1 === $changed;
	}

	/** True when a row with `$id` exists, even if the value didn't change. */
	public function update_notes( int $id, string $notes ): bool {
		global $wpdb;

		$changed = $wpdb->update( $this->table(), [ 'notes' => self::clean_notes( $notes ) ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );

		return false !== $changed && null !== $this->find( $id );
	}

	/** True when a row with `$id` exists, even if the value didn't change. */
	public function update_status( int $id, LeadStatus $status ): bool {
		global $wpdb;

		$changed = $wpdb->update(
			$this->table(),
			[ 'status' => $status->value ],
			[ 'id' => $id ],
			[ '%s' ],
			[ '%d' ]
		);

		if ( false === $changed ) {
			return false;
		}

		return null !== $this->find( $id );
	}

	/**
	 * Moves a `failed` lead back to `pending`, 0 attempts, due now. Any other row is a no-op.
	 */
	public function requeue( int $id, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %i interpolates the table name inside prepare() itself.
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET sync_status = %s, attempts = 0, next_attempt_at = %d, last_error = %s WHERE id = %d AND sync_status = %s',
				$this->table(),
				SyncStatus::Pending->value,
				$now,
				'',
				$id,
				SyncStatus::Failed->value
			)
		);

		return 1 === $changed;
	}

	/**
	 * Leads matching `$filter` (its sort is ignored) with `id > $after_id`, ascending by id: the CSV export's cursor. Unlike `page()`'s
	 * `created_at` order, an id cursor never re-reads or skips a row added mid-export.
	 *
	 * `records` can be shorter than `raw_count` when unparseable rows were skipped. Callers loop on
	 * `raw_count`, not `count( records )`, or a batch with a bad row ends the export early, and
	 * advance the cursor to `last_raw_id`, so a skipped last row is never re-fetched.
	 *
	 * @return array{records: list<LeadRecord>, raw_count: int, last_raw_id: int}
	 */
	public function chunk_after( LeadFilter $filter, int $after_id, int $limit ): array {
		global $wpdb;

		$where = $filter->where( $wpdb->esc_like( ... ) );
		$sql   = '' === $where['sql'] ? ' WHERE id > %d' : $where['sql'] . ' AND id > %d';
		$args  = [ $this->table(), ...$where['args'], $after_id, $limit ];

		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- %i is the table; LeadFilter's WHERE holds only %s placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i' . $sql . ' ORDER BY id ASC LIMIT %d', $args ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		/** @var list<array<string, string|null>>|null $rows ARRAY_A always keys by column name */
		$raw_rows = $rows ?? [];
		$last_row = $raw_rows[ count( $raw_rows ) - 1 ] ?? null;

		return [
			'records'     => self::parseable_rows( $raw_rows ),
			'raw_count'   => count( $raw_rows ),
			'last_raw_id' => null === $last_row ? $after_id : (int) $last_row['id'],
		];
	}

	/**
	 * Every `failed` row plus every `pending` row created (UTC) before `$stale_before`, excluding
	 * leads already `won` or `lost`: closing the lead resolves the notice too.
	 */
	public function count_stuck( int $stale_before ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %i interpolates the table name inside prepare() itself.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status NOT IN ( %s, %s ) AND ( sync_status = %s OR ( sync_status = %s AND created_at < %s ) )',
				$this->table(),
				LeadStatus::Won->value,
				LeadStatus::Lost->value,
				SyncStatus::Failed->value,
				SyncStatus::Pending->value,
				gmdate( 'Y-m-d H:i:s', $stale_before )
			)
		);

		return (int) $count;
	}

	/** A missing id is a no-op. */
	public function delete( int $id ): void {
		global $wpdb;

		$wpdb->delete( $this->table(), [ 'id' => $id ], [ '%d' ] );
	}

	/**
	 * Skips a row `LeadRecord::from_row()` can't parse (most likely a `status` from another plugin
	 * version), so one bad row never fatals the Leads page or the CSV export.
	 *
	 * @param list<array<string, string|null>> $rows
	 * @return list<LeadRecord>
	 */
	private static function parseable_rows( array $rows ): array {
		$records = [];
		foreach ( $rows as $row ) {
			try {
				$records[] = LeadRecord::from_row( $row );
			} catch ( ValueError ) {
				continue;
			}
		}
		return $records;
	}
}
