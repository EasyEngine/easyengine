<?php

namespace EasyEngine\Sniffs\WhiteSpace;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

/**
 * Require a blank line at the start of a non-empty function or method.
 */
class FunctionOpeningBraceSniff implements Sniff {

	public function register() {

		return array( T_FUNCTION );
	}

	public function process( File $file, $stack_ptr ) {

		$tokens = $file->getTokens();
		if ( ! isset( $tokens[ $stack_ptr ]['scope_opener'], $tokens[ $stack_ptr ]['scope_closer'] ) ) {
			// Interfaces and abstract methods have no body.
			return;
		}

		$open  = $tokens[ $stack_ptr ]['scope_opener'];
		$close = $tokens[ $stack_ptr ]['scope_closer'];
		$first = $file->findNext( T_WHITESPACE, $open + 1, $close, true );
		if ( false === $first ) {
			return;
		}

		$distance = $tokens[ $first ]['line'] - $tokens[ $open ]['line'];
		$message  = 'Expected one blank line after the opening brace of a function.';
		if ( 1 === $distance ) {
			if ( $file->addFixableWarning( $message, $open, 'BlankLine' ) ) {
				$file->fixer->addNewline( $open );
			}
		} elseif ( 2 !== $distance ) {
			$file->addWarning( $message, $open, 'BlankLine' );
		}
	}
}
