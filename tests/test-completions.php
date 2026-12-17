<?php

use EE\Completions;
use EE\Dispatcher\CommandFactory;

require_once dirname( __DIR__ ) . '/php/dispatcher.php';

class CompletionsTest extends PHPUnit_Framework_TestCase {

	private $runner_config;
	private $commands;
	private $original_pdo;
	private $db;

	protected function setUp(): void {
		parent::setUp();

		$config = new ReflectionProperty( 'EE\Runner', 'config' );
		$config->setAccessible( true );
		$this->runner_config = $config->getValue( EE::get_runner() );
		$config->setValue( EE::get_runner(), array( 'disabled_commands' => array() ) );

		// Site completion replaces the registered command with the selected site type.
		$root = EE::get_root_command();
		$this->commands = $root->get_subcommands();
		$root->add_subcommand( 'shell', CommandFactory::create( 'shell', 'Shell_Command', $root ) );

		// Exercise the real site model without touching the user's EasyEngine database.
		$this->db = new PDO( 'sqlite::memory:' );
		$this->db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$pdo = new ReflectionProperty( 'EE_DB', 'pdo' );
		$pdo->setAccessible( true );
		$this->original_pdo = $pdo->getValue();
		$pdo->setValue( null, $this->db );
	}

	protected function tearDown(): void {
		$pdo = new ReflectionProperty( 'EE_DB', 'pdo' );
		$pdo->setAccessible( true );
		$pdo->setValue( null, $this->original_pdo );

		$root = EE::get_root_command();
		foreach ( array( 'site', 'shell' ) as $name ) {
			$root->remove_subcommand( $name );
			if ( isset( $this->commands[ $name ] ) ) {
				$root->add_subcommand( $name, $this->commands[ $name ] );
			}
		}
		$config = new ReflectionProperty( 'EE\Runner', 'config' );
		$config->setAccessible( true );
		$config->setValue( EE::get_runner(), $this->runner_config );

		parent::tearDown();
	}

	/** @dataProvider siteCompletionCases */
	public function testSiteCompletions( $line, $shell, $expected ) {
		$this->db->exec( 'CREATE TABLE sites (site_url TEXT, site_type TEXT)' );
		$this->db->exec( "INSERT INTO sites VALUES ('other.example', 'html'), ('example.org', 'wp'), ('example.com', 'html')" );

		$this->assertSame( $expected, $this->get_options( $line, $shell ) );
	}

	public function siteCompletionCases() {
		return array(
			'partial name'  => array( 'ee site delete ex', 'bash', array( 'example.com', 'example.org' ) ),
			'shell command' => array( 'ee shell ex', 'zsh', array( 'example.com', 'example.org' ) ),
			'empty prefix'  => array( 'ee site info ', 'bash', array( 'example.com', 'example.org', 'other.example', '--format=' ) ),
			'no match'      => array( 'ee site info missing', 'bash', array() ),
			'new site'      => array( 'ee site create ex', 'bash', array() ),
			'option'        => array( 'ee site delete --', 'bash', array( '--yes ' ) ),
			'name supplied' => array( 'ee site info example.com ', 'bash', array( '--format=' ) ),
		);
	}

	public function testMissingSitesTablePreservesOptions() {
		$this->assertSame( array( '--format=' ), $this->get_options( 'ee site info ' ) );
		$this->assertSame( array( '--format=' ), $this->get_options( 'ee site info example.com --' ) );
	}

	public function testEmptySitesTablePreservesOptions() {
		$this->db->exec( 'CREATE TABLE sites (site_url TEXT, site_type TEXT)' );
		$this->assertSame( array( '--format=' ), $this->get_options( 'ee site info ' ) );
	}

	private function get_options( $line, $shell = 'bash' ) {
		$options = new ReflectionProperty( Completions::class, 'opts' );
		$options->setAccessible( true );

		return $options->getValue( new Completions( $line, $shell ) );
	}
}
