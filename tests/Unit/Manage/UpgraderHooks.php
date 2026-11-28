<?php
/**
 * WordPress's upgrader filters and maintenance switch for the fake
 * upgraders of the Manage tests.
 *
 * @package Scanfully\Tests\Unit\Manage
 */

namespace Scanfully\Tests\Unit\Manage;

use Brain\Monkey\Filters;

/**
 * Keeps the callbacks the code under test adds to WordPress's upgrader
 * filters, so a fake upgrader fires them where WordPress's upgrader would,
 * and writes the maintenance file as WordPress's maintenance_mode() does.
 */
trait UpgraderHooks {

	/**
	 * The callbacks added to the upgrader filters, by filter.
	 *
	 * @var array<string, array<int, callable>>
	 */
	private array $upgrader_hooks = [];

	/**
	 * The calls of maintenance_mode(), in turn.
	 *
	 * @var bool[]
	 */
	public array $maintenance_calls = [];

	/**
	 * Whether the maintenance file was there at each moment WordPress moved
	 * the installed folder away.
	 *
	 * @var bool[]
	 */
	public array $maintenance_at_replace = [];

	/**
	 * The maintenance file of the test's runs.
	 *
	 * @return string
	 */
	abstract public function maintenance_file(): string;

	/**
	 * Keep the callbacks added to the upgrader filters from now on, and
	 * forget those removed. Brain Monkey tells an object's callbacks apart
	 * by class and method only; WordPress, and these, by the object too.
	 *
	 * @return void
	 */
	private function keep_upgrader_hooks(): void {
		foreach ( [ 'upgrader_pre_install', 'upgrader_source_selection', 'upgrader_post_install' ] as $hook ) {
			Filters\expectAdded( $hook )->zeroOrMoreTimes()->whenHappen(
				function ( $callback ) use ( $hook ): void {
					if ( ! in_array( $callback, $this->upgrader_hooks[ $hook ] ?? [], true ) ) {
						$this->upgrader_hooks[ $hook ][] = $callback;
					}
				}
			);
			Filters\expectRemoved( $hook )->zeroOrMoreTimes()->whenHappen(
				function ( $callback ) use ( $hook ): void {
					$this->upgrader_hooks[ $hook ] = array_values(
						array_filter(
							$this->upgrader_hooks[ $hook ] ?? [],
							static fn( $kept ): bool => $kept !== $callback
						)
					);
				}
			);
		}
	}

	/**
	 * Apply a filter as WordPress would: the callbacks still added, in turn.
	 *
	 * @param string $hook  The filter.
	 * @param mixed  $value The value.
	 *
	 * @return mixed
	 */
	public function fire_upgrader_hook( string $hook, $value ) {
		foreach ( $this->upgrader_hooks[ $hook ] ?? [] as $callback ) {
			$value = $callback( $value );
		}

		return $value;
	}

	/**
	 * What WordPress's install_package() does right before it moves the
	 * installed folder away: start the install, select the package's folder
	 * (the package passed its checks), and note whether the site is in
	 * maintenance mode at that moment.
	 *
	 * @return void
	 */
	public function upgrader_moves_folder(): void {
		$this->fire_upgrader_hook( 'upgrader_pre_install', true );
		$this->fire_upgrader_hook( 'upgrader_source_selection', '/upgrade/package/' );
		clearstatcache();
		$this->maintenance_at_replace[] = is_file( $this->maintenance_file() );
	}

	/**
	 * What WordPress's install_package() does once the new files are in
	 * place.
	 *
	 * @return void
	 */
	public function upgrader_files_in_place(): void {
		$this->fire_upgrader_hook( 'upgrader_post_install', true );
	}

	/**
	 * WordPress's maintenance switch (WP_Upgrader::maintenance_mode()), on
	 * the test's maintenance file.
	 *
	 * @param bool $enable Whether to turn it on.
	 *
	 * @return void
	 */
	public function maintenance_mode( bool $enable ): void {
		$this->maintenance_calls[] = $enable;
		$file                      = $this->maintenance_file();
		if ( $enable ) {
			file_put_contents( $file, '<?php $upgrading = ' . time() . '; ?>' );
		} elseif ( is_file( $file ) ) {
			unlink( $file );
		}
	}

	/**
	 * Whether the maintenance file is there now.
	 *
	 * @return bool
	 */
	public function in_maintenance(): bool {
		clearstatcache();

		return is_file( $this->maintenance_file() );
	}
}
