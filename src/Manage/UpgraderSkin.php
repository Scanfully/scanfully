<?php
/**
 * The Manage upgrader skin class file.
 *
 * @package Scanfully
 */

namespace Scanfully\Manage;

/**
 * The silent skin a job runs WordPress's upgraders with: WordPress's own
 * skin for background updates, which prints nothing, collects the
 * upgrader's messages for the result's log and asks for no filesystem
 * credentials (it uses the ones wp-config.php defines, or fails), plus a
 * heartbeat at every step, sent at once before and after the long ones.
 * Each message it keeps goes on to the run as well, so the result's log
 * has the upgrader's messages and the job's own lines in the order they
 * came (JobRun::ordered_log()).
 *
 * Only loaded after WordPress's upgrader classes (Updates::load()).
 */
class UpgraderSkin extends \Automatic_Upgrader_Skin {

	/**
	 * The upgrader messages that start or end a long step: a heartbeat goes
	 * at once, so the lease never passes during a slow download, unzip or
	 * copy, or while the site is in maintenance mode.
	 */
	public const STEPS = [
		'downloading_package',
		'unpack_package',
		'installing_package',
		'maintenance_start',
		'maintenance_end',
		'remove_old',
		'process_success',
		'process_failed',
		'starting_upgrade',
		'start_rollback',
	];

	/**
	 * The run.
	 *
	 * @var JobRun
	 */
	private JobRun $run;

	/**
	 * Constructor.
	 *
	 * @param JobRun $run The run.
	 */
	public function __construct( JobRun $run ) {
		parent::__construct();
		$this->run = $run;
	}

	/**
	 * Keep a message, and send a heartbeat: at once at a long step, else
	 * when one is due.
	 *
	 * @param string|array|\WP_Error $feedback The message, or its key in the upgrader's strings.
	 * @param mixed                  ...$args  Replacements.
	 *
	 * @return void
	 */
	public function feedback( $feedback, ...$args ) {
		$this->run->beat( is_string( $feedback ) && in_array( $feedback, self::STEPS, true ) );
		$kept = count( $this->messages() );
		parent::feedback( $feedback, ...$args );
		$this->hand_on( $kept );
	}

	/**
	 * A message of WordPress's core update (the update_feedback filter):
	 * kept, and a heartbeat at once, as each one starts a long step (the
	 * copy of the files, the database upgrade).
	 *
	 * @param mixed $message The message.
	 *
	 * @return mixed The message, unchanged.
	 */
	public function step_feedback( $message ) {
		$this->run->beat( true );
		$kept = count( $this->messages() );
		parent::feedback( $message );
		$this->hand_on( $kept );

		return $message;
	}

	/**
	 * Hand the messages kept since there were a number of them on to the
	 * run. Counted, not taken from the call: WordPress's skin turns a key
	 * into the upgrader's string, fills in the replacements and keeps no
	 * empty message.
	 *
	 * @param int $kept The number of messages before.
	 *
	 * @return void
	 */
	private function hand_on( int $kept ): void {
		foreach ( array_slice( $this->messages(), $kept ) as $message ) {
			$this->run->upgrader_line( (string) $message );
		}
	}

	/**
	 * The messages collected.
	 *
	 * @return string[]
	 */
	public function messages(): array {
		return (array) $this->get_upgrade_messages();
	}

	/**
	 * The upgrader's last message that says what happened, for a failure
	 * without an error: its maintenance mode lines ("Enabling Maintenance
	 * mode", "Disabling Maintenance mode") are left out, as the job switches
	 * maintenance mode off before it reads why the upgrader stopped
	 * (Maintenance::end()). Empty when there is none.
	 *
	 * @return string
	 */
	public function last_message(): string {
		$skip    = [];
		$strings = $this->upgrader instanceof \WP_Upgrader ? $this->upgrader->strings : [];
		foreach ( [ 'maintenance_start', 'maintenance_end' ] as $key ) {
			if ( isset( $strings[ $key ] ) && is_string( $strings[ $key ] ) ) {
				$skip[] = trim( $strings[ $key ] );
			}
		}
		foreach ( array_reverse( $this->messages() ) as $message ) {
			$message = trim( (string) $message );
			if ( '' !== $message && ! in_array( $message, $skip, true ) ) {
				return $message;
			}
		}

		return '';
	}

	/**
	 * The error the upgrader reported through the skin, if any.
	 *
	 * @return \WP_Error|null
	 */
	public function error_result(): ?\WP_Error {
		return $this->result instanceof \WP_Error ? $this->result : null;
	}
}
