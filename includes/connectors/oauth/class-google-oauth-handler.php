<?php

namespace Gravity_Forms\Gravity_SMTP\Connectors\Oauth;

class Google_Oauth_Handler extends Oauth_Callback_Handler {

	const STATE_NONCE_ACTION = 'gravitysmtp_google_oauth';

	const ERROR_TRANSIENT_PREFIX = 'gravitysmtp_google_oauth_error_';

	protected $namespace = 'google';

	protected $proxy_auth_path = 'auth/gmail';

	protected function get_token_url() {
		return 'https://oauth2.googleapis.com/token';
	}

	protected function get_token_request_body( $code ) {
		return array(
			'client_id'     => $this->get_client_id(),
			'client_secret' => $this->get_client_secret(),
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'redirect_uri'  => $this->get_return_url( 'settings', false ),
		);
	}

	public function get_refresh_url() {
		return esc_url( 'https://oauth2.googleapis.com/token' );
	}

	/**
	 * The legacy Gmail profile endpoint. It needs a mailbox scope such as gmail.readonly.
	 *
	 * @since 2.3.7
	 */
	const LEGACY_PROFILE_URL = 'https://gmail.googleapis.com/gmail/v1/users/me/profile';

	/**
	 * The OpenID Connect UserInfo endpoint. It needs the userinfo.email scope only.
	 *
	 * @since 2.3.7
	 */
	const USERINFO_URL = 'https://www.googleapis.com/oauth2/v3/userinfo';

	protected function get_token_check_url() {
		return self::USERINFO_URL;
	}

	/**
	 * Get the URLs that can prove the stored token is valid.
	 *
	 * New connections ask for gmail.send and userinfo.email only, so they use the UserInfo endpoint.
	 * A token from a connection made before 2.3.7 has gmail.readonly and no userinfo.email scope.
	 * The Gmail profile endpoint keeps those sites connected until the user connects again.
	 *
	 * @since 2.3.7
	 *
	 * @return string[]
	 */
	protected function get_token_check_urls() {
		return array( self::USERINFO_URL, self::LEGACY_PROFILE_URL );
	}

	public function get_connection_details() {
		$token = $this->data->get( 'access_token', $this->namespace );

		// Each endpoint names the address field differently.
		$email_keys = array(
			self::USERINFO_URL       => 'email',
			self::LEGACY_PROFILE_URL => 'emailAddress',
		);

		foreach ( $email_keys as $url => $key ) {
			$response = wp_remote_get( $url, array( 'headers' => $this->get_auth_headers( $token ) ) );

			if ( (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
				continue;
			}

			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( ! empty( $body[ $key ] ) ) {
				return array(
					'email' => $body[ $key ],
				);
			}
		}

		return array(
			'email' => __( 'Unable to retrieve associated email.', 'gravitysmtp' ),
		);
	}

}
