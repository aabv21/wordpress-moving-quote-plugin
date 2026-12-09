<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote\Admin;

use Chivabox\MovingQuote\Leads\{LeadRepository, LeadStatus};

/**
 * Every handler checks `manage_options` before its nonce, so a user who can't reach the page gets
 * the same error from a handler as from the page.
 */
final class LeadsPage {
	public const NOTICE_ARG = 'moving_quote_notice';

	public static function register_hooks(): void {
		add_action( 'admin_post_moving_quote_update_status', [ self::class, 'handle_update_status' ] );
		add_action( 'admin_post_moving_quote_update_notes', [ self::class, 'handle_update_notes' ] );
		add_action( 'admin_post_moving_quote_export_csv', [ self::class, 'handle_export' ] );
		add_action( 'admin_post_moving_quote_retry_delivery', [ self::class, 'handle_retry' ] );
		add_action( 'admin_post_moving_quote_delete_lead', [ self::class, 'handle_delete' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_styles' ] );
	}

	/** The Leads table's own stylesheet, on that page only. */
	public static function enqueue_styles( string $hook_suffix ): void {
		if ( 'toplevel_page_' . Menu::SLUG !== $hook_suffix ) {
			return;
		}
		wp_enqueue_style( 'moving-quote-admin', plugins_url( 'assets/admin.css', \dirname( __DIR__, 2 ) . '/moving-quote.php' ), [], \Chivabox\MovingQuote\Plugin::VERSION );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'moving-quote' ), 403 );
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$table = new LeadsListTable();
		$table->prepare_items();

		$status     = LeadsListTable::current_status();
		$export_url = add_query_arg(
			array_filter(
				[
					'action' => 'moving_quote_export_csv',
					'status' => $status?->value,
				]
			),
			admin_url( 'admin-post.php' )
		);
		$export_url = wp_nonce_url( $export_url, 'moving_quote_export_csv' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Moving quotes', 'moving-quote' ); ?></h1>
			<?php self::render_notice(); ?>
			<a href="<?php echo esc_url( $export_url ); ?>" class="page-title-action"><?php esc_html_e( 'Export CSV', 'moving-quote' ); ?></a>
			<?php self::render_stats(); ?>
			<?php
			/*
			 * No wrapping <form method="get">: every row prints its own POST form, and HTML drops a
			 * nested form's start tag, so the first row's status controls would fold into the wrapper
			 * and never take effect. Cost: the "Current Page" box can't submit on Enter; every other
			 * pagination control is a plain link. The search and date filters get their own GET form
			 * above the table, with no row forms inside it.
			 */
			?>
			<?php $table->views(); ?>
			<?php self::render_filters( $table ); ?>
			<?php $table->display(); ?>
		</div>
		<?php
	}

	/**
	 * Search and move-date range in one GET form that keeps the status and the sort. Submitting
	 * drops `paged`, so a new filter starts on page one.
	 */
	private static function render_filters( LeadsListTable $table ): void {
		$filter    = LeadsListTable::current_filter();
		$sort_args = array_intersect_key(
			$filter->query_args(),
			[
				'orderby' => 1,
				'order'   => 1,
			]
		);
		?>
		<form method="get" class="moving-quote-leads__filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( Menu::SLUG ); ?>" />
			<?php if ( null !== $filter->status ) : ?>
				<input type="hidden" name="status" value="<?php echo esc_attr( $filter->status->value ); ?>" />
			<?php endif; ?>
			<?php foreach ( $sort_args as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" />
			<?php endforeach; ?>
			<div class="moving-quote-leads__dates">
				<label for="moving-quote-move-from"><?php esc_html_e( 'Move date from', 'moving-quote' ); ?></label>
				<input type="date" id="moving-quote-move-from" name="move_from" value="<?php echo esc_attr( $filter->date_from ?? '' ); ?>" />
				<label for="moving-quote-move-to"><?php echo esc_html_x( 'to', 'leads filter: the end of the move-date range', 'moving-quote' ); ?></label>
				<input type="date" id="moving-quote-move-to" name="move_to" value="<?php echo esc_attr( $filter->date_to ?? '' ); ?>" />
				<button type="submit" class="button"><?php echo esc_html_x( 'Filter', 'button: apply the move-date range', 'moving-quote' ); ?></button>
				<?php if ( $filter->is_filtered() ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::SLUG ) ); ?>"><?php esc_html_e( 'Clear filters', 'moving-quote' ); ?></a>
				<?php endif; ?>
			</div>
			<?php $table->search_box( __( 'Search leads', 'moving-quote' ), 'moving-quote-lead' ); ?>
		</form>
		<?php
	}

	/**
	 * Three tiles under the header, above the views: leads in the last 7 days, leads won (all time),
	 * and the win rate, whose help line says how it is worked out.
	 */
	private static function render_stats(): void {
		$repository = new LeadRepository();
		$stats      = FunnelStats::from( $repository->count_by_status(), $repository->count_created_since( gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) );
		$tiles      = [
			[ __( 'Last 7 days', 'moving-quote' ), (string) $stats->last_7_days, '' ],
			[ __( 'Won (all time)', 'moving-quote' ), (string) $stats->won, '' ],
			[ __( 'Win rate', 'moving-quote' ), null === $stats->win_rate_percent ? "\u{2014}" : sprintf( '%d%%', $stats->win_rate_percent ), __( 'Won ÷ (won + lost).', 'moving-quote' ) ],
		];
		?>
		<div class="moving-quote-leads__stats">
			<?php foreach ( $tiles as [ $label, $value, $help ] ) : ?>
				<div class="moving-quote-leads__stat">
					<span class="moving-quote-leads__stat-value"><?php echo esc_html( $value ); ?></span>
					<span class="moving-quote-leads__stat-label"><?php echo esc_html( $label ); ?></span>
					<?php if ( '' !== $help ) : ?>
						<span class="moving-quote-leads__stat-help"><?php echo esc_html( $help ); ?></span>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private static function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, and the notice text itself carries no state change; the handler that redirected here already checked its own nonce.
		$notice = self::string_field( $_GET, self::NOTICE_ARG );
		$text   = match ( $notice ) {
			'status_updated' => __( 'Lead status updated.', 'moving-quote' ),
			'notes_saved'    => __( 'Notes saved.', 'moving-quote' ),
			'retry_queued'   => __( 'The lead was queued for delivery.', 'moving-quote' ),
			'lead_deleted'   => __( 'The lead was deleted.', 'moving-quote' ),
			default          => '',
		};
		if ( '' === $text ) {
			return;
		}
		printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $text ) );
	}

	public static function handle_update_status(): void {
		$id = self::require_id();
		check_admin_referer( 'moving_quote_update_status_' . $id );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce above already covers this whole request.
		$raw = self::string_field( $_POST, 'status' );
		try {
			$status = LeadStatus::from( $raw );
			( new LeadRepository() )->update_status( $id, $status );
			// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- deliberately empty: an unrecognized status value changes nothing, and the redirect below still confirms the request was received.
		} catch ( \ValueError ) {
		}

		self::redirect_to_list( 'status_updated' );
	}

	public static function handle_update_notes(): void {
		$id = self::require_id();
		check_admin_referer( 'moving_quote_update_notes_' . $id );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce above covers the request; `update_notes()` cleans the text, and every print escapes it.
		$value = $_POST['notes'] ?? null;
		( new LeadRepository() )->update_notes( $id, is_string( $value ) ? wp_unslash( $value ) : '' );

		self::redirect_to_list( 'notes_saved' );
	}

	public static function handle_retry(): void {
		$id = self::require_id();
		check_admin_referer( 'moving_quote_retry_delivery_' . $id );

		( new LeadRepository() )->requeue( $id, time() );

		self::redirect_to_list( 'retry_queued' );
	}

	/** `manage_options` is checked inside `require_id()`, then this row's own nonce. */
	public static function handle_delete(): void {
		$id = self::require_id();
		check_admin_referer( 'moving_quote_delete_lead_' . $id );

		( new LeadRepository() )->delete( $id );

		self::redirect_to_list( 'lead_deleted' );
	}

	/** Streams every matching lead as CSV through `CsvExporter`. */
	public static function handle_export(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'moving-quote' ), 403 );
		}
		check_admin_referer( 'moving_quote_export_csv' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce above already covers this whole request.
		$raw    = self::string_field( $_GET, 'status' );
		$status = self::parse_status( $raw );
		$tz     = new \DateTimeZone( \Chivabox\MovingQuote\Plugin::TIMEZONE );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="moving-leads-' . ( new \DateTimeImmutable( 'now', $tz ) )->format( 'Y-m-d' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}

		CsvExporter::stream( $out, new LeadRepository(), $status, $tz );

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming to php://output, not a filesystem path; WP_Filesystem has no equivalent.
		exit;
	}

	/** Dies with 403 for a disallowed user, or 400 for a missing or non-numeric id. */
	private static function require_id(): int {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'moving-quote' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- the id is read before the nonce check only to build that check's own per-row action name; the nonce itself is verified right after this returns.
		$value = $_REQUEST['id'] ?? null;
		$id    = is_string( $value ) || is_int( $value ) ? absint( $value ) : 0;
		if ( $id <= 0 ) {
			wp_die( esc_html__( 'Missing or invalid lead id.', 'moving-quote' ), 400 );
		}

		return $id;
	}

	private static function parse_status( string $raw ): ?LeadStatus {
		try {
			return '' === $raw ? null : LeadStatus::from( $raw );
		} catch ( \ValueError ) {
			return null;
		}
	}

	/**
	 * Anything but a plain string reads as `''`.
	 *
	 * @param array<string, mixed> $source
	 */
	private static function string_field( array $source, string $key ): string {
		$value = $source[ $key ] ?? null;
		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}

	private static function redirect_to_list( string $notice ): void {
		wp_safe_redirect( add_query_arg( self::NOTICE_ARG, $notice, admin_url( 'admin.php?page=' . Menu::SLUG ) ) );
		exit;
	}
}
