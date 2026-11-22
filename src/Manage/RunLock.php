<?php
/**
 * The Manage run lock class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Manage;

/**
 * One Scanfully Manage job at a time on the site. The lock is one row in the
 * options table (never autoloaded) that names the job holding it, the PHP
 * process that took it and until when, written straight to the database as
 * the ledger's rows: taken with an INSERT IGNORE that only one process wins,
 * taken over only from the expired row it read, extended on every heartbeat
 * and released on every way out of a run, a PHP fatal included. A job that
 * finds the lock held does not start and stays for the next pull.
 *
 * Only the process that took the lock extends or releases it, so a second
 * run of the same job (two Action Scheduler runners picking up one action)
 * never takes over or releases the lock of the run that started.
 */
final class RunLock {

	/**
	 * The option name of the lock.
	 */
	public const OPTION = 'scanfully_manage_lock';

	/**
	 * This PHP process's mark in the lock: random, made once per process.
	 * Tests set it to act as another process.
	 *
	 * @var string|null
	 */
	public static $process = null;

	/**
	 * Take the lock for a job until a time: true when the job holds it now,
	 * because it was free, had expired or this process took it for the job
	 * already. Another process never takes a lock that has not expired, for
	 * the same job neither.
	 *
	 * @param string $owner The job id.
	 * @param int    $until Until when.
	 * @param int    $now   The time.
	 *
	 * @return bool
	 */
	public static function take( string $owner, int $until, int $now ): bool {
		global $wpdb;

		$value = self::encode( $owner, $until );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An atomic claim must bypass the options cache.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )",
				self::OPTION,
				$value
			)
		);
		if ( 1 === (int) $inserted ) {
			return true;
		}
		$held = self::read();
		if ( null === $held ) {
			return false;
		}
		if ( ! self::mine( $held, $owner ) && $held['until'] >= $now ) {
			return false;
		}

		return self::swap( $held['raw'], $value );
	}

	/**
	 * Extend the lock of a job that holds it, from the process that took it.
	 *
	 * @param string $owner The job id.
	 * @param int    $until The new end.
	 *
	 * @return bool Whether the job still holds the lock.
	 */
	public static function extend( string $owner, int $until ): bool {
		$held = self::read();
		if ( null === $held || ! self::mine( $held, $owner ) ) {
			return false;
		}

		return self::swap( $held['raw'], self::encode( $owner, $until ) );
	}

	/**
	 * Release the lock, when the job holds it and this process took it.
	 *
	 * @param string $owner The job id.
	 *
	 * @return void
	 */
	public static function release( string $owner ): void {
		$held = self::read();
		if ( null === $held || ! self::mine( $held, $owner ) ) {
			return;
		}
		self::remove( $held['raw'] );
	}

	/**
	 * Release the lock of a job whose time has passed, whichever process
	 * took it: for a run that stopped without a sign of life. A lock that
	 * still runs stays.
	 *
	 * @param string $owner The job id.
	 * @param int    $now   The time.
	 *
	 * @return void
	 */
	public static function release_expired( string $owner, int $now ): void {
		$held = self::read();
		if ( null === $held || $held['owner'] !== $owner || $held['until'] >= $now ) {
			return;
		}
		self::remove( $held['raw'] );
	}

	/**
	 * The job holding the lock at a time, or null when it is free.
	 *
	 * @param int $now The time.
	 *
	 * @return string|null
	 */
	public static function holder( int $now ): ?string {
		$held = self::read();

		return null !== $held && $held['until'] >= $now ? $held['owner'] : null;
	}

	/**
	 * Whether the lock read is the job's and this process took it.
	 *
	 * @param array{owner: string, process: string} $held  The lock as read.
	 * @param string                                $owner The job id.
	 *
	 * @return bool
	 */
	private static function mine( array $held, string $owner ): bool {
		return $held['owner'] === $owner && hash_equals( self::process(), $held['process'] );
	}

	/**
	 * This process's mark, made the first time it is needed.
	 *
	 * @return string
	 */
	private static function process(): string {
		if ( null === self::$process || '' === self::$process ) {
			try {
				self::$process = bin2hex( random_bytes( 16 ) );
			} catch ( \Exception $e ) {
				self::$process = uniqid( '', true ) . '-' . getmypid();
			}
		}

		return self::$process;
	}

	/**
	 * The lock as stored, or null when there is none. A lock written before
	 * locks named their process has an empty one, which no process holds.
	 *
	 * @return array{owner: string, process: string, until: int, raw: string}|null
	 */
	private static function read(): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read past the options cache, as the claim writes past it.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$lock = json_decode( $raw, true );

		return [
			'owner'   => is_array( $lock ) && isset( $lock['owner'] ) && is_string( $lock['owner'] ) ? $lock['owner'] : '',
			'process' => is_array( $lock ) && isset( $lock['process'] ) && is_string( $lock['process'] ) ? $lock['process'] : '',
			'until'   => is_array( $lock ) ? (int) ( $lock['until'] ?? 0 ) : 0,
			'raw'     => $raw,
		];
	}

	/**
	 * Remove the lock row read, past the options cache: only when it still
	 * holds what was read.
	 *
	 * @param string $raw The value read.
	 *
	 * @return void
	 */
	private static function remove( string $raw ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Remove only the row read, past the options cache.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				self::OPTION,
				$raw
			)
		);
	}

	/**
	 * Replace the lock row read with a new value: true for the one process
	 * whose change went through.
	 *
	 * @param string $from The value read.
	 * @param string $to   The new value.
	 *
	 * @return bool
	 */
	private static function swap( string $from, string $to ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A compare-and-swap must bypass the options cache.
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$to,
				self::OPTION,
				$from
			)
		);

		if ( 1 === (int) $changed ) {
			return true;
		}
		// MySQL counts an UPDATE that writes the same value as no change.
		$now = self::read();

		return $from === $to && null !== $now && $now['raw'] === $to;
	}

	/**
	 * The lock as stored, with this process's mark.
	 *
	 * @param string $owner The job id.
	 * @param int    $until Until when.
	 *
	 * @return string
	 */
	private static function encode( string $owner, int $until ): string {
		return (string) wp_json_encode(
			[
				'owner'   => $owner,
				'process' => self::process(),
				'until'   => $until,
			]
		);
	}
}
