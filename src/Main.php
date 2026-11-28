<?php
/**
 * The main class file.
 *
 * @package Scanfully
 */

namespace Scanfully;

/**
 * The main class, this is where it all starts.
 */
class Main {

	/**
	 * The singleton instance.
	 *
	 * @var ?Main
	 */
	private static ?Main $instance = null;

	/**
	 * Singleton getter
	 *
	 * @return Main|null
	 */
	public static function get(): ?Main {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	const API_URL = 'https://api.scanfully.com/v1';
	const DASHBOARD_URL = 'https://app.scanfully.com';
	const CONNECT_URL = 'https://app.scanfully.com/connect';

	/**
	 * Get the Scanfully API URL.
	 *
	 * @return string
	 */
	public static function get_api_url(): string {
		return apply_filters( 'scanfully_api_url', self::API_URL );
	}

	/**
	 * Whether a plugin basename (as passed by WordPress plugin hooks) is
	 * Scanfully itself.
	 *
	 * @param string $plugin Plugin basename, e.g. `scanfully/scanfully.php`.
	 *
	 * @return bool
	 */
	public static function is_own_plugin( string $plugin ): bool {
		return defined( 'SCANFULLY_PLUGIN_FILE' ) && plugin_basename( SCANFULLY_PLUGIN_FILE ) === $plugin;
	}

	/**
	 * Whether requests to the Scanfully API verify the TLS certificate.
	 *
	 * Always on by default. Local development against an API with a
	 * self-signed certificate can turn it off with the `scanfully_sslverify`
	 * filter; never do that in production.
	 *
	 * @return bool
	 */
	public static function get_sslverify(): bool {
		return (bool) apply_filters( 'scanfully_sslverify', true );
	}

	/**
	 * Get the Scanfully dashboard URL.
	 *
	 * @return string
	 */
	public static function get_dashboard_url(): string {
		return apply_filters( 'scanfully_dashboard_url', self::DASHBOARD_URL );
	}

	/**
	 * Get the Scanfully connect page URL.
	 *
	 * @return string
	 */
	public static function get_connect_url(): string {
		return apply_filters( 'scanfully_connect_url', self::CONNECT_URL );
	}

	/**
	 * Get the address of Scanfully's OAuth server: the origin of the API URL,
	 * such as https://api.scanfully.com.
	 *
	 * @return string
	 */
	public static function get_oauth_url(): string {
		$parts  = wp_parse_url( self::get_api_url() );
		$origin = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

		return apply_filters( 'scanfully_oauth_url', $origin );
	}

	/**
	 * Get the resource the plugin's tokens are for on the OAuth server.
	 *
	 * @return string
	 */
	public static function get_site_resource(): string {
		return self::get_oauth_url() . '/v1/sites';
	}

	/**
	 * Set up the plugin.
	 *
	 * @return void
	 */
	public function setup(): void {
		/** Record the memory limit before anything raises it. */
		Health\Controller::record_boot_memory_limit();

		/** Stop autoloading tokens stored by earlier versions (runs once). */
		Options\Controller::maybe_stop_autoloading_tokens();

		/**
		 * Where the connection lives for this request: the network's options
		 * on the main site of a network connected as a whole, else the site's
		 * own; again whenever WordPress switches to another site.
		 */
		Options\Controller::detect_scope();
		add_action( 'switch_blog', [ Options\Controller::class, 'detect_scope' ] );
		add_action( 'shutdown', [ Options\Controller::class, 'end_forced_scope' ], PHP_INT_MIN );
		// A queue runner may run long: every job sees the connection as it is now.
		add_action( 'action_scheduler_before_execute', [ Options\Controller::class, 'refresh_scope' ], 0 );

		/** Register all events */
		$this->register_events();

		/** Register cron */
		Cron\Controller::setup();

		/** A new site data report when a site of a connected network changes. */
		Health\Subsites::setup();

		/** Whether the plugins' files differ from wordpress.org's copy, checked in the background. */
		Health\PluginChecksums::setup();

		/** The subsites a connected network monitors: where their data goes, and their reports. */
		Connect\Children::setup();
		Health\SubsiteReport::setup();

		/** Register PHP error monitoring (the handlers start in the main plugin file or the must-use plugin) */
		Errors\Controller::setup();

		/** Register connect */
		Connect\Controller::setup();
		Connect\Page::register();
		Connect\Network::setup();
		Connect\AdminNotice::setup();

		/** Register Page Edit */
		PageEdit\Controller::setup();

		/** Register WooCheckout (probe scanning) when WooCommerce is present. */
		if ( WooCheckout\Controller::is_woocommerce_supported() ) {
			WooCheckout\Controller::setup();
			WooCheckout\ProbeGateway::setup();
			// Loading BlocksIntegration requires WooCommerce Blocks' base class;
			// without it the class declaration itself is a fatal error.
			if ( class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
				WooCheckout\BlocksIntegration::setup();
			}
			WooCheckout\StubPSP::setup();
			WooCheckout\ProbePing::setup();
			WooCheckout\ProductSearch::setup();
			WooCheckout\LoginBridge::setup();
			WooCheckout\AdminFilter::setup();
		}

		/** Register on-demand sync endpoint */
		Sync\Controller::setup();

		// Scanfully Manage: the poke route, the clock and the jobs.
		Manage\Controller::setup();
		Connect\Scopes::setup();
		Connect\Address::setup();
		// The software lock set in the Scanfully dashboard.
		Manage\SoftwareLock::setup();

		// One-click WP admin access: the sign-in links from Scanfully.
		Login\Controller::setup();
	}

	/**
	 * Register all events.
	 *
	 * @return void
	 */
	private function register_events(): void {
		Events\Controller::register_send_callback();
		Events\Controller::register( new Events\ActivatedPlugin() ); // when a plugin is activated.
		Events\Controller::register( new Events\DeactivatedPlugin() ); // when a plugin is deactivated.
		Events\Controller::register( new Events\PluginUpdate() ); // when a plugin is updated.
		Events\Controller::register( new Events\ThemeUpdate() ); // when a plugin is updated.
		Events\Controller::register( new Events\PluginUpdateFailed() ); // when a plugin update fails.
		Events\Controller::register( new Events\ThemeUpdateFailed() ); // when a theme update fails.
		Events\Controller::register( new Events\PluginInstalled() ); // when a plugin is installed.
		Events\Controller::register( new Events\PluginDeleted() ); // when a plugin is deleted.
		Events\Controller::register( new Events\ThemeInstalled() ); // when a theme is installed.
		Events\Controller::register( new Events\ThemeDeleted() ); // when a theme is deleted.
		Events\Controller::register( new Events\ThemeSwitched() ); // when another theme is activated.
		Events\Controller::register( new Events\PluginFileEdited() ); // when a plugin file is changed in the plugin file editor.
		Events\Controller::register( new Events\ThemeFileEdited() ); // when a theme file is changed in the theme file editor.
		Events\FileEdits\Collector::setup();
		Events\Controller::register( new Events\PermalinksChanged() ); // when the permalink structure is changed.
		Events\Controller::register( new Events\PostSaved() ); // when a post is created or changed.
		Events\Controller::register( new Events\PostDeleted() ); // when a post is deleted permanently.
		Events\Controller::register( new Events\PostBulkAction() ); // when many posts get the same action in one request.
		Events\Controller::register( new Events\TermCreated() ); // when a category, tag or other term is created.
		Events\Controller::register( new Events\TermChanged() ); // when a term's name, slug, parent or description changes.
		Events\Controller::register( new Events\TermDeleted() ); // when a term is deleted.
		Events\Controller::register( new Events\TermBulkAction() ); // when many terms get the same action in one request.
		Events\TermChanges\Collector::setup();
		Events\Controller::register( new Events\MediaUploaded() ); // when a file is added to the media library.
		Events\Controller::register( new Events\MediaChanged() ); // when a file's details, file, image or post change.
		Events\Controller::register( new Events\MediaDeleted() ); // when a file is deleted permanently.
		Events\Controller::register( new Events\MediaBulkAction() ); // when many files get the same action within a minute.
		Events\MediaChanges\Collector::setup();
		Events\Controller::register( new Events\CoreUpdate() ); // when the core is updated.
		Events\Controller::register( new Events\CoreUpdateFailed() ); // when an automatic core update fails.
		Events\Controller::register( new Events\UserCreated() ); // when a user is created.
		Events\Controller::register( new Events\UserDeleted() ); // when a user is deleted.
		Events\Controller::register( new Events\UserRoleChanged() ); // when a user's role is changed.
		Events\Controller::register( new Events\UserLogin() ); // when a user with elevated rights logs in.
		Events\Controller::register( new Events\ScanfullyLogin() ); // when a Scanfully user signs in with one-click WP admin access.
		Events\FailedLogins\Counter::setup(); // counts failed logins per hour, sent by the hourly job.
		Events\Controller::register( new Events\AppPasswordCreated() ); // when an application password is created for a user with elevated rights.
		Events\Controller::register( new Events\AppPasswordRevoked() ); // when an application password of a user with elevated rights is revoked.
		Events\Controller::register( new Events\AppPasswordFirstUsed() ); // when an application password of a user with elevated rights is used for the first time.
		Events\Controller::register( new Events\PasswordChanged() ); // when the password of a user with elevated rights is changed.
		Events\Controller::register( new Events\EmailChanged() ); // when the email address of a user with elevated rights is changed.
		Events\Controller::register( new Events\SuperAdminGranted() ); // when a user is made super admin (multisite).
		Events\Controller::register( new Events\SuperAdminRevoked() ); // when a user is no longer super admin (multisite).
		Events\Controller::register( new Events\SiteOptionChanged() ); // when a setting of the settings screens is changed.
		Events\SettingsChanges\Collector::setup();
		Events\Controller::register( new Events\MenuCreated() ); // when a navigation menu is made.
		Events\Controller::register( new Events\MenuChanged() ); // when a navigation menu or its items change.
		Events\Controller::register( new Events\MenuDeleted() ); // when a navigation menu is deleted.
		Events\MenuChanges\Collector::setup();
		Events\Controller::register( new Events\WidgetsChanged() ); // when widgets are added, changed, moved or removed.
		Events\WidgetChanges\Collector::setup();
		Events\Controller::register( new Events\ThemeSettingsChanged() ); // when theme settings, the logo or Additional CSS change (the Customizer and other ways).
		Events\ThemeSettings\Collector::setup();
		Events\Controller::register( new Events\StylesChanged() ); // when the global styles of a block theme are saved in the Site Editor.
		Events\Controller::register( new Events\TemplateChanged() ); // when a template or template part is saved (also its first customization).
		Events\Controller::register( new Events\TemplateCreated() ); // when a custom template or template part is made.
		Events\Controller::register( new Events\TemplateReset() ); // when a template or template part is reset to the theme's version.
		Events\Controller::register( new Events\TemplateDeleted() ); // when a custom template or template part is deleted.
		Events\Controller::register( new Events\FontInstalled() ); // when a font, or variants of one, is installed in the Font Library.
		Events\Controller::register( new Events\FontDeleted() ); // when a font, or variants of one, is removed from the Font Library.
		Events\SiteEditor\Collector::setup();

		// custom events.
		Events\Controller::setup_custom_events();
	}
}
