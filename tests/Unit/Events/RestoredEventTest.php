<?php
/**
 * Unit tests of the return a Scanfully Manage rollback reports after it put
 * the version before back: the update event as it is sent.
 *
 * @package Scanfully\Tests\Unit\Events
 */

namespace Scanfully\Tests\Unit\Events;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Scanfully\Events\Controller;
use Scanfully\Events\PluginUpdate;
use Scanfully\Events\ThemeUpdate;
use Scanfully\Manage\JobRun;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \Scanfully\Events\Controller
 * @covers \Scanfully\Events\PluginUpdate
 * @covers \Scanfully\Events\ThemeUpdate
 */
final class RestoredEventTest extends TestCase {

	private const JOB = 'c3c3c3c3-3333-4333-8333-333333333333';

	/**
	 * The arguments of the send jobs scheduled.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $scheduled = [];

	/**
	 * The run of the job.
	 *
	 * @var JobRun
	 */
	private JobRun $run;

	protected function setUp(): void {
		parent::setUp();
		$this->scheduled = [];
		$this->run       = new JobRun( self::JOB, null, '' );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_option' )->justReturn( 'yes' );
		Functions\when( 'wp_get_current_user' )->justReturn(
			(object) [
				'ID'           => 0,
				'display_name' => '',
			]
		);
		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'a1a1a1a1-1111-4111-8111-111111111111' );
		Functions\when( 'plugin_basename' )->justReturn( 'scanfully/scanfully.php' );
		Functions\when( 'get_theme_root' )->justReturn( '/var/www/wp-content/themes' );
		Functions\when( 'as_schedule_single_action' )->alias(
			function ( $timestamp, $hook, $args ) {
				$this->scheduled[] = $args;
				return 1;
			}
		);
		// The headers of the version back on disk.
		Functions\when( 'get_file_data' )->justReturn(
			[
				'Name'        => 'Example Editor',
				'Version'     => '2.0',
				'Author'      => 'Example Author',
				'Template'    => '',
				'RequiresWP'  => '6.3',
				'RequiresPHP' => '7.4',
			]
		);
		// The job's tag, as JobRun::arm() hooks it.
		Filters\expectApplied( 'scanfully_event_data' )->andReturnUsing( fn( $data, $type ) => $this->run->tag_event( $data, $type ) );
	}

	public function test_a_plugin_back_at_the_version_before_is_sent_as_an_update_marked_restored_with_the_job_id(): void {
		$event = new PluginUpdate();
		Actions\expectDone( 'scanfully_plugin_updated' )->once()->whenHappen( [ $event, 'listener_callback' ] );

		Controller::plugin_restored( 'example-editor/example-editor.php', '1.0' );

		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( 'PluginUpdate', $this->scheduled[0]['type'] );
		$this->assertSame(
			[
				'name'          => 'Example Editor',
				'version'       => '2.0',
				'old_version'   => '1.0',
				'author'        => 'Example Author',
				'slug'          => 'example-editor/example-editor.php',
				'requires_wp'   => '6.3',
				'requires_php'  => '7.4',
				'restored'      => true,
				'manage_job_id' => self::JOB,
				'activity_id'   => 'a1a1a1a1-1111-4111-8111-111111111111',
			],
			$this->scheduled[0]['data'],
			'the fields of an update, the marker, and the job\'s tag'
		);
		$this->assertSame( [ 'a1a1a1a1-1111-4111-8111-111111111111' ], $this->run->activity_ids() );
	}

	public function test_a_theme_back_at_the_version_before_is_sent_as_an_update_marked_restored(): void {
		$event = new ThemeUpdate();
		Actions\expectDone( 'scanfully_theme_updated' )->once()->whenHappen( [ $event, 'listener_callback' ] );

		Controller::theme_restored( 'example-theme', '1.0' );

		$this->assertSame( 'ThemeUpdate', $this->scheduled[0]['type'] );
		$data = $this->scheduled[0]['data'];
		$this->assertSame( [ 'Example Editor', '2.0', '1.0', 'example-theme', true, self::JOB ], [ $data['name'], $data['version'], $data['old_version'], $data['slug'], $data['restored'], $data['manage_job_id'] ] );
	}

	public function test_the_scanfully_plugin_itself_is_never_reported(): void {
		Actions\expectDone( 'scanfully_plugin_updated' )->never();

		Controller::plugin_restored( 'scanfully/scanfully.php', '1.0' );

		$this->assertSame( [], $this->scheduled );
	}

	public function test_an_update_has_the_same_fields_without_the_marker(): void {
		$this->assertSame(
			[ 'name', 'version', 'old_version', 'author', 'slug', 'requires_wp', 'requires_php' ],
			array_keys( Controller::plugin_update_data( 'example-editor/example-editor.php', '1.0' ) )
		);
		$this->assertSame(
			[ 'name', 'version', 'old_version', 'author', 'slug', 'requires_wp', 'requires_php' ],
			array_keys( Controller::theme_update_data( 'example-theme', '1.0' ) )
		);
	}
}
