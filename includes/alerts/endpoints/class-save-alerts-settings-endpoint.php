<?php

namespace Gravity_Forms\Gravity_SMTP\Alerts\Endpoints;

use Gravity_Forms\Gravity_SMTP\Data_Store\Plugin_Opts_Data_Store;
use Gravity_Forms\Gravity_SMTP\Users\Roles;
use Gravity_Forms\Gravity_Tools\Endpoints\Endpoint;

class Save_Alerts_Settings_Endpoint extends Endpoint {

	const PARAM_SETTINGS = 'alerts_settings';

	const PARAM_ALERT_THRESHOLD_COUNT    = 'alert_threshold_count';
	const PARAM_ALERT_THRESHOLD_INTERVAL = 'alert_threshold_interval';

	const PARAM_NOTIFY_WHEN_EMAIL_FAILS = 'notify_when_email_sending_fails_enabled';

	const PARAM_SLACK_ALERTS_ENABLED = 'slack_alerts_enabled';
	const PARAM_SLACK_ALERTS         = 'slack_alerts';

	const PARAM_TWILIO_ALERTS_ENABLED = 'twilio_alerts_enabled';
	const PARAM_TWILIO_ALERTS         = 'twilio_alerts';

	const ACTION_NAME = 'save_alerts_settings';

	protected $minimum_cap = Roles::EDIT_ALERTS;

	/**
	 * @var Plugin_Opts_Data_Store
	 */
	protected $plugin_data_store;

	protected $required_params = array(
		self::PARAM_SETTINGS,
	);

	public function __construct( $plugin_data_store ) {
		$this->plugin_data_store = $plugin_data_store;
	}

	protected function get_nonce_name() {
		return self::ACTION_NAME;
	}

	public function handle() {
		if ( ! $this->validate() ) {
			wp_send_json_error( __( 'Missing required parameters.', 'gravitysmtp' ), 400 );
		}

		$settings = filter_input( INPUT_POST, self::PARAM_SETTINGS, FILTER_DEFAULT, FILTER_REQUIRE_ARRAY );

		// The response is the submitted settings only. The preserved values below must not go back to the user.
		$response = $settings;

		$settings = $this->preserve_hidden_channel_settings( $settings );
		$settings = $this->preserve_uneditable_channel_settings( $settings );

		$this->plugin_data_store->save( self::PARAM_SETTINGS, $settings );

		wp_send_json_success( $response );
	}

	/**
	 * Preserve channel items the user cannot view.
	 *
	 * Users without a channel's view capability receive blank items in the
	 * page configuration, and the settings form submits both channel lists.
	 * Without this, saving a visible channel would replace the stored items
	 * of a hidden channel with the blank ones. Preserved values are not
	 * merged into the response.
	 *
	 * @since 2.3.7
	 *
	 * @param array $settings the submitted alert settings.
	 *
	 * @return array
	 */
	protected function preserve_hidden_channel_settings( $settings ) {
		$stored = $this->plugin_data_store->get( self::PARAM_SETTINGS, 'config', array() );
		$stored = is_array( $stored ) ? $stored : array();

		if ( ! current_user_can( Roles::VIEW_ALERTS_SLACK_SETTINGS ) ) {
			$settings[ self::PARAM_SLACK_ALERTS ] = isset( $stored[ self::PARAM_SLACK_ALERTS ] ) ? $stored[ self::PARAM_SLACK_ALERTS ] : array();
		}

		if ( ! current_user_can( Roles::VIEW_ALERTS_TWILIO_SETTINGS ) ) {
			$settings[ self::PARAM_TWILIO_ALERTS ] = isset( $stored[ self::PARAM_TWILIO_ALERTS ] ) ? $stored[ self::PARAM_TWILIO_ALERTS ] : array();
		}

		return $settings;
	}

	/**
	 * Keep the stored settings of each channel that the user cannot edit.
	 *
	 * The edit alerts capability lets a user change the general alert settings. The enabled
	 * state and the items of a channel (webhook URLs, auth tokens, phone numbers) also need
	 * the edit capability of that channel. The form submits both channels on each save, so
	 * the submitted values of a channel are ignored when the user does not have its capability.
	 * Preserved values are not merged into the response.
	 *
	 * @since 2.3.7
	 *
	 * @param array $settings The submitted alert settings.
	 *
	 * @return array
	 */
	protected function preserve_uneditable_channel_settings( $settings ) {
		$stored = $this->plugin_data_store->get( self::PARAM_SETTINGS, 'config', array() );
		$stored = is_array( $stored ) ? $stored : array();

		$channels = array(
			Roles::EDIT_ALERTS_SLACK_SETTINGS  => array(
				self::PARAM_SLACK_ALERTS_ENABLED => 'false',
				self::PARAM_SLACK_ALERTS         => array(),
			),
			Roles::EDIT_ALERTS_TWILIO_SETTINGS => array(
				self::PARAM_TWILIO_ALERTS_ENABLED => 'false',
				self::PARAM_TWILIO_ALERTS         => array(),
			),
		);

		foreach ( $channels as $capability => $defaults ) {
			if ( current_user_can( $capability ) ) {
				continue;
			}

			foreach ( $defaults as $key => $default ) {
				$settings[ $key ] = isset( $stored[ $key ] ) ? $stored[ $key ] : $default;
			}
		}

		return $settings;
	}

}
