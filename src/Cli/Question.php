<?php
/**
 * Question before a WP-CLI command changes data.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Cli;

use WM\Warp\Support\Log;
use WP_CLI;
use WP_CLI\Utils;

/**
 * Asks like WP_CLI::confirm, but a question nobody can answer (cron, no input) ends with an error
 * and a record in the log instead of a silent end with exit code 0, which cron takes for success.
 */
final class Question {

	/**
	 * Asks the question unless --yes is given; ends the command when the answer is not yes.
	 *
	 * @param string                     $question   The question.
	 * @param array<string, string|bool> $assoc_args Options of the command.
	 * @param string                     $action     Action for the log.
	 */
	public static function ask( string $question, array $assoc_args, string $action ): void {
		if ( true === Utils\get_flag_value( $assoc_args, 'yes', false ) ) {
			return;
		}

		fwrite( STDOUT, $question . ' [y/n] ' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Prompt of the command line.
		$answer = fgets( STDIN );

		if ( false === $answer ) {
			WP_CLI::line( '' );
			Log::error( $action, 'The command asked a question that nobody answered (no input, e.g. cron); nothing was changed. Add --yes.', array( 'question' => $question ) );
			WP_CLI::error( __( 'Nobody can answer the question here (no input, e.g. cron), nothing was changed. Add --yes to the command.', 'wm-warp' ) );
		}

		if ( 'y' !== strtolower( trim( $answer ) ) ) {
			exit( 0 ); // As WP_CLI::confirm: the user said no.
		}
	}
}
