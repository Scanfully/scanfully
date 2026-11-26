<?php
/**
 * The Manage maintenance mode class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Manage;

/**
 * WordPress's maintenance mode while a job replaces the files of a plugin or
 * theme the site loads, as WordPress does in its own bulk updates
 * (Plugin_Upgrader::bulk_upgrade(), Theme_Upgrader::bulk_upgrade()): every
 * request that starts while the folder is replaced gets WordPress's "Briefly
 * unavailable for scheduled maintenance" page (503) instead of loading a
 * half-replaced folder, background tasks such as WP-Cron included.
 *
 * Only when the software is loaded, by WordPress's own rules: a plugin that
 * is active (on the site or network-wide), a theme that is the site's theme
 * or its parent, and on a multisite network always, as WordPress cannot see
 * cheaply which sites use it. The job turns it on as late as it can, after
 * the download, the unpack and every check of the package, right before
 * WordPress moves the installed folder away, and off as soon as the new files
 * are in place and the site runs as before: outside of WP-Cron WordPress
 * switches an active plugin off for the replace, and then it stays on until
 * the job switched the plugin on again. It is always off before the site
 * check after the change, which needs the real home page. After a failed
 * replace it stays on until the job is done with the files: a rollback puts
 * the version before back first. The job's heartbeats wait while it is on
 * (JobRun::hold_beats()), so no API call adds to the seconds it is up.
 *
 * WordPress's upgraders turn maintenance mode on themselves in a few cases
 * (an active plugin updated from WP-Cron, the site's own theme): this class
 * takes that over, as WordPress's bulk updates do, so one owner switches it.
 * A maintenance file that was there before the job started is someone
 * else's, and the job leaves it as it is.
 *
 * A request that starts while maintenance mode is on stops at WordPress's
 * maintenance check (wp_maintenance() in wp-settings.php), before it loads
 * any plugin. A request already past that check when the page goes up runs
 * on, and a WP-Cron run that started just before loads every plugin and
 * then runs their events, so it can load a class of the software from the
 * folder WordPress moves away. So right after it turns maintenance mode on,
 * for the upgrader's replace and for a replace outside of it (during()),
 * the job waits for a WP-Cron run in progress to end, at most CRON_WAIT
 * seconds, and then replaces the files whether it ended or not. A run is in
 * progress while WordPress's cron lock, read fresh, is set, is younger than
 * WP_CRON_LOCK_TIMEOUT (after that WordPress starts another run over it)
 * and is not the job's own: a job that runs inside WP-Cron holds the lock
 * itself. On a multisite network the lock is the one of the site the job
 * runs on: each site of a network has its own WP-Cron, and the runs of the
 * other sites are not waited for. The log says how long the job waited,
 * when it did. A request in progress that is not a WP-Cron run (a
 * visitor's page, an admin screen) is not waited for: WordPress keeps no
 * sign of one to wait for, and its own updates leave such a request the
 * same way. The poke that starts a job starts no WP-Cron run of its own
 * (Controller::no_cron_in_poke()).
 *
 * WordPress ignores a maintenance file older than 10 minutes
 * (wp_is_maintenance_mode()), so even a PHP process killed before it could
 * remove the file keeps the site down no longer than that; JobRun removes the
 * file the job left on every way out it sees, a PHP fatal included.
 */
final class Maintenance {

	/**
	 * The most seconds the job waits, with the maintenance page up, for a
	 * WP-Cron run in progress to end before it replaces the files. Far
	 * inside the job's lease: the heartbeats it holds meanwhile go once the
	 * page is down again.
	 */
	public const CRON_WAIT = 10;

	/**
	 * Seconds between two reads of WordPress's cron lock while the job
	 * waits.
	 */
	private const CRON_POLL = 0.2;

	/**
	 * For tests: answers the time in seconds, as microtime( true ).
	 *
	 * @var callable|null
	 */
	public static $clock = null;

	/**
	 * For tests: waits the seconds it is given, as usleep() does in
	 * microseconds.
	 *
	 * @var callable|null
	 */
	public static $sleeper = null;

	/**
	 * For tests: answers WordPress's cron lock, as cron_lock() reads it.
	 *
	 * @var callable|null
	 */
	public static $cron_lock = null;

	/**
	 * The run.
	 *
	 * @var JobRun
	 */
	private JobRun $run;

	/**
	 * Whether the site loads the software, so a replace needs the
	 * maintenance page.
	 *
	 * @var bool
	 */
	private bool $loaded;

	/**
	 * Answers whether the site runs as before the replace once the new files
	 * are in place: false while a plugin WordPress switched off for it is off.
	 *
	 * @var callable
	 */
	private $ready;

	/**
	 * The upgrader that replaces the files.
	 *
	 * @var object|null
	 */
	private ?object $upgrader = null;

	/**
	 * When the job turned maintenance mode on, or null while it is off.
	 *
	 * @var float|null
	 */
	private ?float $since = null;

	/**
	 * What happened while maintenance mode was on, for the log.
	 *
	 * @var string
	 */
	private string $while = '';

	/**
	 * Constructor.
	 *
	 * @param JobRun   $run    The run.
	 * @param bool     $loaded Whether the site loads the software.
	 * @param callable $ready  Answers whether the site runs as before once the new files are in place.
	 */
	private function __construct( JobRun $run, bool $loaded, callable $ready ) {
		$this->run    = $run;
		$this->loaded = $loaded;
		$this->ready  = $ready;
	}

	/**
	 * The maintenance mode of a replace of a plugin: needed when it is
	 * active, on the site or network-wide, and on a multisite network.
	 * Decided before the upgrader runs: outside of WP-Cron WordPress switches
	 * an active plugin off right before the replace, and the job switches it
	 * on again after it (Action::restore_plugin()); until then the site is
	 * not as before.
	 *
	 * @param string $file The plugin file, relative to the plugins folder.
	 * @param JobRun $run  The run.
	 *
	 * @return self
	 */
	public static function plugin( string $file, JobRun $run ): self {
		$active = is_plugin_active( $file );

		return new self(
			$run,
			$active || is_multisite(),
			static function () use ( $file, $active ): bool {
				return ! $active || is_plugin_active( $file );
			}
		);
	}

	/**
	 * The maintenance mode of a replace of a theme: needed when it is the
	 * site's theme or its parent, and on a multisite network.
	 *
	 * @param string $stylesheet The theme's stylesheet.
	 * @param JobRun $run        The run.
	 *
	 * @return self
	 */
	public static function theme( string $stylesheet, JobRun $run ): self {
		return new self( $run, is_multisite() || get_stylesheet() === $stylesheet || get_template() === $stylesheet, static fn(): bool => true );
	}

	/**
	 * Watch the upgrader that replaces the files: maintenance mode goes on
	 * right before WordPress moves the installed folder away, and off once
	 * the new files are in place.
	 *
	 * @param object $upgrader The upgrader.
	 *
	 * @return void
	 */
	public function watch( object $upgrader ): void {
		$this->upgrader = $upgrader;
		if ( property_exists( $upgrader, 'bulk' ) ) {
			// WordPress's upgraders then leave maintenance mode to the
			// caller, as in their bulk updates.
			$upgrader->bulk = true;
		}
		add_filter( 'upgrader_pre_install', [ $this, 'installing' ], PHP_INT_MAX );
		add_filter( 'upgrader_post_install', [ $this, 'installed' ], PHP_INT_MAX );
	}

	/**
	 * Hooked to upgrader_pre_install: WordPress downloaded and unpacked the
	 * package and starts to install it. The switch goes on the package's
	 * folder selection now, so it runs after every check of the package
	 * (WordPress's, the upgrader's own and any plugin's) and right before
	 * WordPress moves the installed folder away.
	 *
	 * @param mixed $response True, or an error that stops the install.
	 *
	 * @return mixed
	 */
	public function installing( $response ) {
		if ( ! is_wp_error( $response ) ) {
			add_filter( 'upgrader_source_selection', [ $this, 'replacing' ], PHP_INT_MAX );
		}

		return $response;
	}

	/**
	 * Hooked to upgrader_source_selection, last: the package passed every
	 * check, and WordPress moves the installed folder away next.
	 *
	 * @param mixed $source The package's folder, or an error that stops the install.
	 *
	 * @return mixed
	 */
	public function replacing( $source ) {
		if ( ! is_wp_error( $source ) ) {
			$this->on( 'the files were replaced' );
		}

		return $source;
	}

	/**
	 * Hooked to upgrader_post_install, last: the new files are in place, so
	 * maintenance mode goes off when the site runs as before. While a plugin
	 * WordPress switched off for the replace is off, and after an error, the
	 * job turns it off itself (end()), once it switched the plugin on again
	 * or is done with the files.
	 *
	 * @param mixed $response True, or an error.
	 *
	 * @return mixed
	 */
	public function installed( $response ) {
		if ( ! is_wp_error( $response ) && call_user_func( $this->ready ) ) {
			$this->off();
		}

		return $response;
	}

	/**
	 * Run a replace outside of the upgrader (putting the version before back
	 * after the site check found a PHP error) with maintenance mode on.
	 *
	 * @param callable $replace The replace.
	 * @param string   $what    What happens, for the log: the version before was put back.
	 *
	 * @return mixed What the replace returns.
	 */
	public function during( callable $replace, string $what ) {
		$this->on( $what );
		try {
			return $replace();
		} finally {
			$this->off();
		}
	}

	/**
	 * The replace is over: stop watching the upgrader, and turn maintenance
	 * mode off when it is still on. Safe to call more than once.
	 *
	 * @return void
	 */
	public function end(): void {
		remove_filter( 'upgrader_pre_install', [ $this, 'installing' ], PHP_INT_MAX );
		remove_filter( 'upgrader_source_selection', [ $this, 'replacing' ], PHP_INT_MAX );
		remove_filter( 'upgrader_post_install', [ $this, 'installed' ], PHP_INT_MAX );
		$this->off();
	}

	/**
	 * Turn maintenance mode on with WordPress's own switch, when the site
	 * loads the software and no maintenance file is there.
	 *
	 * @param string $what What happens while it is on, for the log.
	 *
	 * @return void
	 */
	private function on( string $what ): void {
		if ( ! $this->loaded || null !== $this->since || null === $this->upgrader || ! method_exists( $this->upgrader, 'maintenance_mode' ) ) {
			return;
		}
		$file = $this->run->maintenance_file();
		if ( '' === $file || $this->run->maintenance_before() ) {
			return;
		}
		clearstatcache( true, $file );
		if ( file_exists( $file ) ) {
			// Someone else's maintenance file: left as it is.
			return;
		}
		$this->run->hold_beats( true );
		$this->upgrader->maintenance_mode( true );
		$this->since = $this->now();
		$this->while = $what;
		$this->wait_for_cron();
	}

	/**
	 * Wait for a WP-Cron run in progress to end, with the maintenance page
	 * up so no new one starts, at most CRON_WAIT seconds, and say in the log
	 * how long, when the job waited. The number of reads is capped too, so a
	 * clock that jumps back cannot stretch the wait.
	 *
	 * @return void
	 */
	private function wait_for_cron(): void {
		$start = $this->now();
		$until = $start + self::CRON_WAIT;
		$reads = (int) ceil( self::CRON_WAIT / self::CRON_POLL );
		$now   = $start;
		$polls = 0;
		while ( self::cron_running( $now ) ) {
			if ( $now >= $until || $polls >= $reads ) {
				$this->run->log( sprintf( 'Scanfully waited %s, the longest it waits, with the maintenance page up for a WP-Cron run in progress to end, and went on with the run still in progress.', self::duration( $now - $start ) ) );
				return;
			}
			$this->sleep( min( self::CRON_POLL, $until - $now ) );
			$now = $this->now();
			++$polls;
		}
		if ( $polls > 0 ) {
			$this->run->log( sprintf( 'Scanfully waited %s with the maintenance page up for a WP-Cron run in progress to end.', self::duration( $now - $start ) ) );
		}
	}

	/**
	 * Whether a WP-Cron run is in progress that is not the job's own, by
	 * WordPress's cron lock: set, not more than 10 minutes ahead (a lock
	 * spawn_cron() ignores), and younger than WP_CRON_LOCK_TIMEOUT.
	 *
	 * @param float $now The time now, in seconds.
	 *
	 * @return bool
	 */
	private static function cron_running( float $now ): bool {
		$lock = self::cron_lock();
		$at   = (float) $lock;
		if ( $at <= 0 || $at > $now + 10 * MINUTE_IN_SECONDS ) {
			return false;
		}
		$timeout = defined( 'WP_CRON_LOCK_TIMEOUT' ) ? (float) WP_CRON_LOCK_TIMEOUT : (float) MINUTE_IN_SECONDS;
		if ( $at + $timeout <= $now ) {
			return false;
		}

		return ! self::own_cron_lock( $lock );
	}

	/**
	 * Whether the cron lock is the job's own: the job runs inside WP-Cron
	 * (Action Scheduler's WP-Cron queue runner), whose key wp-cron.php keeps
	 * in the global $doing_wp_cron. With ALTERNATE_WP_CRON, wp-cron.php runs
	 * inside spawn_cron(), in the request that set the lock, and its key is
	 * not global: a lock is then taken as the job's own, as WordPress starts
	 * no other run while it is younger than WP_CRON_LOCK_TIMEOUT. WP-CLI's
	 * cron event run counts as WP-Cron without a lock of its own.
	 *
	 * @param string $lock The cron lock.
	 *
	 * @return bool
	 */
	private static function own_cron_lock( string $lock ): bool {
		if ( ! wp_doing_cron() ) {
			return false;
		}
		$key = $GLOBALS['doing_wp_cron'] ?? null;
		if ( is_string( $key ) && '' !== $key ) {
			return $key === $lock;
		}

		return defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON && ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * WordPress's cron lock as another process may have set it a moment
	 * ago, read as wp-cron.php does (_get_cron_lock(), which only it loads):
	 * from an external object cache past this request's copy, else from the
	 * database. Never get_transient(), which may answer from the options
	 * WordPress loaded as the request started. Empty when there is none.
	 *
	 * @return string
	 */
	private static function cron_lock(): string {
		if ( null !== self::$cron_lock ) {
			$value = call_user_func( self::$cron_lock );
		} elseif ( wp_using_ext_object_cache() ) {
			$value = wp_cache_get( 'doing_cron', 'transient', true );
		} else {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read past the options cache: another process sets the lock.
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", '_transient_doing_cron' ) );
		}

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Wait a number of seconds.
	 *
	 * @param float $seconds The seconds.
	 *
	 * @return void
	 */
	private function sleep( float $seconds ): void {
		if ( null !== self::$sleeper ) {
			call_user_func( self::$sleeper, $seconds );
			return;
		}
		usleep( (int) round( $seconds * 1000000 ) );
	}

	/**
	 * Turn maintenance mode off with WordPress's own switch, when the job
	 * turned it on, and say for how long the site showed the maintenance
	 * page.
	 *
	 * @return void
	 */
	private function off(): void {
		if ( null === $this->since || null === $this->upgrader || ! method_exists( $this->upgrader, 'maintenance_mode' ) ) {
			return;
		}
		$this->upgrader->maintenance_mode( false );
		$seconds     = $this->now() - $this->since;
		$this->since = null;
		$this->run->log( sprintf( 'The site showed WordPress\'s maintenance page for %1$s while %2$s.', self::duration( $seconds ), $this->while ) );
		$this->run->hold_beats( false );
	}

	/**
	 * The time now, in seconds.
	 *
	 * @return float
	 */
	private function now(): float {
		return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}

	/**
	 * A duration in words: less than a second, 1 second, 4 seconds.
	 *
	 * @param float $seconds The duration.
	 *
	 * @return string
	 */
	private static function duration( float $seconds ): string {
		if ( $seconds < 1 ) {
			return 'less than a second';
		}
		$whole = (int) round( $seconds );

		return 1 === $whole ? '1 second' : sprintf( '%d seconds', $whole );
	}
}
