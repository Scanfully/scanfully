<?php
/**
 * Manage rollback upgrader messages: a rollback's log speaks of the older
 * version it puts in place, never of an update or the latest version.
 *
 * @package Scanfully\Tests\Unit\Manage
 */

namespace Scanfully\Tests\Unit\Manage;

use ReflectionMethod;
use Scanfully\Manage\PluginRollbackUpgrader;
use Scanfully\Manage\ThemeRollbackUpgrader;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \Scanfully\Manage\PluginRollbackUpgrader
 * @covers \Scanfully\Manage\ThemeRollbackUpgrader
 */
final class RollbackUpgraderStringsTest extends TestCase {

	/**
	 * The messages an upgrader has once a rollback starts.
	 *
	 * @param object $upgrader The upgrader.
	 *
	 * @return array<string, string>
	 */
	private function strings_of( object $upgrader ): array {
		// WordPress's own update messages, as upgrade_strings() sets them.
		$upgrader->strings = [
			'downloading_package' => 'Downloading update from <span class="code pre">%s</span>&#8230;',
			'unpack_package'      => 'Unpacking the update&#8230;',
			'installing_package'  => 'Installing the latest version&#8230;',
			'remove_old'          => 'Removing the old version of the plugin&#8230;',
		];
		$start = new ReflectionMethod( $upgrader, 'start_rollback' );
		$start->setAccessible( true );
		$start->invoke( $upgrader, 'classic-editor', '1.6.7' );

		return $upgrader->strings;
	}

	public function test_a_plugin_rollback_speaks_of_the_older_version(): void {
		$strings = $this->strings_of( new PluginRollbackUpgrader() );

		$this->assertSame( 'Downloading the older version from <span class="code pre">%s</span>&#8230;', $strings['downloading_package'] );
		$this->assertSame( 'Unpacking the older version&#8230;', $strings['unpack_package'] );
		$this->assertSame( 'Installing the older version&#8230;', $strings['installing_package'] );
		$this->assertSame( 'Removing the installed version of the plugin&#8230;', $strings['remove_old'] );
		$this->assertSame( 'The older version of the plugin is in place.', $strings['process_success'] );
		foreach ( $strings as $message ) {
			$this->assertStringNotContainsString( 'latest', $message );
			$this->assertStringNotContainsString( 'update', $message );
		}
	}

	public function test_a_theme_rollback_speaks_of_the_older_version(): void {
		$strings = $this->strings_of( new ThemeRollbackUpgrader() );

		$this->assertSame( 'Installing the older version&#8230;', $strings['installing_package'] );
		$this->assertSame( 'Removing the installed version of the theme&#8230;', $strings['remove_old'] );
		$this->assertSame( 'The rollback of the theme failed.', $strings['process_failed'] );
	}
}
