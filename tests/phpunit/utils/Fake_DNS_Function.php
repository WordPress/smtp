<?php
/**
 * Class WordPress\SMTP\Test_Utils\Fake_DNS_Function
 *
 * @package smtp
 */

namespace WordPress\SMTP\Test_Utils;

/**
 * Sets what the stand-in for `dns_get_record()` returns, to test the lookup itself.
 */
class Fake_DNS_Function {

	/**
	 * Return value.
	 *
	 * @var array|false
	 */
	public static $answer = array();

	/**
	 * Warning to trigger, if any.
	 *
	 * @var string
	 */
	public static $warning = '';

	/**
	 * Arguments of the calls.
	 *
	 * @var array[]
	 */
	public static $calls = array();
}

require_once __DIR__ . '/dns-get-record-stub.php';
