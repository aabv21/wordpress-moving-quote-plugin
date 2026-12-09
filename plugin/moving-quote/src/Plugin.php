<?php
declare(strict_types=1);

namespace Chivabox\MovingQuote;

use Chivabox\MovingQuote\Admin\{LeadsPage, Menu, PersonalData, SettingsPage, StuckDeliveryNotice, TestLeadAction};
use Chivabox\MovingQuote\Delivery\Outbox;
use Chivabox\MovingQuote\Frontend\{ContactShortcode, ReferenceShortcode, RoutesShortcode, SeoHead, Shortcode, StartShortcode, StatusShortcode, ThanksShortcode};
use Chivabox\MovingQuote\Install\Installer;
use Chivabox\MovingQuote\Rest\{EstimateController, LeadController};

final class Plugin {
	public const VERSION = '1.4.0';

	/** The business's time zone: lead dates, the Leads table, exports and the form's minimum date read in it. */
	public const TIMEZONE = 'America/Bogota';

	public static function boot( string $plugin_file ): void {
		add_action(
			'init',
			static function () use ( $plugin_file ): void {
				// Not a hardcoded 'moving-quote': a renamed folder would lose its translations.
				load_plugin_textdomain( 'moving-quote', false, dirname( plugin_basename( $plugin_file ) ) . '/languages' );
			}
		);

		register_activation_hook( $plugin_file, [ Installer::class, 'activate' ] );
		register_deactivation_hook( $plugin_file, [ Installer::class, 'deactivate' ] );
		add_filter( 'cron_schedules', [ Installer::class, 'add_schedule' ] ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- the interval is a fixed 60 seconds, defined in Installer::add_schedule().
		add_action( 'plugins_loaded', [ Installer::class, 'maybe_upgrade' ] );
		add_action( Installer::CRON_HOOK, [ Outbox::class, 'process_due' ] ); // @phpstan-ignore return.void (process_due() has a meaningful return for its direct callers, not just this hook)

		add_action( 'admin_menu', [ Menu::class, 'register' ] );
		SettingsPage::register();
		LeadsPage::register_hooks();
		TestLeadAction::register();
		StuckDeliveryNotice::register();
		PersonalData::register();
		Shortcode::register();
		ReferenceShortcode::register();
		ContactShortcode::register();
		StartShortcode::register();
		RoutesShortcode::register();
		ThanksShortcode::register();
		StatusShortcode::register();
		SeoHead::register();

		add_action(
			'rest_api_init',
			static function (): void {
				EstimateController::register();
				LeadController::register();
			}
		);
	}
}
