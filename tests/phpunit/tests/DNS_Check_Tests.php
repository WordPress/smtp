<?php
/**
 * Tests for the DNS_Check class.
 *
 * @package smtp
 */

use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\DNS_Check;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Fake_DNS_Check;
use WordPress\SMTP\Test_Utils\Fake_DNS_Function;

class DNS_Check_Tests extends WP_UnitTestCase {

	private function run_check( array $records, string $selector = '', string $from = 'shop@example.com' ): array {
		return array_column( ( new Fake_DNS_Check( $records ) )->run( $from, $selector ), null, 'check' );
	}

	public function test_all_records_are_found() {
		$results = $this->run_check(
			array(
				'TXT example.com'                 => array( 'site-verification=1', 'v=spf1 include:_spf.example.net ~all' ),
				'TXT mail._domainkey.example.com' => array( 'v=DKIM1; k=rsa; p=MIGf' ),
				'TXT _dmarc.example.com'          => array( 'v=DMARC1; p=none' ),
			),
			'mail'
		);

		$this->assertSame( array( 'spf', 'dkim', 'dmarc' ), array_keys( $results ) );
		$this->assertSame( array( 'found', 'found', 'found' ), array_values( wp_list_pluck( $results, 'status' ) ) );
		$this->assertSame( 'v=spf1 include:_spf.example.net ~all', $results['spf']['record'] );
		$this->assertSame( 'v=DMARC1; p=none', $results['dmarc']['record'] );
		$this->assertSame( 'mail._domainkey.example.com', $results['dkim']['name'] );
	}

	public function test_missing_records_have_a_hint() {
		foreach ( $this->run_check( array(), 'mail' ) as $result ) {
			$this->assertSame( DNS_Check::MISSING, $result['status'] );
			$this->assertNotSame( '', $result['hint'] );
			$this->assertSame( '', $result['record'] );
		}
	}

	public function test_other_txt_records_are_not_mistaken_for_the_checked_ones() {
		$results = $this->run_check(
			array(
				'TXT example.com'                 => array( 'v=spf10 -all', 'spf1' ),
				'TXT mail._domainkey.example.com' => array( 'hello' ),
				'TXT _dmarc.example.com'          => array( 'v=DMARC10; p=none' ),
			),
			'mail'
		);

		$this->assertSame( array( 'missing', 'missing', 'missing' ), array_values( wp_list_pluck( $results, 'status' ) ) );
	}

	public function test_several_records_are_not_valid() {
		$results = $this->run_check(
			array(
				'TXT example.com'        => array( 'v=spf1 a ~all', 'v=spf1 mx ~all' ),
				'TXT _dmarc.example.com' => array( 'v=DMARC1; p=none', 'v=DMARC1; p=reject' ),
			)
		);

		$this->assertSame( DNS_Check::INVALID, $results['spf']['status'] );
		$this->assertSame( DNS_Check::INVALID, $results['dmarc']['status'] );
	}

	public function test_a_revoked_dkim_key_is_not_valid() {
		$results = $this->run_check( array( 'TXT mail._domainkey.example.com' => array( 'v=DKIM1; p=; t=s' ) ), 'mail' );

		$this->assertSame( DNS_Check::INVALID, $results['dkim']['status'] );
	}

	public function test_a_failed_lookup_is_unknown_and_not_missing() {
		$results = $this->run_check(
			array(
				'TXT example.com'                   => null,
				'CNAME mail._domainkey.example.com' => null,
				'TXT _dmarc.example.com'            => null,
			),
			'mail'
		);

		$this->assertSame( array( 'unknown', 'unknown', 'unknown' ), array_values( wp_list_pluck( $results, 'status' ) ) );
	}

	public function test_dkim_is_not_looked_up_without_a_selector() {
		$check   = new Fake_DNS_Check();
		$results = array_column( $check->run( 'shop@example.com' ), null, 'check' );

		$this->assertSame( DNS_Check::UNKNOWN, $results['dkim']['status'] );
		$this->assertStringNotContainsString( '_domainkey', implode( ' ', $check->lookups ) );
	}

	public function test_a_dkim_cname_is_followed() {
		$results = $this->run_check(
			array(
				'CNAME mail._domainkey.example.com' => array( 'key.example.net.' ),
				'CNAME key.example.net'             => array( 'key2.example.net' ),
				'TXT key2.example.net'              => array( 'p=MIGf' ),
			),
			'mail'
		);

		$this->assertSame( DNS_Check::FOUND, $results['dkim']['status'] );
	}

	public function test_a_cname_loop_ends() {
		$results = $this->run_check( array( 'CNAME example.com' => array( 'example.com' ) ) );

		$this->assertSame( DNS_Check::MISSING, $results['spf']['status'] );
	}

	public function test_a_subdomain_uses_the_dmarc_record_of_its_parent() {
		$records = array( 'TXT _dmarc.example.com' => array( 'v=DMARC1; p=reject' ) );
		$results = $this->run_check( $records, '', 'shop@mail.eu.example.com' );

		$this->assertSame( DNS_Check::FOUND, $results['dmarc']['status'] );
		$this->assertSame( '_dmarc.example.com', $results['dmarc']['name'] );
		$this->assertStringContainsString( 'DMARC record of example.com', $results['dmarc']['message'] );
	}

	/**
	 * @dataProvider data_dmarc_records_of_parents
	 */
	public function test_the_dmarc_record_that_applies_is_the_one_receivers_use( array $records, string $expected ) {
		$dns = array();
		foreach ( $records as $domain => $values ) {
			$dns[ 'TXT _dmarc.' . $domain ] = (array) $values;
		}

		$results = $this->run_check( $dns, '', 'shop@a.mail.example.com' );

		$this->assertSame( DNS_Check::FOUND, $results['dmarc']['status'] );
		$this->assertSame( '_dmarc.' . $expected, $results['dmarc']['name'] );
	}

	public function data_dmarc_records_of_parents(): array {
		$record = 'v=DMARC1; p=none';

		return array(
			'own record wins'                   => array(
				array(
					'a.mail.example.com' => $record,
					'example.com'        => $record,
				),
				'a.mail.example.com',
			),
			'only a parent in between'          => array( array( 'mail.example.com' => $record ), 'mail.example.com' ),
			'the topmost parent wins'           => array(
				array(
					'mail.example.com' => $record,
					'example.com'      => $record,
				),
				'example.com',
			),
			'psd=n ends the walk'               => array(
				array(
					'mail.example.com' => $record . '; psd=n',
					'example.com'      => $record,
				),
				'mail.example.com',
			),
			'record directly below psd=y'       => array(
				array(
					'mail.example.com' => $record,
					'example.com'      => $record . '; psd=y;',
				),
				'mail.example.com',
			),
			'psd=y covers a domain without one' => array( array( 'example.com' => $record . '; psd=y' ), 'example.com' ),
			'several records are ignored'       => array(
				array(
					'mail.example.com' => $record,
					'example.com'      => array( $record, 'v=DMARC1; p=reject' ),
				),
				'mail.example.com',
			),
		);
	}

	public function test_dmarc_is_never_looked_up_at_the_top_level_domain() {
		$check   = new Fake_DNS_Check();
		$results = array_column( $check->run( 'shop@mail.example.com' ), null, 'check' );

		$this->assertNotContains( 'TXT _dmarc.com', $check->lookups );
		$this->assertSame( '_dmarc.mail.example.com', $results['dmarc']['name'] );
	}

	/**
	 * @dataProvider data_pasted_selectors
	 */
	public function test_a_pasted_dkim_host_name_is_cut_to_the_selector( string $selector ) {
		$results = $this->run_check( array( 'TXT mail._domainkey.example.com' => array( 'p=MIGf' ) ), $selector );

		$this->assertSame( DNS_Check::FOUND, $results['dkim']['status'] );
		$this->assertSame( 'mail._domainkey.example.com', $results['dkim']['name'] );
	}

	public function data_pasted_selectors(): array {
		return array(
			'selector'       => array( ' mail ' ),
			'host'           => array( 'mail._domainkey' ),
			'full host name' => array( 'mail._domainkey.example.com' ),
			'final dot'      => array( 'mail._DomainKey.example.com.' ),
		);
	}

	public function test_a_missing_record_names_where_it_belongs() {
		$results = $this->run_check( array(), 'mail' );

		$this->assertStringContainsString( 'mail._domainkey.example.com', $results['dkim']['message'] );
		$this->assertStringContainsString( '_dmarc.example.com', $results['dmarc']['hint'] );
	}

	public function test_records_that_receivers_ignore_are_missing() {
		$results = $this->run_check(
			array(
				'TXT example.com'        => array( ' v=spf1 ~all' ),
				'TXT _dmarc.example.com' => array( 'v=dmarc1; p=none' ),
			)
		);

		$this->assertSame( DNS_Check::MISSING, $results['spf']['status'] );
		$this->assertSame( DNS_Check::MISSING, $results['dmarc']['status'] );
	}

	/**
	 * @dataProvider data_dkim_records
	 */
	public function test_only_dkim_keys_count_as_dkim( string $record, string $status ) {
		$results = $this->run_check( array( 'TXT mail._domainkey.example.com' => array( $record ) ), 'mail' );

		$this->assertSame( $status, $results['dkim']['status'] );
	}

	public function data_dkim_records(): array {
		return array(
			'with a version'     => array( 'v=DKIM1; k=rsa; p=MIGf', DNS_Check::FOUND ),
			'spaces'             => array( 'v = DKIM1 ; p = MIGf', DNS_Check::FOUND ),
			'without a version'  => array( 'k=rsa; p=MIGf', DNS_Check::FOUND ),
			'only the key'       => array( 'p=MIGf', DNS_Check::FOUND ),
			'wildcard DMARC'     => array( 'v=DMARC1; p=reject', DNS_Check::MISSING ),
			'wildcard SPF'       => array( 'v=spf1 ?all', DNS_Check::MISSING ),
			'other DKIM version' => array( 'v=DKIM2; p=MIGf', DNS_Check::MISSING ),
		);
	}

	public function test_control_characters_are_removed_from_records() {
		$results = $this->run_check( array( 'TXT example.com' => array( "v=spf1 \x1b[2J\x07-all\xff" ) ) );

		$this->assertSame( 'v=spf1 [2J-all', $results['spf']['record'] );
	}

	public function test_a_failed_dmarc_lookup_of_a_parent_is_unknown() {
		$results = $this->run_check( array( 'TXT _dmarc.example.com' => null ), '', 'shop@mail.example.com' );

		$this->assertSame( DNS_Check::UNKNOWN, $results['dmarc']['status'] );
	}

	public function test_several_dmarc_records_on_a_parent_are_not_valid() {
		$records = array( 'TXT _dmarc.example.com' => array( 'v=DMARC1; p=none', 'v=DMARC1; p=reject' ) );
		$results = $this->run_check( $records, '', 'shop@mail.example.com' );

		$this->assertSame( DNS_Check::INVALID, $results['dmarc']['status'] );
		$this->assertStringContainsString( 'example.com has more than one', $results['dmarc']['message'] );
	}

	public function test_a_subdomain_does_not_use_the_spf_record_of_its_parent() {
		$records = array( 'TXT example.com' => array( 'v=spf1 mx ~all' ) );
		$results = $this->run_check( $records, '', 'shop@mail.eu.example.com' );

		$this->assertSame( DNS_Check::MISSING, $results['spf']['status'] );
		$this->assertSame( 'mail.eu.example.com', $results['spf']['name'] );
		$this->assertStringContainsString( 'The record of example.com does not cover it', $results['spf']['message'] );
		$this->assertNotSame( '', $results['spf']['hint'] );
	}

	public function test_spf_is_never_looked_up_at_the_top_level_domain() {
		$check = new Fake_DNS_Check();
		$check->run( 'shop@mail.example.com' );

		$this->assertContains( 'TXT example.com', $check->lookups );
		$this->assertNotContains( 'TXT com', $check->lookups );
	}

	/**
	 * @dataProvider data_local_from_addresses
	 */
	public function test_a_local_domain_is_an_error_without_lookups( string $from ) {
		$check  = new Fake_DNS_Check();
		$result = $check->run( $from );

		$this->assertWPError( $result );
		$this->assertSame( 'smtp_dns_local_domain', $result->get_error_code() );
		$this->assertSame( array(), $check->lookups );
	}

	public function data_local_from_addresses(): array {
		return array(
			'IP address' => array( 'wordpress@127.0.0.1' ),
			'.local'     => array( 'wordpress@shop.local' ),
			'.test'      => array( 'wordpress@Shop.TEST' ),
			'.lan'       => array( 'wordpress@shop.lan' ),
			'home.arpa'  => array( 'wordpress@shop.home.arpa' ),
			'.localhost' => array( 'wordpress@shop.localhost' ),
		);
	}

	public function test_the_domain_is_lower_case() {
		$this->assertSame( 'example.com', DNS_Check::get_domain( 'Shop@Example.COM' ) );
	}

	public function test_an_invalid_from_address_is_an_error() {
		$result = ( new Fake_DNS_Check() )->run( 'wordpress@localhost' );

		$this->assertWPError( $result );
		$this->assertSame( 'smtp_dns_invalid_from', $result->get_error_code() );
	}

	/**
	 * @dataProvider data_invalid_selectors
	 */
	public function test_an_invalid_selector_is_an_error( string $selector ) {
		$check  = new Fake_DNS_Check();
		$result = $check->run( 'shop@example.com', $selector );

		$this->assertWPError( $result );
		$this->assertSame( 'smtp_dns_invalid_selector', $result->get_error_code() );
		$this->assertSame( array(), $check->lookups );
	}

	public function data_invalid_selectors(): array {
		return array(
			'space'      => array( 'a b' ),
			'slash'      => array( 'a/b' ),
			'empty part' => array( 'a..b' ),
			'line break' => array( "mail\nx" ),
			'too long'   => array( str_repeat( 'a', 64 ) ),
		);
	}

	public function test_disabled_dns_functions_are_an_error() {
		$check            = new Fake_DNS_Check();
		$check->available = false;
		$result           = $check->run( 'shop@example.com' );

		$this->assertWPError( $result );
		$this->assertSame( 'smtp_dns_unavailable', $result->get_error_code() );
	}

	public function test_the_from_address_of_the_default_connection_is_the_one_wordpress_uses() {
		add_filter(
			'wp_mail_from',
			static function () {
				return 'shop@example.net';
			}
		);

		$this->assertSame( 'shop@example.net', DNS_Check::get_from_email( new Settings( new Provider_Registry(), new Credentials() ) ) );
	}

	public function test_the_from_address_of_another_connection_is_its_own() {
		add_filter(
			'wp_mail_from',
			static function () {
				return 'default@example.net';
			}
		);

		$registry    = new Provider_Registry();
		$credentials = new Credentials();
		$connections = new Connections( $registry, $credentials, new Settings( $registry, $credentials ) );
		Connections::store_settings(
			'shop',
			array(
				'host'       => 'smtp.example.org',
				'auth'       => false,
				'from_email' => 'shop@example.org',
			)
		);

		$this->assertSame( 'shop@example.org', DNS_Check::get_from_email( $connections->get_settings( 'shop' ) ) );
	}

	public function test_an_incomplete_connection_uses_the_from_address_of_the_default_one() {
		add_filter(
			'wp_mail_from',
			static function () {
				return 'default@example.net';
			}
		);

		$registry    = new Provider_Registry();
		$credentials = new Credentials();
		$connections = new Connections( $registry, $credentials, new Settings( $registry, $credentials ) );
		Connections::store_settings( 'shop', array( 'from_email' => 'shop@example.org' ) );

		$this->assertSame( 'default@example.net', DNS_Check::get_from_email( $connections->get_settings( 'shop' ) ) );
	}

	public function test_the_real_lookup_asks_for_the_full_name_and_the_right_type() {
		Fake_DNS_Function::$answer  = array();
		Fake_DNS_Function::$warning = '';
		Fake_DNS_Function::$calls   = array();

		( new DNS_Check() )->run( 'info@example.com', 'mail' );

		// The final dot keeps the search domain of the server out.
		$this->assertContains( array( 'mail._domainkey.example.com.', DNS_TXT ), Fake_DNS_Function::$calls );
		$this->assertContains( array( 'mail._domainkey.example.com.', DNS_CNAME ), Fake_DNS_Function::$calls );
	}

	public function test_no_new_lookup_starts_after_the_time_limit() {
		$dns          = new Fake_DNS_Check( array( 'TXT example.com' => null ) );
		$dns->seconds = DNS_Check::TIME_LIMIT;
		$results      = $dns->run( 'shop@example.com', 'mail' );

		$this->assertSame( array( 'TXT example.com' ), $dns->lookups );
		$this->assertSame( array_fill( 0, 3, DNS_Check::UNKNOWN ), wp_list_pluck( $results, 'status' ) );
	}

	public function test_a_quick_failure_does_not_stop_the_other_checks() {
		$results = $this->run_check(
			array(
				'TXT example.com'        => null,
				'TXT _dmarc.example.com' => array( 'v=DMARC1; p=none' ),
			)
		);

		$this->assertSame( DNS_Check::UNKNOWN, $results['spf']['status'] );
		$this->assertSame( DNS_Check::FOUND, $results['dmarc']['status'] );
	}

	public function test_every_run_has_its_own_time_limit() {
		$dns          = new Fake_DNS_Check( array( 'TXT example.com' => array( 'v=spf1 ~all' ) ) );
		$dns->seconds = DNS_Check::TIME_LIMIT;

		$dns->run( 'shop@example.com' );
		$this->assertSame( DNS_Check::FOUND, $dns->run( 'shop@example.com' )[0]['status'] );
	}

	/**
	 * @dataProvider data_dkim_case
	 */
	public function test_dkim_tags_are_case_sensitive( string $record, string $status ) {
		$results = $this->run_check( array( 'TXT mail._domainkey.example.com' => array( $record ) ), 'mail' );

		$this->assertSame( $status, $results['dkim']['status'] );
	}

	public function data_dkim_case(): array {
		return array(
			'version in lower case' => array( 'v=dkim1; p=MIGf', DNS_Check::MISSING ),
			'key tag in upper case' => array( 'v=DKIM1; P=MIGf', DNS_Check::MISSING ),
			'wildcard DMARC record' => array( 'V=DMARC1; p=none', DNS_Check::MISSING ),
		);
	}

	public function test_the_dkim_result_names_the_host() {
		$results = $this->run_check( array( 'TXT mail._domainkey.example.com' => array( 'p=MIGf' ) ), 'mail._domainkey.example.org' );

		$this->assertStringContainsString( 'mail._domainkey.example.com', $results['dkim']['message'] );
	}

	/**
	 * @dataProvider data_real_lookups
	 */
	public function test_an_empty_answer_with_a_warning_is_a_failed_lookup( $answer, string $warning, string $status ) {
		Fake_DNS_Function::$answer  = $answer;
		Fake_DNS_Function::$warning = $warning;

		$results = ( new DNS_Check() )->run( 'info@example.com', 'mail' );

		$this->assertSame( array( $status, $status, $status ), wp_list_pluck( $results, 'status' ) );
	}

	public function data_real_lookups(): array {
		return array(
			'no records'       => array( array(), '', DNS_Check::MISSING ),
			'empty, a warning' => array( array(), 'Lookups do not work here.', DNS_Check::UNKNOWN ),
			'failed'           => array( false, 'A temporary server error occurred.', DNS_Check::UNKNOWN ),
		);
	}

	public function test_every_status_has_a_label() {
		$statuses = array( DNS_Check::FOUND, DNS_Check::MISSING, DNS_Check::INVALID, DNS_Check::UNKNOWN );

		$this->assertCount( 4, array_unique( array_map( array( DNS_Check::class, 'get_status_label' ), $statuses ) ) );
	}
}
