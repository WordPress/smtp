<?php
/**
 * Tests for the Field_Renderer class.
 *
 * @package smtp
 */

use WordPress\SMTP\Admin\Field_Renderer;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Traits\With_Described_Fields;

class Field_Renderer_Tests extends WP_UnitTestCase {
	use With_Described_Fields;

	private function render( array $field, array $args = array(), string $key = 'sample' ): string {
		$field = array_merge(
			array(
				'label'          => 'Sample',
				'type'           => 'text',
				'default'        => '',
				'options'        => array(),
				'description'    => '',
				'constant'       => '',
				'max'            => 0,
				'section'        => 'connection',
				'parent'         => '',
				'enabled_by'     => '',
				'disabled_by'    => '',
				'checkbox_label' => '',
			),
			$field
		);

		ob_start();
		Field_Renderer::render( $key, $field, new Settings( new Provider_Registry(), new Credentials() ), 'smtp_settings[' . $key . ']', $args );

		return ob_get_clean();
	}

	private function define_constant(): string {
		if ( ! defined( 'SMTP_TESTS_RENDERER_LOCKED' ) ) {
			define( 'SMTP_TESTS_RENDERER_LOCKED', 'locked-value' );
		}

		return 'SMTP_TESTS_RENDERER_LOCKED';
	}

	public function test_the_saved_password_note_is_appended_to_the_description_and_linked() {
		( new Credentials() )->set( 'sample', 'top-secret-password' );

		$html = $this->render(
			array(
				'type'        => 'password',
				'description' => 'Use an app password.',
			)
		);

		$this->assertMatchesRegularExpression( '/id="smtp-sample"[^>]*aria-describedby="smtp-sample-description"/s', $html );
		$this->assertStringContainsString( 'id="smtp-sample-description">Use an app password. A password is saved.', $html );
		$this->assertStringNotContainsString( 'placeholder=', $html );
		$this->assertStringNotContainsString( 'top-secret-password', $html );
		$this->assert_descriptions_resolve( $html );
	}

	public function test_a_saved_password_field_is_filled_with_dots_without_a_value() {
		( new Credentials() )->set( 'sample', 'top-secret-password' );

		$html = $this->render( array( 'type' => 'password' ) );

		$this->assertMatchesRegularExpression( '/id="smtp-sample"[^>]*value=""[^>]*data-smtp-saved-secret style="background-image: url\(&quot;data:image\/svg\+xml,/s', $html );
		$this->assertStringNotContainsString( 'placeholder=', $html );
		$this->assertStringNotContainsString( 'top-secret-password', $html );
	}

	public function test_an_empty_password_shows_no_dots() {
		$html = $this->render( array( 'type' => 'password' ) );

		$this->assertStringNotContainsString( 'data-smtp-saved-secret', $html );
	}

	public function test_a_locked_password_is_described_by_the_constant_note() {
		( new Credentials() )->set( 'sample', 'top-secret-password' );

		$html = $this->render(
			array(
				'type'     => 'password',
				'constant' => $this->define_constant(),
			)
		);

		$this->assertMatchesRegularExpression( '/id="smtp-sample"[^>]*disabled=\'disabled\'[^>]*aria-describedby="smtp-sample-description"/s', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-sample-description">\s*Defined by the/', $html );
		$this->assertStringNotContainsString( 'A password is saved.', $html );
		$this->assertStringNotContainsString( 'remove_secrets', $html );
		$this->assertStringNotContainsString( 'data-smtp-saved-secret', $html );
		$this->assertStringNotContainsString( 'locked-value', $html );
	}

	public function test_a_select_is_linked_to_its_description() {
		$html = $this->render(
			array(
				'type'        => 'select',
				'options'     => array( 'tls' => 'TLS' ),
				'description' => 'Pick one.',
			)
		);

		$this->assertMatchesRegularExpression( '/<select id="smtp-sample"[^>]*aria-describedby="smtp-sample-description"/', $html );
		$this->assert_descriptions_resolve( $html );
	}

	public function test_a_field_without_a_description_is_not_described() {
		$html = $this->render(
			array(
				'type'    => 'select',
				'options' => array( 'tls' => 'TLS' ),
			)
		);

		$this->assertStringNotContainsString( 'aria-describedby', $html );
		$this->assertStringNotContainsString( 'smtp-sample-description', $html );
	}

	public function test_a_checkbox_keeps_its_description_in_the_label_only() {
		$html = $this->render(
			array(
				'type'        => 'checkbox',
				'description' => 'Turn it on.',
			)
		);

		$this->assertMatchesRegularExpression( '#<label for="smtp-sample">\s*<input[^>]*/>\s*Turn it on\.\s*</label>#', $html );
		$this->assertStringNotContainsString( 'aria-describedby', $html );
		$this->assertStringNotContainsString( 'class="description"', $html );
	}

	public function test_a_locked_checkbox_is_described_by_the_constant_note() {
		$html = $this->render(
			array(
				'type'        => 'checkbox',
				'description' => 'Turn it on.',
				'constant'    => $this->define_constant(),
			)
		);

		$this->assertMatchesRegularExpression( '/id="smtp-sample"[^>]*aria-describedby="smtp-sample-description"/', $html );
		$this->assert_descriptions_resolve( $html );
	}

	public function test_the_description_id_follows_the_field_id() {
		$html = $this->render(
			array( 'description' => 'Help.' ),
			array(
				'id'       => 'smtp-other-sample',
				'provider' => 'other',
				'inactive' => true,
			)
		);

		$this->assertStringContainsString( 'aria-describedby="smtp-other-sample-description"', $html );
		$this->assert_descriptions_resolve( $html );
	}

	public function test_dependencies_point_at_the_field_of_the_same_provider() {
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['acme'] = array(
					'label'     => 'Acme',
					'fields'    => array(
						'auth'     => array(
							'label' => 'Auth',
							'type'  => 'checkbox',
						),
						'username' => array(
							'label'      => 'User',
							'enabled_by' => 'auth',
						),
						'token'    => array(
							'label'       => 'Token',
							'disabled_by' => 'auth',
						),
					),
					'configure' => '__return_null',
				);

				return $providers;
			}
		);

		// The selected provider gets the plain IDs, a repeated key of the other one is prefixed.
		update_option( Settings::OPTION, array( 'provider' => 'smtp' ) );
		$html = $this->render_provider_rows();

		$this->assertStringContainsString( 'data-smtp-enabled-by="smtp-auth"', $html['smtp username'] );
		$this->assertStringContainsString( 'data-smtp-enabled-by="smtp-acme-auth"', $html['acme username'] );
		$this->assertStringContainsString( 'data-smtp-disabled-by="smtp-acme-auth"', $html['acme token'] );

		update_option( Settings::OPTION, array( 'provider' => 'acme' ) );
		$html = $this->render_provider_rows();

		$this->assertStringContainsString( 'data-smtp-enabled-by="smtp-auth"', $html['acme username'] );
		$this->assertStringContainsString( 'data-smtp-enabled-by="smtp-smtp-auth"', $html['smtp username'] );
		$this->assertStringContainsString( 'data-smtp-enabled-by="smtp-smtp-auth"', $html['smtp password'] );
	}

	private function render_provider_rows(): array {
		$registry = new Provider_Registry();
		$settings = new Settings( $registry, new Credentials() );
		$html     = array();

		foreach ( Field_Renderer::get_provider_field_rows( $settings, $registry ) as $row ) {
			$html[ $row['provider'] . ' ' . $row['key'] ] = $this->render( $row['field'], array( 'id' => $row['id'] ), $row['key'] );
		}

		return $html;
	}

	public function test_the_limits_checkbox_is_linked_to_its_description() {
		ob_start();
		Field_Renderer::render_limits_toggle( new Settings( new Provider_Registry(), new Credentials() ) );
		$html = ob_get_clean();

		$this->assertMatchesRegularExpression( '/id="smtp-customize-limits"[^>]*aria-describedby="smtp-customize-limits-description"/', $html );
		$this->assert_descriptions_resolve( $html );
	}
}
