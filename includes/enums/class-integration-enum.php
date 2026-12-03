<?php

namespace Gravity_Forms\Gravity_SMTP\Enums;

class Integration_Enum {

	/**
	 * Get the title for a given service key.
	 *
	 * @param string $service
	 *
	 * @return string
	 */
	public static function title( $service ) {
		// The keys are the connector names. Some old log rows have the other keys.
		$titles = array(
			'amazon'        => 'Amazon SES',
			'amazon-ses'    => 'Amazon SES',
			'brevo'         => 'Brevo',
			'cloudflare'    => 'Cloudflare',
			'generic'       => 'Custom SMTP',
			'elastic_email' => 'Elastic Email',
			'emailit'       => 'Emailit',
			'google'        => 'Google',
			'mailchimp'     => 'Mailchimp',
			'mailersend'    => 'MailerSend',
			'mailgun'       => 'Mailgun',
			'mailjet'       => 'Mailjet',
			'mailtrap'      => 'Mailtrap',
			'mandrill'      => 'Mandrill',
			'microsoft'     => 'Microsoft',
			'outlook'       => 'Outlook',
			'phpmail'       => 'PHP Mail',
			'postmark'      => 'Postmark',
			'resend'        => 'Resend',
			'sendgrid'      => 'SendGrid',
			'smtp2go'       => 'SMTP2GO',
			'smtpcom'       => 'SMTP.com',
			'sparkpost'     => 'SparkPost',
			'zoho'          => 'Zoho Mail',
			'zoho-mail'     => 'Zoho Mail',
			'wp_mail'       => 'WordPress',
		);

		// An unknown service shows its key, so the text is not empty.
		return isset( $titles[ $service ] ) ? $titles[ $service ] : (string) $service;
	}

	/**
	 * Get the svg title for the grid cell of an integration.
	 *
	 * @param string $service
	 *
	 * @return string
	 */
	public static function svg_title( $service ) {
		/* translators: 1: the name of the integration (only used if $service does not equal 'wp_mail'). */
		return $service == 'wp_mail' ? esc_html__( 'The default WordPress mailer was used to send this email', 'gravitysmtp' ) : sprintf( esc_html__( 'The %1$s integration was used to send this email', 'gravitysmtp' ), self::title( $service ) );
	}

}
