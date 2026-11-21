<?php
/**
 * The login attempts class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Login;

/**
 * Counts the sign-in links opened on the site per minute, in two counters.
 *
 * The limit counts only valid sign-in links Scanfully signed for this site
 * at its address (the signature, iss, aud, the copy check, host, sub, the
 * times and the claims checked out): beyond it a link is refused before the
 * burn list is touched. Its count lives in a row of the options table per
 * minute, named PREFIX followed by the minute (minutes since 1970), and
 * grows by one atomic query per link, past the options cache, so links that
 * arrive at the same moment lose no count and no more than LIMIT of them a
 * minute get past it. The first link of a minute removes the rows of the
 * minutes before the last one.
 *
 * Links refused before that (plain HTTP, not a JWT, another key, a token
 * minted for another site or address, another purpose, or an old link
 * replayed after its minute) are counted apart, in a transient, and that
 * counter only limits how many of them are logged, so nothing sent to the
 * site, signed or not, can keep its real links out. The key set behind the
 * signature check is fetched at most once per few minutes, whatever is
 * sent.
 */
final class Attempts {

	/**
	 * The most sign-in links checked per minute.
	 */
	public const LIMIT = 10;

	/**
	 * Prefix of the rows counting the valid links of a minute.
	 */
	public const PREFIX = 'scanfully_login_attempts_';

	/**
	 * The transient counting the links refused before the rate limit, for
	 * the log's limit.
	 */
	public const UNSIGNED_TRANSIENT = 'scanfully_login_unsigned';

	/**
	 * Count a valid sign-in link against the limit.
	 *
	 * @param int $now The time.
	 *
	 * @return int The link's number in this minute: above LIMIT it is
	 *             refused, and LIMIT + 1 is the first refused one (the count
	 *             is stored up to there, so a burst writes nothing more and
	 *             every later one reads LIMIT + 2). Under links that arrive
	 *             at the same moment a link may read a higher number than
	 *             its own, never a lower one.
	 */
	public static function take( int $now ): int {
		$minute = (int) floor( $now / MINUTE_IN_SECONDS );
		$name   = self::PREFIX . $minute;
		$count  = self::count( $name );
		if ( $count > self::LIMIT ) {
			return $count + 1;
		}
		self::add( $name );
		$count = max( 1, self::count( $name ) );
		if ( 1 === $count ) {
			self::prune( $minute );
		}

		return $count;
	}

	/**
	 * Count a link refused before the rate limit, for the log's limit only.
	 *
	 * @param int $now The time.
	 *
	 * @return int The link's number in this minute among those links, as take() counts.
	 */
	public static function take_unsigned( int $now ): int {
		$minute = (int) floor( $now / MINUTE_IN_SECONDS );
		$state  = get_transient( self::UNSIGNED_TRANSIENT );
		$count  = is_array( $state ) && (int) ( $state[0] ?? -1 ) === $minute ? (int) ( $state[1] ?? 0 ) : 0;
		if ( $count > self::LIMIT ) {
			return $count + 1;
		}
		set_transient( self::UNSIGNED_TRANSIENT, [ $minute, $count + 1 ], 2 * MINUTE_IN_SECONDS );

		return $count + 1;
	}

	/**
	 * The count of a minute's row; 0 when there is none.
	 *
	 * @param string $name The row's name.
	 *
	 * @return int
	 */
	private static function count( string $name ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read past the options cache, as the count is written past it.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	}

	/**
	 * Add 1 to a minute's row, creating it at 1, in one query.
	 *
	 * @param string $name The row's name.
	 *
	 * @return void
	 */
	private static function add( string $name ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An atomic increment the options API can't do.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, '1', 'no' ) ON DUPLICATE KEY UPDATE option_value = option_value + 1", $name ) );
	}

	/**
	 * Remove the rows of the minutes before the last one.
	 *
	 * @param int $minute The current minute.
	 *
	 * @return void
	 */
	private static function prune( int $minute ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The rows are removed by name prefix, which the options API can't do.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT IN ( %s, %s )", $wpdb->esc_like( self::PREFIX ) . '%', self::PREFIX . $minute, self::PREFIX . ( $minute - 1 ) ) );
	}
}
