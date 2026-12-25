<?php

namespace EE;

use Composer\Semver\Comparator;
use EE;
use EE\Dispatcher;
use EE\Dispatcher\CompositeCommand;
use EE\Model\Option;
use EE\Utils;
use Monolog\Logger;
use Mustangostang\Spyc;

/**
 * Performs the execution of a command.
 *
 * @package EE
 */
class Runner {

	private $global_config_path, $project_config_path;

	private $config, $extra_config;

	private $alias;

	private $aliases;

	private $arguments, $assoc_args, $runtime_config;

	private $colorize = false;

	private $_early_invoke = array();

	private $_global_config_path_debug;

	private $_project_config_path_debug;

	private $_ignored_project_config;

	private $_required_files;

	public function __get( $key ) {
		if ( '_' === $key[0] ) {
			return null;
		}

		return $this->$key;
	}

	/**
	 * Function to check and create the root directory for ee.
	 */
	private function init_ee() {

		$this->ensure_present_in_config( 'locale', 'en_US' );
		$this->ensure_present_in_config( 'ee_installer_version', 'stable' );

		define( 'DB', EE_ROOT_DIR . '/db/ee.sqlite' );
		define( 'LOCALHOST_IP', '127.0.0.1' );
		define( 'SITE_CUSTOM_DOCKER_COMPOSE', 'docker-compose-custom.yml' );
		define( 'SITE_CUSTOM_DOCKER_COMPOSE_DIR', 'user-docker-compose' );

		$db_dir = dirname( DB );
		if ( ! is_dir( $db_dir ) ) {
			mkdir( $db_dir );
		}

		$check_requirements = false;
		if ( ! empty( $this->arguments ) ) {
			$check_requirements = in_array( $this->arguments[0], [ 'cli', 'config', 'help' ], true ) ? false : true;
			$check_requirements = ( [ 'site', 'cmd-dump' ] === $this->arguments ) ? false : $check_requirements;
		}

		define( 'EE_PROXY_TYPE', 'services_global-nginx-proxy_1' );
		if ( $check_requirements ) {
			$this->check_requirements();
			$this->migrate_if_needed();
		}

		if ( [ 'cli', 'info' ] === $this->arguments && $this->check_requirements( false ) ) {
			$this->migrate_if_needed();
		}
	}

	/**
	 * Run maybe_trigger_migration(), with its messages on STDERR when STDOUT carries data for a program.
	 */
	private function migrate_if_needed() {
		$logger = $this->prints_data() ? EE::get_logger() : null;
		if ( ! $logger instanceof Loggers\Regular ) {
			$this->maybe_trigger_migration();
			return;
		}

		$logger->info_to_stderr( true );
		try {
			$this->maybe_trigger_migration();
		} finally {
			$logger->info_to_stderr( false );
		}
	}

	/**
	 * Whether the command was asked for output meant to be parsed, e.g. `--format=json`.
	 *
	 * @return bool
	 */
	private function prints_data() {
		$format = isset( $this->assoc_args['format'] ) ? $this->assoc_args['format'] : null;

		// table, text and list are for people; json, yaml, csv, count, ids and the rest are parsed.
		return is_string( $format ) && ! in_array( $format, [ 'table', 'text', 'list' ], true );
	}

	/**
	 * Check EE requirements for required commands.
	 *
	 * @param bool          $show_error       To display error or to return status.
	 * @param string[]|null $php_requirements PHP extensions or functions to require, null for all EasyEngine needs.
	 */
	public function check_requirements( $show_error = true, $php_requirements = null ) {

		$docker_running = true;
		$status         = true;
		$error          = [];

		// Before the Docker checks, which already need proc_open() and the stream functions.
		$missing_php = Requirements::get_missing( $php_requirements );
		if ( Requirements::has_missing( $missing_php ) ) {
			if ( $show_error ) {
				EE::error( Requirements::get_error_message( $missing_php ) );
			}
			return false;
		}
		if ( null === $php_requirements ) {
			foreach ( Requirements::get_missing_optional() as $function => $impact ) {
				EE::debug( sprintf( 'PHP function %s() is unavailable, so %s.', $function, $impact ), 'bootstrap' );
			}
		}

		// Retry logic for Docker availability check to handle transient failures under system load.
		$docker_running_cmd = 'docker ps > /dev/null 2>&1';
		$max_retries        = 4;

		for ( $attempt = 1; $attempt <= $max_retries; $attempt++ ) {
			if ( EE::exec( $docker_running_cmd ) ) {
				break; // Docker is available, exit retry loop.
			}

			if ( $attempt < $max_retries ) {
				$retry_delay = pow( 2, $attempt - 1 ); // Exponential backoff: 1s, 2s, 4s
				EE::debug( "Docker check failed (attempt {$attempt}/{$max_retries}), retrying in {$retry_delay}s...", 'bootstrap' );
				sleep( $retry_delay );
			} else {
				// All retries exhausted.
				$status         = false;
				$docker_running = false;
				$error[]        = "Docker not installed or not running (checked {$max_retries} times).";
			}
		}

		$docker_compose_installed = 'command -v docker-compose > /dev/null';
		if ( ! EE::exec( $docker_compose_installed ) ) {
			$status  = false;
			$error[] = 'EasyEngine requires docker-compose.';
		}

		$docker_compose_version = trim( EE::launch( 'docker-compose version --short' )->stdout );
		if ( version_compare( $docker_compose_version, '2.26.1', '<' ) ) {
			if ( $show_error ) {
				EE::warning( 'EasyEngine requires docker-compose version 2.26.1 or greater.' );
				EE::warning( 'You can get the updated version of docker-compose from assets in https://github.com/docker/compose/releases/tag/v2.26.1' );
			}
		}

		if ( version_compare( PHP_VERSION, '7.2.0' ) < 0 ) {
			$status  = false;
			$error[] = 'EasyEngine requires minimum PHP 7.2.0 to run.';
		}

		if ( $show_error && ! $status ) {
			EE::error( reset( $error ), false );
			if ( IS_DARWIN && ! $docker_running ) {
				EE::log( 'For macOS docker can be installed using: `brew cask install docker`' );
			}
			EE::halt( 1 );
		}

		return $status;
	}

	/**
	 * Function to run migrations required to upgrade to the newer version. Will always be invoked from the newer phar downloaded inside the /tmp folder
	 */
	private function migrate() {

		// Check if minimum 5GB disk space is available
		$required_space    = 5 * 1024 * 1024 * 1024;
		$free_space        = 0;
		$free_space_docker = 0;

		if ( is_dir( EE_ROOT_DIR ) ) {
			$free_space = disk_free_space( EE_ROOT_DIR );
		}

		$docker_dir = trim( EE::launch( 'docker info --format \'{{.DockerRootDir}}\'' )->stdout );

		if ( is_dir( $docker_dir ) ) {
			$free_space_docker = disk_free_space( $docker_dir );
		}

		if ( ( $free_space < $required_space && is_dir( EE_ROOT_DIR ) ) || ( $free_space_docker < $required_space && is_dir( $docker_dir ) ) ) {
			EE::error( 'EasyEngine update requires minimum 5GB disk space to run. Please free up some space and try again.' );
		}

		// Capture EE::error() exits inside the steps so a failure still reverts what ran.
		$rsp = new \EE\RevertableStepProcessor( true );

		$rsp->add_step( 'ee-db-migrations', 'EE\Migration\Executor::execute_migrations' );
		$rsp->add_step( 'ee-custom-container-migrations', 'EE\Migration\CustomContainerMigrations::execute_migrations', 'EE\Migration\CustomContainerMigrations::revert_executed_migrations' );
		$rsp->add_step( 'ee-docker-image-migrations', 'EE\Migration\Containers::start_container_migration' );
		// The new images run from here on and have no undo, so a later failure must not revert the container migrations onto them.
		$rsp->add_step( 'ee-keep-container-migrations', 'EE\Migration\CustomContainerMigrations::keep_executed_migrations' );
		$rsp->add_step( 'ee-after-docker-image-migrations', 'EE::do_hook', null, [ 'after_docker_image_migration' ] );
		$rsp->add_step( 'ee-update-docker-compose', 'EE\Migration\Containers::update_docker_compose' );
		$rsp->add_step( 'ee-update-cron-config', 'EE\Cron\Utils\update_cron_config' );
		$rsp->add_step( 'ee-setup-logrotate', 'EE\Logrotate\Utils::setup_logrotate' );

		return $rsp->execute();
	}

	/**
	 * Register a command for early invocation, generally before WordPress loads.
	 *
	 * @param string $when Named execution hook
	 * @param EE\Dispatcher\Subcommand $command
	 */
	public function register_early_invoke( $when, $command ) {
		$this->_early_invoke[ $when ][] = array_slice( Dispatcher\get_path( $command ), 1 );
	}

	/**
	 * Perform the early invocation of a command.
	 *
	 * @param string $when Named execution hook
	 */
	private function do_early_invoke( $when ) {
		if ( ! isset( $this->_early_invoke[ $when ] ) ) {
			return;
		}

		// Search the value of @when from the command method.
		$real_when = '';
		$r = $this->find_command_to_run( $this->arguments );
		if ( is_array( $r ) ) {
			list( $command, $final_args, $cmd_path ) = $r;

			foreach ( $this->_early_invoke as $_when => $_path ) {
				foreach ( $_path as $cmd ) {
					if ( $cmd === $cmd_path ) {
						$real_when = $_when;
					}
				}
			}
		}

		foreach ( $this->_early_invoke[ $when ] as $path ) {
			if ( $this->cmd_starts_with( $path ) ) {
				if ( empty( $real_when ) || ( $real_when && $real_when === $when ) ) {
					$this->_run_command_and_exit();
				}
			}
		}
	}

	/**
	 * Get the path to the global configuration YAML file.
	 *
	 * @return string|false
	 */
	public function get_global_config_path() {

		if ( getenv( 'EE_CONFIG_PATH' ) ) {
			$config_path = getenv( 'EE_CONFIG_PATH' );
			$this->_global_config_path_debug = 'Using global config from EE_CONFIG_PATH env var: ' . $config_path;
		} else {
			$config_path = EE_ROOT_DIR . '/config/config.yml';
			$this->_global_config_path_debug = 'Using default global config: ' . $config_path;
		}

		if ( is_readable( $config_path ) ) {
			return $config_path;
		}

		$this->_global_config_path_debug = 'No readable global config found';

		return false;
	}

	/**
	 * Get the path to the project-specific configuration
	 * YAML file.
	 * ee.local.yml takes priority over ee.yml.
	 *
	 * @return string|null
	 */
	public function get_project_config_path() {
		$config_files = array(
			'ee.local.yml',
			'ee.yml',
		);

		// Stop looking upward when we find we have emerged from a subdirectory
		// install into a parent install
		$project_config_path = Utils\find_file_upward(
			$config_files,
			getcwd(),
			function ( $dir ) {
				return false;
			}
		);

		$this->_project_config_path_debug = 'No project config found';

		if ( empty( $project_config_path ) ) {
			return $project_config_path;
		}

		// ee runs as root from any cwd, so a file a site user can plant or swap would configure root's commands.
		$real_path = Utils\get_trusted_file_path( $project_config_path );
		if ( false === $real_path ) {
			$this->_ignored_project_config    = $project_config_path;
			$this->_project_config_path_debug = 'Ignoring project config: ' . $project_config_path;

			return null;
		}

		$this->_project_config_path_debug = 'Using project config: ' . $project_config_path;

		return $real_path;
	}

	/**
	 * Get the path to the packages directory
	 *
	 * @return string
	 */
	public function get_packages_dir_path() {
		if ( getenv( 'EE_PACKAGES_DIR' ) ) {
			$packages_dir = Utils\trailingslashit( getenv( 'EE_PACKAGES_DIR' ) );
		} else {
			$packages_dir = EE_ROOT_DIR . '/packages';
		}
		return $packages_dir;
	}

	private function cmd_starts_with( $prefix ) {
		return array_slice( $this->arguments, 0, count( $prefix ) ) === $prefix;
	}

	/**
	 * Given positional arguments, find the command to execute.
	 *
	 * @param array $args
	 * @return array|string Command, args, and path on success; error message on failure
	 */
	public function find_command_to_run( $args ) {
		$command = \EE::get_root_command();

		EE::do_hook( 'find_command_to_run_pre' );

		$cmd_path = array();

		while ( ! empty( $args ) && $command->can_have_subcommands() ) {
			$cmd_path[] = $args[0];
			$full_name = implode( ' ', $cmd_path );

			$subcommand = $command->find_subcommand( $args );

			if ( ! $subcommand ) {
				if ( count( $cmd_path ) > 1 ) {
					$child = array_pop( $cmd_path );
					$parent_name = implode( ' ', $cmd_path );
					$suggestion = $this->get_subcommand_suggestion( $child, $command );
					return sprintf(
						"'%s' is not a registered subcommand of '%s'. See 'ee help %s' for available subcommands.%s",
						$child,
						$parent_name,
						$parent_name,
						! empty( $suggestion ) ? PHP_EOL . "Did you mean '{$suggestion}'?" : ''
					);
				}

				$suggestion = $this->get_subcommand_suggestion( $full_name, $command );

				return sprintf(
					"'%s' is not a registered ee command. See 'ee help' for available commands.%s",
					$full_name,
					! empty( $suggestion ) ? PHP_EOL . "Did you mean '{$suggestion}'?" : ''
				);
			}

			if ( $this->is_command_disabled( $subcommand ) ) {
				return sprintf(
					"The '%s' command has been disabled from the config file.",
					$full_name
				);
			}

			$command = $subcommand;
		}

		return array( $command, $args, $cmd_path );
	}

	/**
	 * Find the EE command to run given arguments, and invoke it.
	 *
	 * @param array $args        Positional arguments including command name
	 * @param array $assoc_args  Associative arguments for the command.
	 * @param array $options     Configuration options for the function.
	 */
	public function run_command( $args, $assoc_args = array(), $options = array() ) {

		$r = $this->find_command_to_run( $args );
		if ( is_string( $r ) ) {
			EE::error( $r );
		}

		list( $command, $final_args, $cmd_path ) = $r;

		$name = implode( ' ', $cmd_path );

		$extra_args = array();

		if ( isset( $this->extra_config[ $name ] ) ) {
			$extra_args = $this->extra_config[ $name ];
		}

		EE::debug( 'Running command: ' . $name, 'bootstrap' );
		try {
			$command->invoke( $final_args, $assoc_args, $extra_args );
		} catch ( EE\Iterators\Exception $e ) {
			EE::error( $e->getMessage() );
		}
	}

	/**
	 * Show synopsis if the called command is a composite command
	 */
	public function show_synopsis_if_composite_command() {
		$r = $this->find_command_to_run( $this->arguments );
		if ( is_array( $r ) ) {
			list( $command ) = $r;

			if ( $command->can_have_subcommands() ) {
				$command->show_usage();
				exit;
			}
		}
	}

	private function _run_command_and_exit( $help_exit_warning = '' ) {
		$this->show_synopsis_if_composite_command();
		$this->run_command( $this->arguments, $this->assoc_args );
		if ( $this->cmd_starts_with( array( 'help' ) ) ) {
			// Help couldn't find the command so exit with suggestion.
			$suggestion_or_disabled = $this->find_command_to_run( array_slice( $this->arguments, 1 ) );
			if ( is_string( $suggestion_or_disabled ) ) {
				if ( $help_exit_warning ) {
					EE::warning( $help_exit_warning );
				}
				EE::error( $suggestion_or_disabled );
			}
			// Should never get here.
		}
		exit;
	}

	/**
	 * Perform a command against a remote server over SSH (or a container using
	 * scheme of "docker" or "docker-compose").
	 *
	 * @param string $connection_string Passed connection string.
	 * @return void
	 */
	private function run_ssh_command( $connection_string ) {

		EE::do_hook( 'before_ssh' );

		$bits = Utils\parse_ssh_url( $connection_string );

		$pre_cmd = getenv( 'EE_SSH_PRE_CMD' );
		if ( $pre_cmd ) {
			$pre_cmd = rtrim( $pre_cmd, ';' ) . '; ';
		}
		if ( ! empty( $bits['path'] ) ) {
			$pre_cmd .= 'cd ' . escapeshellarg( $bits['path'] ) . '; ';
		}

		$env_vars = '';
		if ( getenv( 'EE_STRICT_ARGS_MODE' ) ) {
			$env_vars .= 'EE_STRICT_ARGS_MODE=1 ';
		}

		$ee_binary = 'ee';
		$ee_args = array_slice( $GLOBALS['argv'], 1 );

		if ( $this->alias && ! empty( $ee_args[0] ) && $this->alias === $ee_args[0] ) {
			array_shift( $ee_args );
			$runtime_alias = array();
			foreach ( $this->aliases[ $this->alias ] as $key => $value ) {
				if ( 'ssh' === $key ) {
					continue;
				}
				$runtime_alias[ $key ] = $value;
			}
			if ( ! empty( $runtime_alias ) ) {
				$encoded_alias = json_encode(
					array(
						$this->alias => $runtime_alias,
					)
				);
				$ee_binary = "EE_RUNTIME_ALIAS='{$encoded_alias}' {$ee_binary} {$this->alias}";
			}
		}

		foreach ( $ee_args as $k => $v ) {
			if ( preg_match( '#--ssh=#', $v ) ) {
				unset( $ee_args[ $k ] );
			}
		}

		$ee_command = $pre_cmd . $env_vars . $ee_binary . ' ' . implode( ' ', array_map( 'escapeshellarg', $ee_args ) );
		$escaped_command = $this->generate_ssh_command( $bits, $ee_command );

		passthru( $escaped_command, $exit_code );
		if ( 255 === $exit_code ) {
			EE::error( 'Cannot connect over SSH using provided configuration.', 255 );
		} else {
			exit( $exit_code );
		}
	}

	/**
	 * Generate a shell command from the parsed connection string.
	 *
	 * @param array  $bits       Parsed connection string.
	 * @param string $ee_command EE command to run.
	 * @return string
	 */
	private function generate_ssh_command( $bits, $ee_command ) {
		$escaped_command = '';

		// Set default values.
		foreach ( array( 'scheme', 'user', 'host', 'port', 'path' ) as $bit ) {
			if ( ! isset( $bits[ $bit ] ) ) {
				$bits[ $bit ] = null;
			}

			EE::debug( 'SSH ' . $bit . ': ' . $bits[ $bit ], 'bootstrap' );
		}

		$is_tty = function_exists( 'posix_isatty' ) && posix_isatty( STDOUT );

		if ( 'docker' === $bits['scheme'] ) {
			$command = 'docker exec %s%s%s sh -c %s';

			$escaped_command = sprintf(
				$command,
				$bits['user'] ? '--user ' . escapeshellarg( $bits['user'] ) . ' ' : '',
				$is_tty ? '-t ' : '',
				escapeshellarg( $bits['host'] ),
				escapeshellarg( $ee_command )
			);
		}

		if ( 'docker-compose' === $bits['scheme'] ) {
			$command = \EE_DOCKER::docker_compose_with_custom() . ' exec %s%s%s sh -c %s';

			$escaped_command = sprintf(
				$command,
				$bits['user'] ? '--user ' . escapeshellarg( $bits['user'] ) . ' ' : '',
				$is_tty ? '' : '-T ',
				escapeshellarg( $bits['host'] ),
				escapeshellarg( $ee_command )
			);
		}

		// Vagrant ssh-config.
		if ( 'vagrant' === $bits['scheme'] ) {
			$command = 'vagrant ssh -c %s %s';

			$escaped_command = sprintf(
				$command,
				escapeshellarg( $ee_command ),
				escapeshellarg( $bits['host'] )
			);
		}

		// Default scheme is SSH.
		if ( 'ssh' === $bits['scheme'] || null === $bits['scheme'] ) {
			$command = 'ssh -q %s%s %s %s';

			if ( $bits['user'] ) {
				$bits['host'] = $bits['user'] . '@' . $bits['host'];
			}

			$escaped_command = sprintf(
				$command,
				$bits['port'] ? '-p ' . (int) $bits['port'] . ' ' : '',
				escapeshellarg( $bits['host'] ),
				$is_tty ? '-t' : '-T',
				escapeshellarg( $ee_command )
			);
		}

		EE::debug( 'Running SSH command: ' . $escaped_command, 'bootstrap' );

		return $escaped_command;
	}

	/**
	 * Check whether a given command is disabled by the config
	 *
	 * @return bool
	 */
	public function is_command_disabled( $command ) {
		$path = implode( ' ', array_slice( \EE\Dispatcher\get_path( $command ), 1 ) );
		return in_array( $path, $this->config['disabled_commands'] );
	}

	/**
	 * Whether or not the output should be rendered in color
	 *
	 * @return bool
	 */
	public function in_color() {
		return $this->colorize;
	}

	public function init_colorization() {
		if ( ! isset( $this->config['color'] ) || 'auto' === $this->config['color'] ) {
			$this->colorize = ( ! \EE\Utils\isPiped() && ! \EE\Utils\is_windows() );
		} else {
			$this->colorize = $this->config['color'];
		}
	}

	public function init_logger() {
		if ( isset( $this->config['quiet'] ) && $this->config['quiet'] ) {
			$logger = new \EE\Loggers\Quiet;
		} else {
			$logger = new \EE\Loggers\Regular( $this->in_color() );
		}

		EE::set_logger( $logger );

		// Create the config directory if not exist for file logger to initialize.
		if ( ! is_dir( EE_ROOT_DIR ) ) {
			@mkdir( EE_ROOT_DIR, 0777, true );
		}

		if ( ! is_writable( EE_ROOT_DIR ) ) {
			EE::err( 'Config root: ' . EE_ROOT_DIR . ' is not writable by EasyEngine' );
		}

		if ( isset( $GLOBALS['argv'][1] ) && 'cli' === $GLOBALS['argv'][1] && isset( $GLOBALS['argv'][2] ) && 'completions' === $GLOBALS['argv'][2] ) {
			$file_logging_path = '/dev/null';
		} else {
			$file_logging_path = EE_ROOT_DIR . '/logs/ee.log';
			self::create_log_file( $file_logging_path );
		}

		$dateFormat = 'd-m-Y H:i:s';
		$output     = "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n";
		$formatter  = new \Monolog\Formatter\LineFormatter( $output, $dateFormat, false, true );
		$stream     = new \Monolog\Handler\StreamHandler( $file_logging_path, Logger::DEBUG );
		$stream->setFormatter( $formatter );
		$stream->pushProcessor( [ 'EE', 'mask_log_record' ] );
		$file_logger = new \Monolog\Logger( 'ee' );
		$file_logger->pushHandler( $stream );
		$file_logger->info( '::::::::::::::::::::::::ee invoked::::::::::::::::::::::::' );
		EE::set_file_logger( $file_logger );
	}

	/**
	 * Create the log directory (0700) and log file (0600) if missing, so the log is private from its first line.
	 *
	 * Existing modes are left alone; the log-permissions migration tightens them once.
	 *
	 * @param string $path Log file path.
	 */
	private static function create_log_file( $path ) {
		$umask = umask( 0077 );
		if ( ! is_dir( dirname( $path ) ) ) {
			@mkdir( dirname( $path ), 0700, true );
		}
		if ( ! file_exists( $path ) ) {
			@touch( $path );
			// A default ACL on the logs path overrides the umask.
			@chmod( $path, 0600 );
		}
		umask( $umask );
	}

	public function get_required_files() {
		return $this->_required_files;
	}

	public function init_config() {
		$configurator = \EE::get_configurator();

		$argv = array_slice( $GLOBALS['argv'], 1 );

		$this->alias = null;
		if ( ! empty( $argv[0] ) && preg_match( '#' . Configurator::ALIAS_REGEX . '#', $argv[0], $matches ) ) {
			$this->alias = array_shift( $argv );
		}

		// File config
		{
			$this->global_config_path  = $this->get_global_config_path();
			$this->project_config_path = $this->get_project_config_path();

			$configurator->merge_yml( $this->global_config_path, $this->alias );
			$config = $configurator->to_array();
			$configurator->merge_yml( $this->project_config_path, $this->alias );
			$config = $configurator->to_array();
			//$this->_required_files['project'] = $config[0]['require'];
		}

		// Runtime config and args
		{
			list( $args, $assoc_args, $this->runtime_config ) = $configurator->parse_args( $argv );

			// foo --help  ->  help foo
			if ( isset( $assoc_args['help'] ) && ! in_array( 'wp', $args ) ) {
				array_unshift( $args, 'help' );
				unset( $assoc_args['help'] );
			}

			if ( empty( $args ) && isset( $assoc_args['version'] ) ) {
				array_unshift( $args, 'version' );
				array_unshift( $args, 'cli' );
				unset( $assoc_args['version'] );
			}

			list( $this->arguments, $this->assoc_args ) = [ $args, $assoc_args ];

			$configurator->merge_array( $this->runtime_config );
		}

		list( $this->config, $this->extra_config ) = $configurator->to_array();
		$this->aliases = $configurator->get_aliases();
		if ( count( $this->aliases ) && ! isset( $this->aliases['@all'] ) ) {
			$this->aliases         = array_reverse( $this->aliases );
			$this->aliases['@all'] = 'Run command against every registered alias.';
			$this->aliases         = array_reverse( $this->aliases );
		}
		//$this->_required_files['runtime'] = $this->config['require'];
	}

	/**
	 * Ensures that vars are present in config. If they aren't, attempts to
	 * create config file and add vars in it.
	 *
	 * @param $var     Variable to check.
	 * @param $default Default value to use if $var is not set.
	 */
	public function ensure_present_in_config( $var, $default ) {
		$config_file_path = getenv( 'EE_CONFIG_PATH' ) ? getenv( 'EE_CONFIG_PATH' ) : EE_ROOT_DIR . '/config/config.yml';
		$existing_config  = Spyc::YAMLLoad( $config_file_path );
		if ( ! isset( $existing_config[$var] ) ) {
			$this->config[$var] = $default;
			$config_dir_path    = dirname( $config_file_path );

			if ( ! is_dir( $config_dir_path ) ) {
				mkdir( $config_dir_path, 0777, true );
			}

			if ( file_exists( $config_file_path ) ) {
				if ( is_readable( $config_file_path ) ) {
					if ( is_writable( $config_file_path ) ) {
						$existing_config = Spyc::YAMLLoad( $config_file_path );
						$this->add_var_to_config_file( $var, $config_file_path, $existing_config );

						return;
					}
					EE::error( "The config file {$config_file_path} is not writable. Please set a config path which is writable in EE_CONFIG_PATH environment variable." );
				}
				EE::error( "The config file {$config_file_path} is not readable. Please select a config path which is readable in EE_CONFIG_PATH environment variable." );
			} else {
				if ( is_writable( $config_dir_path ) ) {
					$this->add_var_to_config_file( $var, $config_file_path );

					return;
				}
				EE::err( "Configuration directory: $config_dir_path is not writable by EasyEngine." );
			}
		}
	}

	private function add_var_to_config_file( $var, $config_file_path, $config = [] ) {
		$config[$var] = $this->config[$var];

		$config_file = fopen( $config_file_path, "w" );
		fwrite( $config_file, Spyc::YAMLDump( $config ) );
		fclose( $config_file );
	}

	private function run_alias_group( $aliases ) {
		Utils\check_proc_available( 'group alias' );

		$php_bin = escapeshellarg( Utils\get_php_binary() );

		$script_path = $GLOBALS['argv'][0];

		if ( getenv( 'EE_CONFIG_PATH' ) ) {
			$config_path = getenv( 'EE_CONFIG_PATH' );
		} else {
			$config_path = EE_ROOT_DIR . '/config/config.yml';
		}
		$config_path = escapeshellarg( $config_path );

		foreach ( $aliases as $alias ) {
			EE::log( $alias );
			$args = implode( ' ', array_map( 'escapeshellarg', $this->arguments ) );
			$assoc_args = Utils\assoc_args_to_str( $this->assoc_args );
			$runtime_config = Utils\assoc_args_to_str( $this->runtime_config );
			$full_command = "EE_CONFIG_PATH={$config_path} {$php_bin} {$script_path} {$alias} {$args}{$assoc_args}{$runtime_config}";
			$proc = Utils\proc_open_compat( $full_command, array( STDIN, STDOUT, STDERR ), $pipes );
			proc_close( $proc );
		}
	}

	private function set_alias( $alias ) {
		$orig_config = $this->config;
		$alias_config = $this->aliases[ $this->alias ];
		$this->config = array_merge( $orig_config, $alias_config );
		foreach ( $alias_config as $key => $_ ) {
			if ( isset( $orig_config[ $key ] ) && ! is_null( $orig_config[ $key ] ) ) {
				$this->assoc_args[ $key ] = $orig_config[ $key ];
			}
		}
	}

	/**
	 * EE only manages the host it runs on: the WP-CLI ssh/http targets were never wired up, so a command given one
	 * would silently run here.
	 *
	 * @param array $args Command line arguments without the script name.
	 */
	private function refuse_remote_targets( $args ) {
		$hint = 'EasyEngine only manages the server it runs on; run ee on the target server instead.';

		if ( $this->alias ) {
			$keys = $this->get_remote_alias_keys( $this->alias );
			if ( $keys ) {
				EE::error( sprintf( "The alias '%s' has a remote target (%s), which is not supported. %s", $this->alias, implode( ', ', $keys ), $hint ) );
			}
		}

		// Raw argv: EE_STRICT_ARGS_MODE drops unknown global flags before they reach assoc_args.
		list( , $assoc_args ) = Configurator::extract_assoc( $args );
		foreach ( $assoc_args as $assoc_arg ) {
			if ( in_array( $assoc_arg[0], array( 'ssh', 'http' ), true ) ) {
				EE::error( "The --{$assoc_arg[0]} parameter is not supported. {$hint}" );
			}
		}

		// Keep `ee config unset <key>` and help usable.
		if ( empty( $this->arguments ) || in_array( $this->arguments[0], array( 'config', 'help' ), true ) ) {
			return;
		}

		foreach ( array( 'ssh', 'http' ) as $key ) {
			if ( ! empty( $this->extra_config[ $key ] ) ) {
				$files = implode( ', ', array_filter( array( $this->global_config_path, $this->project_config_path ) ) );
				EE::error( "The '{$key}' config key is not supported. {$hint} Remove it from the config ({$files}, or a file they inherit)." );
			}
		}
	}

	/**
	 * Remote target keys (ssh, http) of an alias, or of any member of a group or of @all.
	 *
	 * @param string $alias Alias name.
	 * @param array  $seen  Aliases already visited, so groups listing each other don't recurse forever.
	 *
	 * @return string[]
	 */
	private function get_remote_alias_keys( $alias, $seen = array() ) {
		if ( isset( $seen[ $alias ] ) || ! isset( $this->aliases[ $alias ] ) ) {
			return array();
		}
		$seen[ $alias ] = true;
		$config         = $this->aliases[ $alias ];

		if ( '@all' === $alias && is_string( $config ) ) {
			$config = array_values( array_diff( array_keys( $this->aliases ), array( '@all' ) ) );
		}
		if ( ! is_array( $config ) ) {
			return array();
		}
		if ( isset( $config[0] ) ) {
			$keys = array();
			foreach ( $config as $member ) {
				$keys = array_merge( $keys, $this->get_remote_alias_keys( $member, $seen ) );
			}

			return array_values( array_unique( $keys ) );
		}

		return array_values( array_intersect( array( 'ssh', 'http' ), array_keys( $config ) ) );
	}

	public function start() {

		EE::debug( $this->_global_config_path_debug, 'bootstrap' );
		EE::debug( $this->_project_config_path_debug, 'bootstrap' );
		// Completions run on every TAB, and their stderr lands on the prompt.
		if ( array( 'cli', 'completions' ) !== array_slice( $this->arguments, 0, 2 ) ) {
			$ignored = array_filter( array_merge( array( $this->_ignored_project_config ), EE::get_configurator()->get_ignored_files() ) );
			foreach ( $ignored as $file ) {
				EE::warning( "Ignoring config file $file: it is missing, or another user can change it or one of its parent directories." );
			}
		}
		list( $logged_argv, $secrets ) = Utils\mask_secret_argv( $GLOBALS['argv'] );
		EE::obfuscate( $secrets );
		EE::obfuscate( Utils\get_secret_values( Utils\get_config_file_values() ) );
		EE::debug( 'argv: ' . implode( ' ', $logged_argv ), 'bootstrap' );

		// Before init_ee(): migrations must not run for a command we refuse.
		$this->refuse_remote_targets( array_slice( $GLOBALS['argv'], 1 ) );

		$this->init_ee();

		// Enable PHP error reporting to stderr if testing.
		if ( getenv( 'BEHAT_RUN' ) ) {
			$this->enable_error_reporting();
		}

		if ( $this->alias ) {
			if ( '@all' === $this->alias && ! isset( $this->aliases['@all'] ) ) {
				EE::error( "Cannot use '@all' when no aliases are registered." );
			}

			if ( '@all' === $this->alias && is_string( $this->aliases['@all'] ) ) {
				$aliases = array_keys( $this->aliases );
				$k = array_search( '@all', $aliases );
				unset( $aliases[ $k ] );
				$this->run_alias_group( $aliases );
				exit;
			}

			if ( ! array_key_exists( $this->alias, $this->aliases ) ) {
				$error_msg = "Alias '{$this->alias}' not found.";
				$suggestion = Utils\get_suggestion( $this->alias, array_keys( $this->aliases ), $threshold = 2 );
				if ( $suggestion ) {
					$error_msg .= PHP_EOL . "Did you mean '{$suggestion}'?";
				}
				EE::error( $error_msg );
			}
			// Numerically indexed means a group of aliases
			if ( isset( $this->aliases[ $this->alias ][0] ) ) {
				$group_aliases = $this->aliases[ $this->alias ];
				$all_aliases = array_keys( $this->aliases );
				if ( $diff = array_diff( $group_aliases, $all_aliases ) ) {
					EE::error( "Group '{$this->alias}' contains one or more invalid aliases: " . implode( ', ', $diff ) );
				}
				$this->run_alias_group( $group_aliases );
				exit;
			}

			$this->set_alias( $this->alias );
		}

		if ( empty( $this->arguments ) ) {
			$this->arguments[] = 'help';
		}

		// Protect 'cli info' from most of the runtime,
		// except when the command will be run over SSH
		if ( ! empty( $this->arguments[0] ) && 'cli' === $this->arguments[0] && ! empty( $this->arguments[1] ) && 'info' === $this->arguments[1] ) {
			$this->_run_command_and_exit();
		}

		// First try at showing man page.
		if ( $this->cmd_starts_with( array( 'help' ) ) ) {
			$this->auto_check_update();
			$this->run_command( $this->arguments, $this->assoc_args );
			// Help didn't exit so failed to find the command at this stage.
		}

		$this->_run_command_and_exit();

	}

	/**
	 * Check whether there's a EE update available, and suggest update if so.
	 */
	private function auto_check_update() {

		// `ee cli update` only works with Phars at this time.
		if ( ! Utils\inside_phar() ) {
			return;
		}

		$existing_phar = realpath( $_SERVER['argv'][0] );
		// Phar needs to be writable to be easily updateable.
		if ( ! is_writable( $existing_phar ) || ! is_writable( dirname( $existing_phar ) ) ) {
			return;
		}

		// Only check for update when a human is operating.
		if ( ! function_exists( 'posix_isatty' ) || ! posix_isatty( STDOUT ) ) {
			return;
		}

		// Allow hosts and other providers to disable automatic check update.
		if ( getenv( 'EE_DISABLE_AUTO_CHECK_UPDATE' ) ) {
			return;
		}

		// Permit configuration of number of days between checks.
		$days_between_checks = getenv( 'EE_AUTO_CHECK_UPDATE_DAYS' );
		if ( false === $days_between_checks ) {
			$days_between_checks = 1;
		}

		$cache = EE::get_cache();
		$cache_key = 'ee-update-check';
		// Bail early on the first check, so we don't always check on an unwritable cache.
		if ( ! $cache->has( $cache_key ) ) {
			$cache->write( $cache_key, time() );
			return;
		}

		// Bail if last check is still within our update check time period.
		$last_check = (int) $cache->read( $cache_key );
		if ( time() - ( 24 * 60 * 60 * $days_between_checks ) < $last_check ) {
			return;
		}

		// In case the operation fails, ensure the timestamp has been updated.
		$cache->write( $cache_key, time() );

		// Check whether any updates are available.
		ob_start();
		EE::run_command(
			array( 'cli', 'check-update' ),
			array(
				'format' => 'count',
			)
		);
		$count = ob_get_clean();
		if ( ! $count ) {
			return;
		}

		// Looks like an update is available, so let's prompt to update.
		EE::run_command( array( 'cli', 'update' ) );
		// If the Phar was replaced, we can't proceed with the original process.
		exit;
	}

	/**
	 * Triggers migration if current phar version > version in ee_option table.
	 * Also, trigger migrations if phar version >= version in ee_option table but nightly version differ.
	 *
	 * Runs under the migration lock, so a command started while another process migrates waits for it.
	 */
	private function maybe_trigger_migration() {

		$lock   = new MigrationLock();
		$waited = $lock->acquire( false );

		try {
			$db_version = Option::get( 'version' );
			$action     = $this->get_migration_action( $db_version );

			if ( 'setup' === $action || 'migrate' === $action ) {
				$waited     = $lock->acquire( true ) || $waited;
				// Another process may have migrated while this one waited.
				$db_version = Option::get( 'version' );
				$action     = $this->get_migration_action( $db_version );
			}

			$this->run_migration_action( $action, $db_version, $waited );
		} finally {
			$lock->release();
		}
	}

	/**
	 * @param string|false $db_version Version stored in the DB.
	 *
	 * @return string 'setup', 'outdated', 'migrate' or 'none'.
	 */
	private function get_migration_action( $db_version ) {
		if ( ! $db_version ) {
			return 'setup';
		}

		$base_db_version      = preg_replace( '/-nightly.*$/', '', $db_version );
		$base_current_version = preg_replace( '/-nightly.*$/', '', EE_VERSION );

		if ( Comparator::lessThan( $base_current_version, $base_db_version ) ) {
			return 'outdated';
		}
		if ( $db_version !== EE_VERSION || false !== strpos( EE_VERSION, 'nightly' ) ) {
			return 'migrate';
		}

		return 'none';
	}

	/**
	 * @param string       $action     From get_migration_action().
	 * @param string|false $db_version Version stored in the DB.
	 * @param bool         $waited     Whether this process waited for another one's migration.
	 */
	private function run_migration_action( $action, $db_version, $waited ) {

		$current_version = EE_VERSION;

		if ( 'setup' === $action ) {
			$this->trigger_migration( $current_version );
			EE::log( 'ee successfully setup.' );
			if ( IS_DARWIN ) {
				EE::log( 'To create more than 27 sites follow these steps manually: ' . "\n" .
				'1. Please open Docker Desktop and in taskbar, go to Preferences > Daemon > Advanced. ' . "\n" .
				'2. If the file is empty, add the following:' . "\n" .
				'	{' . "\n" .
					'"default-address-pools": [{"base":"10.0.0.0/8","size":24}]' . "\n" .
				'	}' . "\n" .
				'If the file already contains JSON, just add the key "default-address-pools": [{"base":"10.0.0.0/8","size":24}] being careful to add a comma to the end of the line if it is not the last line before the closing bracket.' . "\n" .
				'3. Restart Docker' );
			}
			return;
		}

		if ( 'outdated' === $action ) {

			if ( $waited ) {
				// Typically `ee cli update` replaced this phar while the command waited for its migration.
				$ee_update_msg = sprintf( 'EasyEngine was updated to %s while this command waited for the migration. Please run it again.', $db_version );
			} else {
				$ee_update_command = IS_DARWIN ? 'brew upgrade easyengine' : 'ee cli update --stable --yes';
				$ee_update_msg = sprintf(
					'It seems you\'re not running latest version. Update EasyEngine using `%s`.',
					$ee_update_command
				);
			}

			if ( ! empty( $this->arguments ) && 'cli' === $this->arguments[0] ) {
				EE::warning( $ee_update_msg );
			} else {
				EE::error( $ee_update_msg, $waited ? MigrationLock::RETRY_EXIT_CODE : true );
			}
		} elseif ( 'migrate' === $action ) {
			if ( $db_version !== $current_version ) {
				EE::log( 'Executing migrations. This might take some time.' );
			}
			$this->trigger_migration( $current_version );
		}
	}

	private function trigger_migration( $version ) {
		if ( ! $this->migrate() ) {
			EE::error( 'There was some error while migrating. Please check logs.' );
		}
		if ( $version !== Option::get( 'version' ) ) {
			Option::set( 'version', $version );
			\EE\Service\Utils\set_nginx_proxy_version_conf();
		}
	}

	/**
	 * Get a suggestion on similar (sub)commands when the user entered an
	 * unknown (sub)command.
	 *
	 * @param string           $entry        User entry that didn't match an
	 *                                       existing command.
	 * @param CompositeCommand $root_command Root command to start search for
	 *                                       suggestions at.
	 *
	 * @return string Suggestion that fits the user entry, or an empty string.
	 */
	private function get_subcommand_suggestion( $entry, CompositeCommand $root_command = null ) {
		$commands = array();
		$this->enumerate_commands( $root_command ?: \EE::get_root_command(), $commands );

		return Utils\get_suggestion( $entry, $commands, $threshold = 2 );
	}

	/**
	 * Recursive method to enumerate all known commands.
	 *
	 * @param CompositeCommand $command Composite command to recurse over.
	 * @param array            $list    Reference to list accumulating results.
	 * @param string           $parent  Parent command to use as prefix.
	 */
	private function enumerate_commands( CompositeCommand $command, array &$list, $parent = '' ) {
		foreach ( $command->get_subcommands() as $subcommand ) {
			/** @var CompositeCommand $subcommand */
			$command_string = empty( $parent )
				? $subcommand->get_name()
				: "{$parent} {$subcommand->get_name()}";

			$list[] = $command_string;

			$this->enumerate_commands( $subcommand, $list, $command_string );
		}
	}

	/**
	 * Enables (almost) full PHP error reporting to stderr.
	 */
	private function enable_error_reporting() {
		if ( E_ALL !== error_reporting() ) {
			// Don't enable E_DEPRECATED as old versions of WP use PHP 4 style constructors and the mysql extension.
			error_reporting( E_ALL & ~E_DEPRECATED );
		}
		ini_set( 'display_errors', 'stderr' );
	}
}
