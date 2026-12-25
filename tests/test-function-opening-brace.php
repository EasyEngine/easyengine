<?php

use Symfony\Component\Process\Process;

class FunctionOpeningBraceTest extends PHPUnit_Framework_TestCase {

	public function test_only_non_empty_named_functions_and_methods_need_one_blank_line() {

		$source = <<<'CODE'
<?php
function missing() {
	return true;
}
function correct() {

	return true;
}
abstract class Example {
	abstract public function declaration();
	public function empty_body() {}
	public function multiline(
		$text
	) {
		// Keep this comment with the return statement.
		return $text;
	}
	public function extra() {


		return true;
	}
}
$closure = function () {
	return true;
};
CODE;

		$process = new Process(
			array(
				PHP_BINARY,
				'-d',
				'display_errors=stderr',
				EE_VENDOR_DIR . '/bin/phpcs',
				'-q',
				'--report=json',
				'--sniffs=EasyEngine.WhiteSpace.FunctionOpeningBrace',
				'-',
			),
			EE_ROOT
		);
		$process->setInput( $source );
		$process->run();

		$report = json_decode( $process->getOutput(), true );
		$this->assertIsArray( $report, $process->getErrorOutput() . $process->getOutput() );
		$this->assertSame( 0, $report['totals']['errors'] );
		$this->assertSame( 3, $report['totals']['warnings'] );
		$this->assertSame( 2, $report['totals']['fixable'] );
		$this->assertSame( array( 2, 14, 18 ), array_column( $report['files']['STDIN']['messages'], 'line' ) );
	}
}
