<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Admin;

use Chivabox\MovingQuote\Leads\{Labels, LeadFilter, LeadRecord, LeadRepository, LeadStatus, SyncStatus};
use Chivabox\MovingQuote\Plugin;
use Chivabox\MovingQuote\Rest\Messages;
use DateTimeImmutable;
use DateTimeZone;
use WP_List_Table;

/**
 * `LeadsPage` requires `wp-admin/includes/class-wp-list-table.php` first: core doesn't autoload it.
 */
final class LeadsListTable extends WP_List_Table {
	public const PER_PAGE = 20;

	private readonly LeadRepository $repository;

	/** @var array<string, int>|null The per-status counts of the current search and dates, read once per load. */
	private ?array $counts = null;

	public function __construct() {
		parent::__construct(
			[
				'singular' => 'lead',
				'plural'   => 'leads',
				'ajax'     => false,
			]
		);
		$this->repository = new LeadRepository();
	}

	/** Null for "All", and for a value `LeadStatus` doesn't recognize. */
	public static function current_status(): ?LeadStatus {
		return self::current_filter()->status;
	}

	/** Status, search, move-date range and sort, from the query string; every value is validated by `LeadFilter`. */
	public static function current_filter(): LeadFilter {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only filter, not a state change; no nonce to check.
		return LeadFilter::from_query( wp_unslash( $_GET ) );
	}

	public static function current_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only filter, not a state change; no nonce to check.
		$value = $_GET['paged'] ?? null;
		$raw   = is_string( $value ) || is_int( $value ) ? absint( $value ) : 1;
		return max( 1, $raw );
	}

	/** @return array<string, string> */
	public function get_columns(): array {
		return [
			'received_at' => __( 'Received', 'moving-quote' ),
			'reference'   => __( 'Reference', 'moving-quote' ),
			'customer'    => __( 'Customer', 'moving-quote' ),
			'move'        => _x( 'Move', 'leads table column: the move date, type, and rooms', 'moving-quote' ),
			'route'       => __( 'Route', 'moving-quote' ),
			'estimate'    => __( 'Estimate', 'moving-quote' ),
			'status'      => __( 'Status', 'moving-quote' ),
			'delivery'    => __( 'Delivery', 'moving-quote' ),
			'notes'       => __( 'Notes', 'moving-quote' ),
		];
	}

	/** @return array<string, array{string, bool, string, string, string}> */
	protected function get_sortable_columns(): array {
		return [
			'received_at' => [ 'received', true, '', '', 'desc' ],
			'move'        => [ 'move', false, '', '', '' ],
			'estimate'    => [ 'estimate', false, '', '', '' ],
		];
	}

	public function no_items(): void {
		if ( self::current_filter()->is_filtered() ) {
			esc_html_e( 'No leads match these filters.', 'moving-quote' );
			return;
		}
		parent::no_items();
	}

	/**
	 * Keyed `'all'` for the unfiltered view, since a `null` key would collapse to `''`.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$filter  = self::current_filter();
		$counts  = $this->counts( $filter );
		$current = $filter->status;
		$base    = add_query_arg( urlencode_deep( $filter->query_args() ), admin_url( 'admin.php?page=' . Menu::SLUG ) );

		$views        = [];
		$views['all'] = self::view_link( $base, null === $current, _x( 'All', 'leads list view', 'moving-quote' ), $counts['all'] ?? 0 );
		foreach ( LeadStatus::cases() as $case ) {
			$url                   = add_query_arg( 'status', $case->value, $base );
			$views[ $case->value ] = self::view_link( $url, $current === $case, Labels::status( $case ), $counts[ $case->value ] ?? 0 );
		}

		return $views;
	}

	/** @return array<string, int> */
	private function counts( LeadFilter $filter ): array {
		$this->counts ??= $this->repository->count_by_status( $filter );

		return $this->counts;
	}

	private static function view_link( string $url, bool $is_current, string $label, int $count ): string {
		return sprintf(
			'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
			esc_url( $url ),
			$is_current ? ' class="current"' : '',
			esc_html( $label ),
			esc_html( (string) $count )
		);
	}

	public function prepare_items(): void {
		$filter = self::current_filter();

		$counts      = $this->counts( $filter );
		$total       = $counts[ null === $filter->status ? 'all' : $filter->status->value ] ?? 0;
		$this->items = $this->repository->page( $filter, self::current_page(), self::PER_PAGE );

		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];
		$this->set_pagination_args(
			[
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			]
		);
	}

	/**
	 * Runs only for an undeclared column; real ones dispatch through `single_row_columns()`.
	 *
	 * @param object|array<string, mixed> $item
	 */
	protected function column_default( $item, $column_name ): string {
		return '';
	}

	private function column_received_at( LeadRecord $lead ): string {
		$local = ( new DateTimeImmutable( $lead->created_at, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( Plugin::TIMEZONE ) );
		return esc_html( $local->format( 'Y-m-d H:i' ) );
	}

	private function column_reference( LeadRecord $lead ): string {
		return esc_html( $lead->reference() );
	}

	private function column_customer( LeadRecord $lead ): string {
		return sprintf(
			'%s<br /><span class="moving-quote-leads__phone">%s</span><br /><span class="moving-quote-leads__email">%s</span>',
			esc_html( $lead->customer_name ),
			esc_html( $lead->phone ),
			esc_html( $lead->email )
		);
	}

	private function column_move( LeadRecord $lead ): string {
		$confirmed = null === $lead->date_confirmed_at ? '' : sprintf( '<br /><span class="moving-quote-leads__confirmed">%s</span>', esc_html__( 'Date confirmed', 'moving-quote' ) );

		return sprintf(
			'%s<br />%s<br />%s%s',
			esc_html( $lead->move_date ),
			esc_html( Labels::move_type( $lead->move_type ) ),
			esc_html(
				sprintf(
					/* translators: %d: number of rooms */
					_n( '%d room', '%d rooms', $lead->rooms, 'moving-quote' ),
					$lead->rooms
				)
			),
			$confirmed
		);
	}

	private function column_route( LeadRecord $lead ): string {
		return sprintf(
			'%s %s %s<br />%s',
			esc_html( $lead->origin_city ),
			esc_html( "\u{2192}" ),
			esc_html( $lead->destination_city ),
			esc_html(
				sprintf(
					/* translators: %s: distance in kilometres, already formatted for the site language */
					__( '%s km', 'moving-quote' ),
					number_format_i18n( $lead->distance_km )
				)
			)
		);
	}

	private function column_estimate( LeadRecord $lead ): string {
		return esc_html( Messages::display( new \Chivabox\MovingQuote\Pricing\Estimate( $lead->estimate_cop, $lead->estimate_low_cop, $lead->estimate_high_cop, $lead->distance_km ) ) );
	}

	private function column_status( LeadRecord $lead ): string {
		$options = '';
		foreach ( LeadStatus::cases() as $case ) {
			$options .= sprintf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $case->value ),
				$case === $lead->status ? ' selected="selected"' : '',
				esc_html( Labels::status( $case ) )
			);
		}

		$delete_url = wp_nonce_url(
			add_query_arg(
				[
					'action' => 'moving_quote_delete_lead',
					'id'     => $lead->id,
				],
				admin_url( 'admin-post.php' )
			),
			'moving_quote_delete_lead_' . $lead->id
		);

		$contacted = LeadStatus::New === $lead->status ? sprintf(
			'<form method="post" action="%1$s" class="moving-quote-leads__contacted">
				<input type="hidden" name="action" value="moving_quote_update_status" />
				<input type="hidden" name="id" value="%2$d" />
				<input type="hidden" name="status" value="%3$s" />
				%4$s
				<button type="submit" class="button button-small">%5$s</button>
			</form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			$lead->id,
			esc_attr( LeadStatus::Contacted->value ),
			wp_nonce_field( 'moving_quote_update_status_' . $lead->id, '_wpnonce', true, false ),
			esc_html__( 'Mark contacted', 'moving-quote' )
		) : '';

		return $contacted . sprintf(
			'<form method="post" action="%1$s">
				<input type="hidden" name="action" value="moving_quote_update_status" />
				<input type="hidden" name="id" value="%2$d" />
				%3$s
				<label class="screen-reader-text" for="moving-quote-status-%2$d">%9$s</label>
				<select id="moving-quote-status-%2$d" name="status">%4$s</select>
				<button type="submit" class="button">%5$s</button>
			</form>
			<a href="%6$s" class="submitdelete moving-quote-leads__delete" onclick="return confirm(%7$s)">%8$s</a>',
			esc_url( admin_url( 'admin-post.php' ) ),
			$lead->id,
			wp_nonce_field( 'moving_quote_update_status_' . $lead->id, '_wpnonce', true, false ),
			$options,
			esc_html_x( 'Update', 'button: save the selected lead status', 'moving-quote' ),
			esc_url( $delete_url ),
			esc_attr( (string) wp_json_encode( __( 'Delete this lead? This cannot be undone.', 'moving-quote' ) ) ),
			esc_html__( 'Delete', 'moving-quote' ),
			esc_html(
				sprintf(
					/* translators: %s: the lead's reference, e.g. MQ-1A2B3C4D */
					__( 'Status of lead %s', 'moving-quote' ),
					$lead->reference()
				)
			)
		);
	}

	private function column_notes( LeadRecord $lead ): string {
		$saved = '';
		if ( '' !== $lead->notes ) {
			$preview = mb_strlen( $lead->notes ) > 140 ? mb_substr( $lead->notes, 0, 140 ) . "\u{2026}" : $lead->notes;
			$saved   = sprintf( '<p class="moving-quote-leads__notes">%s</p>', nl2br( esc_html( $preview ) ) );
		}

		return $saved . sprintf(
			'<details class="moving-quote-leads__edit-notes">
				<summary>%1$s</summary>
				<form method="post" action="%2$s">
					<input type="hidden" name="action" value="moving_quote_update_notes" />
					<input type="hidden" name="id" value="%3$d" />
					%4$s
					<label class="screen-reader-text" for="moving-quote-notes-%3$d">%5$s</label>
					<textarea id="moving-quote-notes-%3$d" name="notes" maxlength="2000" rows="4">%6$s</textarea>
					<button type="submit" class="button">%7$s</button>
				</form>
			</details>',
			esc_html__( 'Edit notes', 'moving-quote' ),
			esc_url( admin_url( 'admin-post.php' ) ),
			$lead->id,
			wp_nonce_field( 'moving_quote_update_notes_' . $lead->id, '_wpnonce', true, false ),
			esc_html(
				sprintf(
					/* translators: %s: the lead's reference, e.g. MQ-1A2B3C4D */
					__( 'Notes for lead %s', 'moving-quote' ),
					$lead->reference()
				)
			),
			esc_textarea( $lead->notes ),
			esc_html__( 'Save notes', 'moving-quote' )
		);
	}

	private function column_delivery( LeadRecord $lead ): string {
		$label = sprintf(
			/* translators: 1: delivery status label (Pending, Sent, or Failed), 2: attempt count */
			_n( '%1$s (%2$d attempt)', '%1$s (%2$d attempts)', $lead->attempts, 'moving-quote' ),
			Labels::sync( $lead->sync_status ),
			$lead->attempts
		);

		$html = sprintf( '<span title="%s">%s</span>', esc_attr( $lead->last_error ), esc_html( $label ) );

		if ( '' !== $lead->last_error ) {
			$html .= sprintf( '<br /><small>%s</small>', esc_html( $lead->last_error ) );
		}

		if ( SyncStatus::Failed === $lead->sync_status ) {
			$retry_url = wp_nonce_url(
				add_query_arg(
					[
						'action' => 'moving_quote_retry_delivery',
						'id'     => $lead->id,
					],
					admin_url( 'admin-post.php' )
				),
				'moving_quote_retry_delivery_' . $lead->id
			);
			$html     .= sprintf( '<br /><a href="%s">%s</a>', esc_url( $retry_url ), esc_html__( 'Retry delivery', 'moving-quote' ) );
		}

		return $html;
	}

	/**
	 * Core's dispatch can't call the `column_$name` methods, which take a `LeadRecord`. Each cell
	 * keeps core's markup (`data-colname`; a `<th scope="row">` with the toggle for the primary
	 * column), which core's narrow-screen stylesheet needs to collapse rows into labelled lines.
	 *
	 * @param object|array<string, mixed> $item
	 */
	protected function single_row_columns( $item ): void {
		if ( ! $item instanceof LeadRecord ) {
			return;
		}

		$primary = $this->get_primary_column_name();
		foreach ( $this->get_columns() as $column_name => $column_label ) {
			$method     = 'column_' . $column_name;
			$value      = method_exists( $this, $method ) ? $this->$method( $item ) : '';
			$classes    = $column_name . ' column-' . $column_name;
			$is_primary = $primary === $column_name;
			if ( $is_primary ) {
				$classes .= ' has-row-actions column-primary';
				// Core's own toggle button: the same markup and text WP_List_Table gives every primary column.
				$value .= $this->handle_row_actions( $item, $column_name, $primary );
			}
			// Each column_$name() method escapes its own values; wp_kses_post() would strip the
			// status column's <form>, <select>, and <input> tags.
			printf(
				'<%1$s class="%2$s" data-colname="%3$s">%4$s</%5$s>',
				$is_primary ? 'th scope="row"' : 'td',
				esc_attr( $classes ),
				esc_attr( wp_strip_all_tags( $column_label ) ),
				$value, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped HTML built by this class's own column_$name() methods (and core's own toggle button), not raw user input.
				$is_primary ? 'th' : 'td'
			);
		}
	}
}
