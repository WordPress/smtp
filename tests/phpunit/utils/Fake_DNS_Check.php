<?php
/**
 * Class WordPress\SMTP\Test_Utils\Fake_DNS_Check
 *
 * @package smtp
 */

namespace WordPress\SMTP\Test_Utils;

use WordPress\SMTP\DNS_Check;

/**
 * DNS check with fixed records, so tests never touch the network.
 */
class Fake_DNS_Check extends DNS_Check {

	/**
	 * Record values keyed by `TYPE name`. A null value makes the lookup fail.
	 *
	 * @var array
	 */
	public $records;

	/**
	 * Whether DNS lookups are available.
	 *
	 * @var bool
	 */
	public $available = true;

	/**
	 * Lookups made, as `TYPE name`.
	 *
	 * @var string[]
	 */
	public $lookups = array();

	/**
	 * Seconds that each lookup takes.
	 *
	 * @var int
	 */
	public $seconds = 0;

	public function __construct( array $records = array() ) {
		$this->records = $records;
	}

	protected function is_available(): bool {
		return $this->available;
	}

	protected function get_time(): float {
		return 1000.0 + $this->seconds * count( $this->lookups );
	}

	protected function query( string $name, string $type ): ?array {
		$key             = $type . ' ' . $name;
		$this->lookups[] = $key;

		return array_key_exists( $key, $this->records ) ? $this->records[ $key ] : array();
	}
}
