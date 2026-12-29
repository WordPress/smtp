<?php
/**
 * Stand-in for the PHP function, which the plugin calls from its own namespace.
 *
 * @package smtp
 */

namespace WordPress\SMTP;

use WordPress\SMTP\Test_Utils\Fake_DNS_Function;

function dns_get_record( ...$args ) {
	Fake_DNS_Function::$calls[] = $args;

	if ( '' !== Fake_DNS_Function::$warning ) {
		trigger_error( esc_html( Fake_DNS_Function::$warning ), E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- The real function triggers a warning too.
	}

	return Fake_DNS_Function::$answer;
}
