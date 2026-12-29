<?php
/**
 * Class WordPress\SMTP\DNS_Check
 *
 * @package smtp
 */

namespace WordPress\SMTP;

use WP_Error;

/**
 * Checks the SPF, DKIM and DMARC records of the domain that sends the email.
 *
 * Only does DNS lookups: it changes nothing and makes no HTTP requests. The Test tab and
 * `wp smtp doctor` both use it, so they always give the same answer.
 *
 * @since 1.4.0
 */
class DNS_Check {

	/**
	 * The record is published. Its content is not checked.
	 *
	 * @since 1.4.0
	 */
	const FOUND = 'found';

	/**
	 * There is no record.
	 *
	 * @since 1.4.0
	 */
	const MISSING = 'missing';

	/**
	 * There is a record, but receivers can not use it.
	 *
	 * @since 1.4.0
	 */
	const INVALID = 'invalid';

	/**
	 * The record could not be checked, which says nothing about the domain.
	 *
	 * @since 1.4.0
	 */
	const UNKNOWN = 'unknown';

	/**
	 * Maximum number of CNAME records to follow.
	 *
	 * @since 1.4.0
	 */
	const MAX_CNAME_HOPS = 5;

	/**
	 * Seconds after which no new lookup starts.
	 *
	 * PHP can not stop a lookup that has started. With a DNS server that does not answer, one lookup
	 * takes 10 to 20 seconds, so the whole check still ends before most servers stop the request.
	 *
	 * @since 1.4.0
	 */
	const TIME_LIMIT = 5;

	/**
	 * Time when the check started, in seconds.
	 *
	 * @since 1.4.0
	 * @var float
	 */
	private $started = 0.0;

	/**
	 * Checks the records for a From address.
	 *
	 * @since 1.4.0
	 *
	 * @param string $from_email    From address.
	 * @param string $dkim_selector Optional. DKIM selector. Default empty, which does not check DKIM.
	 * @return array[]|WP_Error Results with the keys `check`, `name` (DNS name), `status` (one of the
	 *                          constants), `message`, `record` (the SPF or DMARC record that was
	 *                          found, never the DKIM key) and `hint`, or an error when nothing can be checked.
	 */
	public function run( string $from_email, string $dkim_selector = '' ) {
		if ( ! is_email( $from_email ) ) {
			return new WP_Error(
				'smtp_dns_invalid_from',
				/* translators: %s: email address */
				sprintf( __( '"%s" is not a valid From address, so there is no domain to check.', 'smtp' ), $from_email )
			);
		}

		$domain = self::get_domain( $from_email );

		if ( self::is_local( $domain ) ) {
			return new WP_Error(
				'smtp_dns_local_domain',
				/* translators: %s: domain name */
				sprintf( __( '"%s" is a local name or an IP address, so it has no public DNS records to check.', 'smtp' ), $domain )
			);
		}

		// Email services often show the whole host name, such as mail._domainkey.example.com.
		$dkim_selector = (string) preg_replace( '/\._domainkey(\..*)?$/i', '', trim( $dkim_selector ) );

		if ( '' !== $dkim_selector && ! self::is_selector( $dkim_selector ) ) {
			return new WP_Error( 'smtp_dns_invalid_selector', __( 'The DKIM selector is not valid. It can contain letters, numbers, dots, hyphens and underscores.', 'smtp' ) );
		}

		if ( ! $this->is_available() ) {
			return new WP_Error( 'smtp_dns_unavailable', __( 'This server can not look up DNS records, because the PHP function dns_get_record() is not available.', 'smtp' ) );
		}

		$this->started = $this->get_time();

		return array(
			$this->check_spf( $domain ),
			$this->check_dkim( $domain, $dkim_selector ),
			$this->check_dmarc( $domain ),
		);
	}

	/**
	 * Returns the domain of an email address.
	 *
	 * @since 1.4.0
	 *
	 * @param string $email Valid email address.
	 * @return string Domain in lower case.
	 */
	public static function get_domain( string $email ): string {
		return strtolower( substr( (string) strrchr( $email, '@' ), 1 ) );
	}

	/**
	 * Returns the From address a connection sends with when an email does not set its own.
	 *
	 * For an extra connection this is its From email setting. When another plugin sets an address with
	 * the `wp_mail_from` filter, and the connection does not force its own, the email uses that one instead.
	 *
	 * @since 1.4.0
	 *
	 * @param Settings $settings Settings of the connection.
	 * @return string From address.
	 */
	public static function get_from_email( Settings $settings ): string {
		$default = Mailer::get_default_from_email();

		// A connection that is not configured sends through the default one.
		if ( Connections::DEFAULT_ID === $settings->get_connection_id() || ! $settings->is_configured() ) {
			/** This filter is documented in wp-includes/pluggable.php */
			return (string) apply_filters( 'wp_mail_from', $default ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		}

		// Outside of an email the filter answers for the default connection, so read the setting.
		$from_email = (string) $settings->get( 'from_email' );

		return is_email( $from_email ) ? $from_email : $default;
	}

	/**
	 * Returns the translated name of a status.
	 *
	 * @since 1.4.0
	 *
	 * @param string $status One of the status constants.
	 * @return string Name.
	 */
	public static function get_status_label( string $status ): string {
		$labels = array(
			self::FOUND   => __( 'Found', 'smtp' ),
			self::MISSING => __( 'Missing', 'smtp' ),
			self::INVALID => __( 'Not valid', 'smtp' ),
		);

		return $labels[ $status ] ?? __( 'Not checked', 'smtp' );
	}

	/**
	 * Returns whether DNS lookups are possible on this server.
	 *
	 * @since 1.4.0
	 *
	 * @return bool Whether lookups are possible.
	 */
	protected function is_available(): bool {
		return function_exists( 'dns_get_record' );
	}

	/**
	 * Returns the current time.
	 *
	 * @since 1.4.0
	 *
	 * @return float Time in seconds.
	 */
	protected function get_time(): float {
		return microtime( true );
	}

	/**
	 * Runs one DNS query, unless the check already takes too long.
	 *
	 * @since 1.4.0
	 *
	 * @param string $name Host name.
	 * @param string $type `TXT` or `CNAME`.
	 * @return string[]|null Record values, an empty array when there are none, or null when the record could not be looked up.
	 */
	private function lookup( string $name, string $type ): ?array {
		return $this->get_time() - $this->started < self::TIME_LIMIT ? $this->query( $name, $type ) : null;
	}

	/**
	 * Runs one DNS query.
	 *
	 * @since 1.4.0
	 *
	 * @param string $name Host name.
	 * @param string $type `TXT` or `CNAME`.
	 * @return string[]|null Record values, an empty array when there are none, or null when the lookup failed.
	 */
	protected function query( string $name, string $type ): ?array {
		// The final dot stops the server from adding its own search domain to the name.
		error_clear_last();
		$records = @dns_get_record( $name . '.', 'TXT' === $type ? DNS_TXT : DNS_CNAME ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed lookup is reported as unknown.

		// Some systems, such as WordPress Playground, return an empty list with a warning when lookups do not work.
		if ( ! is_array( $records ) || ( array() === $records && null !== error_get_last() ) ) {
			return null;
		}

		$key    = 'TXT' === $type ? 'txt' : 'target';
		$values = array();
		foreach ( $records as $record ) {
			if ( isset( $record['type'], $record[ $key ] ) && $type === $record['type'] ) {
				$values[] = (string) $record[ $key ];
			}
		}

		return $values;
	}

	/**
	 * Checks the SPF record.
	 *
	 * @since 1.4.0
	 *
	 * @param string $domain Domain.
	 * @return array Result.
	 */
	private function check_spf( string $domain ): array {
		$records = $this->get_records( $domain, '/^v=spf1( |$)/i' );

		if ( null === $records ) {
			return $this->get_failed_result( 'spf', $domain );
		}

		if ( array() === $records ) {
			$parent = $this->get_parent_with_spf( $domain );

			return self::get_result(
				'spf',
				$domain,
				self::MISSING,
				'' === $parent
					? __( 'The domain has no SPF record, which lists the servers that may send its email.', 'smtp' )
					/* translators: 1: subdomain, 2: parent domain */
					: sprintf( __( '%1$s has no SPF record. The record of %2$s does not cover it, because a subdomain needs its own SPF record.', 'smtp' ), $domain, $parent ),
				__( 'Publish the SPF record that your email service shows in its domain settings. If it does not show one, ask whether it uses its own domain for SPF. Only then can you leave this record out.', 'smtp' )
			);
		}

		if ( count( $records ) > 1 ) {
			return self::get_result(
				'spf',
				$domain,
				self::INVALID,
				__( 'The domain has more than one SPF record, so SPF fails for all of its email.', 'smtp' ),
				__( 'Merge them into one TXT record that starts with v=spf1.', 'smtp' )
			);
		}

		return self::get_result( 'spf', $domain, self::FOUND, __( 'The domain has an SPF record.', 'smtp' ), '', $records[0] );
	}

	/**
	 * Checks the DKIM key of a selector.
	 *
	 * @since 1.4.0
	 *
	 * @param string $domain   Domain.
	 * @param string $selector Selector, or an empty string when it is not known.
	 * @return array Result.
	 */
	private function check_dkim( string $domain, string $selector ): array {
		if ( '' === $selector ) {
			return self::get_result(
				'dkim',
				'',
				self::UNKNOWN,
				__( 'DKIM can only be checked with the selector of your email service.', 'smtp' ),
				__( 'Find the selector in the domain settings of your email service, or after s= in the DKIM-Signature header of an email you sent.', 'smtp' )
			);
		}

		$name = $selector . '._domainkey.' . $domain;

		// Tags are case-sensitive. A wildcard TXT record can answer with a DMARC record, which has a p tag too.
		$records = $this->get_records( $name, '/^(?!\s*[vV]\s*=(?!\s*DKIM1\s*(;|$))).*?(^|;)\s*p\s*=/s' );

		if ( null === $records ) {
			return $this->get_failed_result( 'dkim', $name );
		}

		if ( array() === $records ) {
			return self::get_result(
				'dkim',
				$name,
				self::MISSING,
				/* translators: %s: DNS name */
				sprintf( __( 'There is no DKIM key at %s.', 'smtp' ), $name ),
				__( 'Check the selector, and publish the DKIM record that your email service shows in its domain settings. If the DKIM-Signature header of your email shows another domain after d=, the key belongs to that domain.', 'smtp' )
			);
		}

		foreach ( $records as $record ) {
			// An empty key means that it was revoked.
			if ( preg_match( '/(^|;)\s*p\s*=\s*[^\s;]/', $record ) ) {
				/* translators: %s: DNS name */
				return self::get_result( 'dkim', $name, self::FOUND, sprintf( __( 'A DKIM key is published at %s.', 'smtp' ), $name ) );
			}
		}

		return self::get_result(
			'dkim',
			$name,
			self::INVALID,
			/* translators: %s: DNS name */
			sprintf( __( 'The DKIM key at %s is revoked, so signatures made with it fail.', 'smtp' ), $name ),
			__( 'Publish the current DKIM record that your email service shows in its domain settings.', 'smtp' )
		);
	}

	/**
	 * Checks the DMARC record. A subdomain without its own record uses the one of a parent domain.
	 *
	 * With records on several parents, the one with the fewest labels applies, unless a `psd` tag
	 * ends the walk earlier. See RFC 9989, sections 4.10 and 4.10.2. Unlike there, the top level
	 * domain is not looked up, because a site owner should publish a record of their own.
	 *
	 * @since 1.4.0
	 *
	 * @param string $domain Domain.
	 * @return array Result.
	 */
	private function check_dmarc( string $domain ): array {
		$name      = '';
		$record    = '';
		$duplicate = '';
		$below     = '';
		$parent    = $domain;

		do {
			$current = '_dmarc.' . $parent;
			$records = $this->get_records( $current, '/^[vV]\s*=\s*DMARC1\s*(;|$)/' );
			$psd     = '';

			if ( null === $records ) {
				return $this->get_failed_result( 'dmarc', $current );
			}

			if ( 1 === count( $records ) ) {
				$psd = preg_match( '/;\s*psd\s*=\s*([yn])\s*(;|$)/i', $records[0], $matches ) ? strtolower( $matches[1] ) : '';

				// The record directly below a public suffix (psd=y) comes before the one of the suffix.
				if ( 'y' === $psd && '' !== $name && $below === $name ) {
					break;
				}

				$name   = $current;
				$record = $records[0];
			} elseif ( array() !== $records && '' === $duplicate ) {
				$duplicate = $current;
			}

			// The walk ends at a psd tag, and a record of the domain itself always comes first.
			if ( '' !== $psd || ( $parent === $domain && array() !== $records ) ) {
				break;
			}

			$below  = $current;
			$parent = substr( (string) strstr( $parent, '.' ), 1 );
		} while ( false !== strpos( $parent, '.' ) );

		if ( '' === $name && '' !== $duplicate ) {
			return self::get_result(
				'dmarc',
				$duplicate,
				self::INVALID,
				/* translators: %s: domain name */
				sprintf( __( '%s has more than one DMARC record, so receivers ignore all of them.', 'smtp' ), substr( $duplicate, strlen( '_dmarc.' ) ) ),
				__( 'Keep one TXT record that starts with v=DMARC1.', 'smtp' )
			);
		}

		if ( '' === $name ) {
			return self::get_result(
				'dmarc',
				'_dmarc.' . $domain,
				self::MISSING,
				__( 'The domain has no DMARC record, which tells receivers what to do with email that fails SPF and DKIM.', 'smtp' ),
				/* translators: %s: DNS name */
				sprintf( __( 'Publish a TXT record named %s with the value "v=DMARC1; p=none". It does not block any email.', 'smtp' ), '_dmarc.' . $domain )
			);
		}

		$message = '_dmarc.' . $domain === $name
			? __( 'The domain has a DMARC record.', 'smtp' )
			/* translators: %s: domain name */
			: sprintf( __( 'The DMARC record of %s also covers this domain.', 'smtp' ), substr( $name, strlen( '_dmarc.' ) ) );

		return self::get_result( 'dmarc', $name, self::FOUND, $message, '', $record );
	}

	/**
	 * Looks up the TXT records of a name that match a pattern.
	 *
	 * DKIM keys are often published as a CNAME to the email service. Some DNS resolvers return the
	 * TXT record of the target, others return nothing, so the CNAME is followed here.
	 *
	 * @since 1.4.0
	 *
	 * @param string $name    Host name.
	 * @param string $pattern Regular expression the record must match.
	 * @return string[]|null Records, an empty array when there are none, or null when the lookup failed.
	 */
	private function get_records( string $name, string $pattern ): ?array {
		$records = $this->lookup( $name, 'TXT' );

		for ( $hop = 0; array() === $records && $hop < self::MAX_CNAME_HOPS; $hop++ ) {
			$targets = $this->lookup( $name, 'CNAME' );
			if ( null === $targets ) {
				return null;
			}
			if ( array() === $targets ) {
				break;
			}

			$name    = rtrim( $targets[0], '.' );
			$records = $this->lookup( $name, 'TXT' );
		}

		if ( null === $records ) {
			return null;
		}

		// Whoever owns the domain controls the text, so only printable ASCII reaches the terminal and the screen.
		return array_values( (array) preg_replace( '/[^\x20-\x7E]/', '', (array) preg_grep( $pattern, $records ) ) );
	}

	/**
	 * Returns the closest parent domain that has an SPF record. The top level domain is never looked up.
	 *
	 * @since 1.4.0
	 *
	 * @param string $domain Domain without an SPF record.
	 * @return string Parent domain, or an empty string when none has an SPF record.
	 */
	private function get_parent_with_spf( string $domain ): string {
		$parent = substr( (string) strstr( $domain, '.' ), 1 );

		while ( false !== strpos( $parent, '.' ) ) {
			if ( $this->get_records( $parent, '/^v=spf1( |$)/i' ) ) {
				return $parent;
			}

			$parent = substr( (string) strstr( $parent, '.' ), 1 );
		}

		return '';
	}

	/**
	 * Returns whether a domain is an IP address or a name that only exists in a local network.
	 *
	 * @since 1.4.0
	 *
	 * @param string $domain Domain.
	 * @return bool Whether it has no public DNS records.
	 */
	private static function is_local( string $domain ): bool {
		$tld = substr( (string) strrchr( '.' . $domain, '.' ), 1 );

		return false !== filter_var( $domain, FILTER_VALIDATE_IP ) || in_array( $tld, array( 'localhost', 'localdomain', 'local', 'lan', 'arpa', 'test', 'invalid', 'example', 'internal' ), true );
	}

	/**
	 * Returns whether a DKIM selector is valid. A selector can have several parts, separated by dots.
	 *
	 * @since 1.4.0
	 *
	 * @param string $selector Selector.
	 * @return bool Whether it is valid.
	 */
	private static function is_selector( string $selector ): bool {
		return strlen( $selector ) <= 100 && 1 === preg_match( '/^[a-z0-9_-]{1,63}(\.[a-z0-9_-]{1,63})*$/iD', $selector );
	}

	/**
	 * Builds the result of a lookup that failed.
	 *
	 * @since 1.4.0
	 *
	 * @param string $check Check.
	 * @param string $name  DNS name.
	 * @return array Result.
	 */
	private function get_failed_result( string $check, string $name ): array {
		return self::get_result(
			$check,
			$name,
			self::UNKNOWN,
			/* translators: %s: DNS name */
			sprintf( __( 'The DNS lookup of %s failed or took too long, so this record could not be checked.', 'smtp' ), $name ),
			__( 'Try again in a few minutes.', 'smtp' )
		);
	}

	/**
	 * Builds a result.
	 *
	 * @since 1.4.0
	 *
	 * @param string $check   Check.
	 * @param string $name    DNS name.
	 * @param string $status  One of the status constants.
	 * @param string $message What was found.
	 * @param string $hint    Optional. What to do.
	 * @param string $record  Optional. Value of the record.
	 * @return array Result.
	 */
	private static function get_result( string $check, string $name, string $status, string $message, string $hint = '', string $record = '' ): array {
		return array(
			'check'   => $check,
			'name'    => $name,
			'status'  => $status,
			'message' => $message,
			'record'  => $record,
			'hint'    => $hint,
		);
	}
}
