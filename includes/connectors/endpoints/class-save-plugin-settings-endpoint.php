<?php

namespace Gravity_Forms\Gravity_SMTP\Connectors\Endpoints;

use Gravity_Forms\Gravity_SMTP\Connectors\Connector_Service_Provider;
use Gravity_Forms\Gravity_SMTP\Email_Management\Email_Management_Service_Provider;
use Gravity_Forms\Gravity_SMTP\Gravity_SMTP;
use Gravity_Forms\Gravity_SMTP\Telemetry\Telemetry_Snapshot_Data;
use Gravity_Forms\Gravity_SMTP\Users\Roles;
use Gravity_Forms\Gravity_SMTP\Experimental_Features\Experiment_Features_Handler;
use Gravity_Forms\Gravity_Tools\Endpoints\Endpoint;
use Gravity_Forms\Gravity_Tools\License\License_Statuses;

class Save_Plugin_Settings_Endpoint extends Endpoint {

	const PARAM_SETTINGS      = 'settings';
	const PARAM_SETTING_KEY   = 'key';
	const PARAM_SETTING_VALUE = 'value';

	const PARAM_LICENSE_KEY                             = 'license_key';
	const PARAM_TEST_MODE                               = 'test_mode';
	const PARAM_EVENT_LOG_ENABLED                       = 'event_log_enabled';
	const PARAM_SAVE_EMAIL_BODY_ENABLED                 = 'save_email_body_enabled';
	const PARAM_SAVE_ATTACHMENTS_ENABLED                = 'save_attachments_enabled';
	const PARAM_DELETE_ATTACHMENTS_ENABLED              = 'delete_attachments_enabled';
	const PARAM_EVENT_LOG_RETENTION                     = 'event_log_retention';
	const PARAM_DEBUG_LOG_ENABLED                       = 'debug_log_enabled';
	const PARAM_DEBUG_LOG_RETENTION                     = 'debug_log_retention';
	const PARAM_USAGE_ANALYTICS                         = 'usage_analytics';
	const PARAM_PER_PAGE                                = 'activity_log_per_page';
	const PARAM_MAX_EVENT_RECORDS                       = 'max_event_records';
	const PARAM_NOTIFY_WHEN_EMAIL_SENDING_FAILS_ENABLED = 'notify_when_email_sending_fails_enabled';
	const PARAM_SLACK_ALERTS_ENABLED                    = 'slack_alerts_enabled';
	const PARAM_TWILIO_ALERTS_ENABLED                   = 'twilio_alerts_enabled';

	const PARAM_NOTIFICATIONS_EMAIL_DIGEST_ENABLED    = 'notifications_email_digest_enabled';
	const PARAM_NOTIFICATIONS_EMAIL_DIGEST_FREQUENCY  = 'notifications_email_digest_frequency';

	const PARAM_SETUP_WIZARD_SHOULD_DISPLAY = 'setup_wizard_should_display';

	/**
	 * Retention period, in days, used when event_log_retention has never been saved.
	 * Must match the "1 Week" default shown in Settings > Logging.
	 *
	 * @since 2.3.5
	 */
	const DEFAULT_EVENT_LOG_RETENTION = 7;

	/**
	 * Rows per page used when the per page setting is not set.
	 *
	 * @since 2.3.7
	 */
	const DEFAULT_PER_PAGE = 20;

	/**
	 * The largest page size a request can ask for.
	 *
	 * @since 2.3.7
	 */
	const MAX_PER_PAGE = 100;

	const ACTION_NAME = 'save_plugin_settings';

	protected $minimum_cap = Roles::EDIT_GENERAL_SETTINGS;

	/**
	 * @var Plugin_Opts_Data_Store;
	 */
	protected $data_store;

	/**
	 * @var License_API_Connector;
	 */
	protected $api_connector;

	protected $required_params = array();

	public function __construct( $data_store, $api_connector ) {
		$this->data_store    = $data_store;
		$this->api_connector = $api_connector;
	}

	protected function get_nonce_name() {
		return self::ACTION_NAME;
	}

	/**
	 * Limit a requested page size to what the server permits.
	 *
	 * The log and suppression grids take the page size from the request. Without a limit, a user
	 * who can view a grid can ask for all rows in one request.
	 *
	 * @since 2.3.7
	 *
	 * @param mixed $per_page The requested page size.
	 *
	 * @return int The page size to use.
	 */
	public static function sanitize_per_page( $per_page ) {
		$per_page   = (int) $per_page;
		$configured = (int) Gravity_SMTP::container()->get( Connector_Service_Provider::DATA_STORE_ROUTER )->get_plugin_setting( self::PARAM_PER_PAGE, self::DEFAULT_PER_PAGE );
		$configured = $configured < 1 ? self::DEFAULT_PER_PAGE : $configured;

		// The grids do not send a page size. Use the same size as the first page, which the server renders with the setting.
		if ( $per_page < 1 ) {
			return $configured;
		}

		// A site can set a page size above the limit with the per page setting. A request can still ask for that size.
		return min( $per_page, max( self::MAX_PER_PAGE, $configured ) );
	}

	public function handle() {
		if ( ! $this->validate() ) {
			wp_send_json_error( __( 'Request must contain either an array of values to update, or a key and value to update individually.', 'gravitysmtp' ), 400 );
		}

		$settings = filter_input( INPUT_POST, self::PARAM_SETTINGS, FILTER_DEFAULT, FILTER_REQUIRE_ARRAY );

		if ( ! empty( $settings ) ) {
			$this->handle_bulk_settings( $settings );
		} else {
			$this->handle_individual_setting();
		}
	}

	protected function handle_bulk_settings( $settings ) {
		$this->validate_setting_caps( array_keys( $settings ) );

		if ( isset( $settings[ self::PARAM_LICENSE_KEY ] ) ) {
			$settings[ self::PARAM_LICENSE_KEY ] = self::hash_license_key( $settings[ self::PARAM_LICENSE_KEY ], $this->data_store->get( self::PARAM_LICENSE_KEY ) );
		}

		// Save each submitted key individually so omitted settings are preserved.
		foreach ( $settings as $key => $value ) {
			$this->data_store->save( $key, $value );
		}

		// The response contains only the submitted settings.
		$data = $settings;

		if ( isset( $settings[ self::PARAM_LICENSE_KEY ] ) ) {
			$data = array_merge( $data, $this->handle_license_key( $settings[ self::PARAM_LICENSE_KEY ] ) );
		}

		wp_send_json_success( $data );
	}

	protected function handle_individual_setting() {
		$key   = htmlspecialchars( filter_input( INPUT_POST, self::PARAM_SETTING_KEY ) );
		$value = isset( $_POST[ self::PARAM_SETTING_VALUE ] ) ? $_POST[ self::PARAM_SETTING_VALUE ] : null;

		$this->validate_setting_caps( array( $key ) );

		if ( is_array( $value ) ) {
			$value = filter_input( INPUT_POST, self::PARAM_SETTING_VALUE, FILTER_DEFAULT, FILTER_REQUIRE_ARRAY );
		} else {
			$value = htmlspecialchars( $value );
		}

		switch ( $key ) {
			case self::PARAM_LICENSE_KEY:
				$value = self::hash_license_key( $value, $this->data_store->get( $key ) );
				$data  = $this->handle_license_key_setting( $key, $value );
				break;
			default:
				$this->data_store->save( $key, $value );
				$data = array( $key => $value );
				break;
		}

		do_action( 'gravitysmtp_save_plugin_setting', $key, $value );

		wp_send_json_success( $data );
	}

	/**
	 * Enforce the per-setting capability map for every key about to be written.
	 *
	 * The plugin exposes dedicated capabilities for each setting group (see
	 * Gravity_Forms\Gravity_SMTP\Users\Roles); the endpoint's minimum cap
	 * gates the endpoint itself. Each key must additionally be writable by
	 * its own capability, and unknown keys are rejected outright.
	 *
	 * @since 2.3.7
	 *
	 * @param array $keys setting keys about to be written.
	 *
	 * @return void
	 */
	protected function validate_setting_caps( $keys ) {
		$setting_caps = $this->get_setting_caps();

		foreach ( $keys as $key ) {
			if ( ! isset( $setting_caps[ $key ] ) ) {
				/* translators: %s: setting key */
				wp_send_json_error( sprintf( __( 'Unknown setting: %s', 'gravitysmtp' ), $key ), 400 );
			}

			if ( ! current_user_can( $setting_caps[ $key ] ) ) {
				wp_send_json_error( __( 'You do not have permission to update this setting.', 'gravitysmtp' ), 403 );
			}
		}
	}

	/**
	 * Map each writable setting key to the capability required to write it.
	 *
	 * Keys absent from this map are not writable through this endpoint. Add
	 * new settings here when they are introduced.
	 *
	 * @since 2.3.7
	 *
	 * @return array
	 */
	protected function get_setting_caps() {
		$caps = array(
			self::PARAM_LICENSE_KEY                              => Roles::EDIT_LICENSE_KEY,
			self::PARAM_TEST_MODE                               => Roles::EDIT_TEST_MODE,
			self::PARAM_EVENT_LOG_ENABLED                       => Roles::EDIT_EMAIL_LOG_SETTINGS,
			self::PARAM_SAVE_EMAIL_BODY_ENABLED                 => Roles::EDIT_EMAIL_LOG_SETTINGS,
			self::PARAM_SAVE_ATTACHMENTS_ENABLED                => Roles::EDIT_EMAIL_LOG_SETTINGS,
			self::PARAM_DELETE_ATTACHMENTS_ENABLED              => Roles::EDIT_EMAIL_LOG_SETTINGS,
			self::PARAM_EVENT_LOG_RETENTION                     => Roles::EDIT_EMAIL_LOG_SETTINGS,
			self::PARAM_MAX_EVENT_RECORDS                       => Roles::EDIT_EMAIL_LOG_SETTINGS,
			self::PARAM_DEBUG_LOG_ENABLED                       => Roles::EDIT_DEBUG_LOG_SETTINGS,
			self::PARAM_DEBUG_LOG_RETENTION                    => Roles::EDIT_DEBUG_LOG_SETTINGS,
			self::PARAM_USAGE_ANALYTICS                         => Roles::EDIT_USAGE_ANALYTICS,
			self::PARAM_PER_PAGE                                => Roles::EDIT_GENERAL_SETTINGS,
			self::PARAM_NOTIFY_WHEN_EMAIL_SENDING_FAILS_ENABLED => Roles::EDIT_ALERTS,
			self::PARAM_SLACK_ALERTS_ENABLED                    => Roles::EDIT_ALERTS_SLACK_SETTINGS,
			self::PARAM_TWILIO_ALERTS_ENABLED                   => Roles::EDIT_ALERTS_TWILIO_SETTINGS,
			self::PARAM_NOTIFICATIONS_EMAIL_DIGEST_ENABLED      => Roles::EDIT_NOTIFICATIONS_SETTINGS,
			self::PARAM_NOTIFICATIONS_EMAIL_DIGEST_FREQUENCY    => Roles::EDIT_NOTIFICATIONS_SETTINGS,
			self::PARAM_SETUP_WIZARD_SHOULD_DISPLAY             => Roles::EDIT_GENERAL_SETTINGS,
			Experiment_Features_Handler::ENABLED_EXPERIMENTS_PARAM => Roles::EDIT_EXPERIMENTAL_FEATURES,
			Telemetry_Snapshot_Data::METRIC_MIGRATIONS_RUN        => Roles::EDIT_GENERAL_SETTINGS,
			Save_Connector_Settings_Endpoint::SETTING_ENABLED_CONNECTOR => Roles::EDIT_INTEGRATIONS,
			Save_Connector_Settings_Endpoint::SETTING_PRIMARY_CONNECTOR => Roles::EDIT_INTEGRATIONS,
			Save_Connector_Settings_Endpoint::SETTING_BACKUP_CONNECTOR  => Roles::EDIT_INTEGRATIONS,
		);

		// Managed-email stopper settings are derived from the registered
		// email types (including additions via the gravitysmtp_managed_email_types
		// filter), so no keys or prefixes are duplicated here.
		$stopper = Gravity_SMTP::container()->get( Email_Management_Service_Provider::EMAIL_STOPPER );

		foreach ( $stopper->get_settings_info() as $category ) {
			foreach ( $category['items'] as $item ) {
				$caps[ $item['key'] ] = Roles::EDIT_EMAIL_MANAGEMENT_SETTINGS;
			}
		}

		return $caps;
	}

	protected function handle_license_key_setting( $key, $value ) {
		$this->data_store->save( $key, $value );
		$data = array( $key => $value );

		return array_merge( $data, $this->handle_license_key( $value ) );
	}

	protected function handle_license_key( $license_key ) {
		$key_is_empty = empty( $license_key );

		if ( $key_is_empty ) {
			return array( 'license_is_valid' => null );
		}

		$license_info = $this->api_connector->check_license( $license_key );

		return array( 'license_is_valid' => License_Statuses::VALID_KEY === $license_info->get_status() );
	}

	/**
	 * Hash a license key for storage. Gravity Forms stores and sends the MD5 hash, and the Gravity API accepts it.
	 *
	 * The settings screen and the setup wizard prefill the field with the stored hash or the Gravity Forms hash.
	 * A submitted value equal to one of those is already a hash and is kept as is.
	 *
	 * @since 2.3.5
	 *
	 * @param string $key    The submitted license key.
	 * @param string $stored The license key currently stored for Gravity SMTP.
	 *
	 * @return string The hash, or an empty string.
	 */
	public static function hash_license_key( $key, $stored = '' ) {
		$key = trim( (string) $key );

		if ( '' === $key || $key === trim( (string) $stored ) || $key === self::get_gforms_license_key_hash() ) {
			return $key;
		}

		return md5( $key );
	}

	/**
	 * Get the Gravity Forms license key hash, or an empty string when there is none.
	 *
	 * @since 2.3.5
	 *
	 * @return string
	 */
	public static function get_gforms_license_key_hash() {
		if ( defined( 'GF_LICENSE_KEY' ) && GF_LICENSE_KEY ) {
			return md5( GF_LICENSE_KEY );
		}

		$hash = (string) get_option( 'rg_gforms_key', '' );

		if ( '' === $hash && is_multisite() && ! is_main_site() ) {
			$hash = (string) get_network_option( null, 'rg_gforms_key', '' );
		}

		return $hash;
	}

	protected function validate() {
		if ( ! parent::validate() ) {
			return false;
		}

		if (
			! isset( $_REQUEST[ self::PARAM_SETTINGS ] ) &&
			( ! isset( $_REQUEST[ self::PARAM_SETTING_KEY ] ) || ! isset( $_REQUEST[ self::PARAM_SETTING_VALUE ] ) )
		) {
			return false;
		}

		return true;
	}

}
