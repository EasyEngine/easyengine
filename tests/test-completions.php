<?php

use EE\Completions;
use EE\Dispatcher\CommandFactory;

/**
 * Command used to exercise dynamic site-name completions.
 *
 * @synopsis <site-name> [--force]
 */
function completions_test_site_command() {
}

class TestableCompletions extends Completions {

	protected function get_site_names() {
		return array( 'example.com', 'example.org', 'other.example' );
	}
}

class CompletionsTest extends PHPUnit_Framework_TestCase {

	private $root;

	protected function setUp(): void {
		parent::setUp();

		// Completion instances are constructed directly, without the full EE bootstrap.
		EE::get_runner()->init_config();

		$this->root = EE::get_root_command();
		$this->root->add_subcommand(
			'completions-test-site',
			CommandFactory::create( 'completions-test-site', 'completions_test_site_command', $this->root )
		);
	}

	protected function tearDown(): void {
		$this->root->remove_subcommand( 'completions-test-site' );

		parent::tearDown();
	}

	public function testCompletesExistingSiteNamesForSiteNameArgument() {
		$completions = new TestableCompletions( 'ee completions-test-site ex', 'bash' );

		$this->assertSame(
			array( 'example.com', 'example.org' ),
			$this->get_options( $completions )
		);
	}

	public function testDoesNotCompleteSiteNamesWhenCompletingAnOption() {
		$completions = new TestableCompletions( 'ee completions-test-site --', 'bash' );

		$this->assertSame(
			array( '--force ' ),
			$this->get_options( $completions )
		);
	}

	private function get_options( Completions $completions ) {
		$options = new ReflectionProperty( 'EE\\Completions', 'opts' );
		$options->setAccessible( true );

		return $options->getValue( $completions );
	}
}
