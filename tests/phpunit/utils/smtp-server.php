<?php
/**
 * Small SMTP server for the connection tests. Runs in its own process, see With_SMTP_Server.
 *
 * Usage: php smtp-server.php <base64 JSON of replies keyed by command>
 * With the path of a certificate and its key as `cert`, it turns on encryption after STARTTLS.
 * Prints its port, answers one client, then prints the commands it received as JSON.
 *
 * @package smtp
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.Security.EscapeOutput, WordPress.WP.GlobalVariablesOverride

if ( 'cli' !== PHP_SAPI || ! isset( $argv[1] ) ) {
	exit( 1 );
}

$replies = json_decode( base64_decode( $argv[1] ), true ) + array(
	'greeting' => '220 mail.example.com ready',
	'EHLO'     => "250-mail.example.com\r\n250 AUTH PLAIN",
	'AUTH'     => '235 2.7.0 Accepted',
	'QUIT'     => '221 2.0.0 Bye',
);

$server = stream_socket_server( 'tcp://127.0.0.1:0' );
echo substr( strrchr( stream_socket_get_name( $server, false ), ':' ), 1 ), "\n";

$client   = stream_socket_accept( $server, 10 );
$commands = array();

if ( $client ) {
	stream_set_timeout( $client, 10 );
	fwrite( $client, $replies['greeting'] . "\r\n" );

	while ( false !== ( $line = fgets( $client ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
		$command    = strtoupper( strtok( trim( $line ), ' ' ) );
		$commands[] = $command;

		// PHPMailer sends the credentials of AUTH PLAIN on their own line.
		if ( 'AUTH' === $command ) {
			fwrite( $client, "334 \r\n" );
			fgets( $client );
		}

		fwrite( $client, ( $replies[ $command ] ?? '502 5.5.1 Unknown command' ) . "\r\n" );

		if ( 'STARTTLS' === $command && isset( $replies['cert'] ) ) {
			stream_context_set_option( $client, 'ssl', 'local_cert', $replies['cert'] );
			stream_socket_enable_crypto( $client, true, STREAM_CRYPTO_METHOD_TLS_SERVER );
		}

		if ( 'QUIT' === $command ) {
			break;
		}
	}
}

echo json_encode( $commands ), "\n";
