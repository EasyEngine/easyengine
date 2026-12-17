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
	private $runner_config;

	protected function setUp(): void {
		parent::setUp();

		$runner_config = new ReflectionProperty( 'EE\\Runner', 'config' );
		$runner_config->setAccessible( true );
		$this->runner_config = $runner_config->getValue( EE::get_runner() );
		$runner_config->setValue( EE::get_runner(), array( 'disabled_commands' => array() ) );

		$this->root = EE::get_root_command();
		$this->root->add_subcommand(
			'completions-test-site',
			CommandFactory::create( 'completions-test-site', 'completions_test_site_command', $this->root )
		);
	}

	protected function tearDown(): void {
		$this->root->remove_subcommand( 'completions-test-site' );

		$runner_config = new ReflectionProperty( 'EE\\Runner', 'config' );
		$runner_config->setAccessible( true );
		$runner_config->setValue( EE::get_runner(), $this->runner_config );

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
