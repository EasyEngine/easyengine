<?php

namespace EE;

use EE;
use EE\Dispatcher\CommandFactory;
use EE\Model\Site;

class Completions {

	private $words;
	private $cur_word;
	private $opts = array();

	public function __construct( $line, $shell ) {
		// TODO: properly parse single and double quotes
		$this->words = explode( ' ', $line );

		// first word is always `ee`
		array_shift( $this->words );

		// last word is either empty or an incomplete subcommand
		$this->cur_word = end( $this->words );
		if ( '' !== $this->cur_word && ! preg_match( '/^\-/', $this->cur_word ) ) {
			array_pop( $this->words );
		}

		$is_alias = false;
		$is_help  = false;
		if ( ! empty( $this->words[0] ) && preg_match( '/^@/', $this->words[0] ) ) {
			array_shift( $this->words );
			// `ee @al` is false, but `ee @all ` is true.
			if ( count( $this->words ) ) {
				$is_alias = true;
			}
		} elseif ( ! empty( $this->words[0] ) && 'help' === $this->words[0] ) {
			array_shift( $this->words );
			$is_help = true;
		}

		$r = $this->get_command( $this->words );
		if ( ! is_array( $r ) ) {
			return;
		}

		list( $command, $args, $assoc_args ) = $r;

		$spec = SynopsisParser::parse( $command->get_synopsis() );

		$this->maybe_add_site_names( $command, $args, $spec );

		foreach ( $spec as $arg ) {
			if ( 'positional' === $arg['type'] && 'file' === $arg['name'] ) {
				$this->add( '<file> ' );
				return;
			}
		}
		if ( $command->can_have_subcommands() ) {
			// add completion when command is `ee` and alias isn't set.
			if ( 'ee' === $command->get_name() && false === $is_alias && false === $is_help ) {
				$aliases = \EE::get_configurator()->get_aliases();
				foreach ( $aliases as $name => $_ ) {
					$this->add( "$name " );
				}
			}
			foreach ( $command->get_subcommands() as $name => $subcommand ) {
				if ( $shell === 'zsh') {
					$this->add( $name . ':' . $subcommand->get_shortdesc() );
				} else {
					$this->add( $name );
				}
			}
		} else {
			foreach ( $spec as $arg ) {
				if ( in_array( $arg['type'], array( 'flag', 'assoc' ), true ) ) {
					if ( isset( $assoc_args[ $arg['name'] ] ) ) {
						continue;
					}

					$opt = "--{$arg['name']}";

					if ( 'flag' === $arg['type'] ) {
						$opt .= ' ';
					} elseif ( ! $arg['value']['optional'] ) {
						$opt .= '=';
					}

					$this->add( $opt );
				}
			}
		}
	}

	private function get_command( $words ) {
		$positional_args = $assoc_args = array();

		foreach ( $words as $arg ) {
			if ( preg_match( '|^--([^=]+)=?|', $arg, $matches ) ) {
				$assoc_args[ $matches[1] ] = true;
			} else {
				$positional_args[] = $arg;
			}
		}

		$this->maybe_add_site_command( $words );

		$r = \EE::get_runner()->find_command_to_run( $positional_args );
		if ( ! is_array( $r ) && array_pop( $positional_args ) === $this->cur_word ) {
			$r = \EE::get_runner()->find_command_to_run( $positional_args );
		}

		if ( ! is_array( $r ) ) {
			return $r;
		}

		list( $command, $args ) = $r;

		return array( $command, $args, $assoc_args );
	}

	/**
	 * Adds correct site-type to EE runner if autocompletion of site command is required
	 */
	private function maybe_add_site_command( array $words ) {
		if ( count( $words ) > 0 && 'site' === $words[0] ) {
			$type       = $this->get_site_type( $words, 'html' );
			$site_types = \Site_Command::get_site_types();

			$command      = EE::get_root_command();
			$callback     = $site_types[ $type ];
			$leaf_command = CommandFactory::create( 'site', $callback, $command );
			$command->add_subcommand( 'site', $leaf_command );
		}
	}

	/**
	 * Use the existing site's type when available, falling back to the requested or default type.
	 */
	private function get_site_type( $words, $default_site_type ) {
		$type = $default_site_type;

		foreach ( $words as $arg ) {
			if ( preg_match( '|^--type=(\S+)|', $arg, $matches ) ) {
				$type = $matches[1];
			}
		}

		if ( isset( $words[2] ) && '' !== $words[2] && 'create' !== $words[1] && ! preg_match( '|^--|', $words[2] ) ) {
			$sitename = str_replace( array( 'https://', 'http://' ), '', $words[2] );
			try {
				$sitetype = Site::find( $sitename, array( 'site_type' ) );
			} catch ( \Exception $e ) {
				// The sites table may not exist before the first site is created.
				return $type;
			}

			if ( $sitetype ) {
				$type = $sitetype->site_type;
			}
		}

		return $type;
	}

	/**
	 * Adds existing site names when the command's next positional argument is a site name.
	 *
	 * Site create deliberately has no site-name completion: that argument names a new site.
	 *
	 * @param object $command Command being completed.
	 * @param array  $args Arguments already supplied to the command.
	 * @param array  $spec Parsed command synopsis.
	 */
	private function maybe_add_site_names( $command, array $args, array $spec ) {
		if ( $this->is_site_create_command( $command ) || preg_match( '/^-/', $this->cur_word ) ) {
			return;
		}

		$positional_arg = $this->get_next_positional_arg( $args, $spec );
		if ( ! $positional_arg || ! in_array( $positional_arg['name'], array( 'site-name', 'site_name' ), true ) ) {
			return;
		}

		foreach ( $this->get_site_names() as $site_name ) {
			$this->add( $site_name );
		}
	}

	/**
	 * Determines whether the current command is `ee site create`.
	 *
	 * @param object $command Command being completed.
	 * @return bool Whether the command creates a site.
	 */
	private function is_site_create_command( $command ) {
		return array( 'ee', 'site', 'create' ) === \EE\Dispatcher\get_path( $command );
	}

	/**
	 * Finds the positional argument at the cursor.
	 *
	 * @param array $args Arguments already supplied to the command.
	 * @param array $spec Parsed command synopsis.
	 * @return array|false Parsed positional argument, if one is expected.
	 */
	private function get_next_positional_arg( array $args, array $spec ) {
		$args_count = count(
			array_filter(
				$args,
				function ( $arg ) {
					return '' !== $arg;
				}
			)
		);

		foreach ( $spec as $arg ) {
			if ( 'positional' !== $arg['type'] ) {
				continue;
			}

			if ( 0 === $args_count || ! empty( $arg['repeating'] ) ) {
				return $arg;
			}

			$args_count--;
		}

		return false;
	}

	/**
	 * Returns the existing site names in completion order.
	 *
	 * @return array
	 */
	private function get_site_names() {
		try {
			$sites = Site::all( array( 'site_url' ) );
		} catch ( \Exception $e ) {
			return array();
		}

		$site_names = array();
		foreach ( $sites as $site ) {
			$site_names[] = $site->site_url;
		}

		$site_names = array_values( array_unique( $site_names ) );
		sort( $site_names, SORT_STRING );

		return $site_names;
	}

	private function add( $opt ) {
		if ( '' !== $this->cur_word ) {
			if ( 0 !== strpos( $opt, $this->cur_word ) ) {
				return;
			}
		}

		$this->opts[] = $opt;
	}

	public function render() {
		foreach ( $this->opts as $opt ) {
			\EE::line( $opt );
		}
	}
}
