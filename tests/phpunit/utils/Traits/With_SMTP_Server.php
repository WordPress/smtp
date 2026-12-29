<?php
/**
 * Trait WordPress\SMTP\Test_Utils\Traits\With_SMTP_Server
 *
 * @package smtp
 */

namespace WordPress\SMTP\Test_Utils\Traits;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, Generic.PHP.ForbiddenFunctions

trait With_SMTP_Server {

	/**
	 * Output pipe of the server process.
	 *
	 * @var resource|null
	 */
	private $server_output = null;

	/**
	 * Server process.
	 *
	 * @var resource|null
	 */
	private $server_process = null;

	/**
	 * Starts a local SMTP server that answers one client, and returns its port.
	 *
	 * @param string[] $replies Replies keyed by command, or `greeting`. The others work normally.
	 */
	protected function start_smtp_server( array $replies = array() ): int {
		$command = array( PHP_BINARY, dirname( __DIR__ ) . '/smtp-server.php', base64_encode( wp_json_encode( (object) $replies ) ) );

		$this->server_process = proc_open( $command, array( 1 => array( 'pipe', 'w' ) ), $pipes );
		$this->server_output  = $pipes[1];

		return (int) fgets( $this->server_output );
	}

	/**
	 * Waits for the server to finish and returns the commands it received.
	 *
	 * @return string[]
	 */
	protected function get_received_commands(): array {
		return (array) json_decode( (string) fgets( $this->server_output ), true );
	}

	/**
	 * Stops the server.
	 *
	 * @after
	 */
	public function stop_smtp_server() {
		if ( $this->server_process ) {
			proc_terminate( $this->server_process );
			fclose( $this->server_output );
			proc_close( $this->server_process );
			$this->server_process = null;
		}
	}

	/**
	 * Returns a local port nothing listens on.
	 */
	protected function get_closed_port(): int {
		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		$port   = (int) substr( strrchr( stream_socket_get_name( $socket, false ), ':' ), 1 );
		fclose( $socket );

		return $port;
	}
}
