<?php

namespace Gravity_Forms\Gravity_SMTP\Utils;

use Gravity_Forms\Gravity_SMTP\Logging\Debug\Debug_Logger;

class Attachments_Saver {

	/**
		 * @var Debug_Logger
		 */
	protected $logger;

	public function __construct( $logger ) {
		$this->logger = $logger;
	}

	public function save_attachments( $email_id, $attachments ) {
		$uploads_dir     = $this->get_uploads_dir_path( $email_id, $attachments );
		$new_attachments = array();

		if ( ! is_dir( $uploads_dir ) ) {
			/* translators: %1$s: directory path */
			$this->logger->log_debug( __METHOD__ . '(): ' . sprintf( __( 'Creating a new uploads directory at path: %1$s', 'gravitysmtp' ), $uploads_dir ) );
			mkdir( $uploads_dir, 0755, true );
		}

		foreach ( $attachments as $file_path ) {
			if ( ! file_exists( $file_path ) ) {
				/* translators: %1$s: file path */
				$this->logger->log_warning( __METHOD__ . '(): ' . sprintf( __( 'Could not locate file at path: %1$s', 'gravitysmtp' ), $file_path ) );
				continue;
			}

			if ( ! $this->is_allowed_attachment_source( $file_path ) ) {
				/* translators: %1$s: file path */
				$this->logger->log_warning( __METHOD__ . '(): ' . sprintf( __( 'Skipped attachment outside allowed directories at path: %1$s', 'gravitysmtp' ), $file_path ) );
				continue;
			}

			$file_name = basename( $file_path );

			if ( ! $this->has_allowed_extension( $file_name ) ) {
				/* translators: %1$s: file name */
				$this->logger->log_warning( __METHOD__ . '(): ' . sprintf( __( 'Skipped attachment with disallowed file extension: %1$s', 'gravitysmtp' ), $file_name ) );
				continue;
			}

			$contents  = file_get_contents( $file_path );
			$new_path  = sprintf( '%s%s', trailingslashit( $uploads_dir ), $file_name );

			/* translators: %1$s: file name, %2$s: new path */
			$this->logger->log_debug( __METHOD__ . '(): ' . sprintf( __( '%1$s being moved to new location: %2$s', 'gravitysmtp' ), $file_name, $new_path ) );

			file_put_contents( $new_path, $contents );

			$new_attachments[] = $new_path;
		}

		return $new_attachments;
	}

	public function get_saved_attachment( $email_id, $og_path ) {
		$file_basename = basename( $og_path );
		$uploads_dir   = $this->get_uploads_dir_path( $email_id, array( $og_path ) );

		return sprintf( '%s%s', trailingslashit( $uploads_dir ), $file_basename );
	}

	private function get_uploads_dir_path( $email_id, $attachments ) {
		$upload_base = wp_get_upload_dir()['basedir'];
		$uploads_dir = sprintf( '%s/gravitysmtp/attachments/%s/', untrailingslashit( $upload_base ), $email_id );

		/**
		 * Allows third-party code to modify where attachments are stored for a given upload.
		 *
		 * @param string $uploads_dir the current directory for uploading this file
		 * @param int    $email_id    the current email ID
		 * @param array  $attachments an array of attachment paths
		 */
		return apply_filters( 'gravitysmtp_attachment_uploads_dir_path', $uploads_dir, $email_id, $attachments );
	}

	/**
	 * Whether the real path of the attachment resolves inside one of the allowed
	 * source directories. Prevents attachment paths from reading (and copying
	 * to a web-accessible location) files outside the uploads tree, such as
	 * wp-config.php.
	 *
	 * @since 2.3.7
	 *
	 * @param string $file_path the stored attachment path.
	 *
	 * @return bool
	 */
	private function is_allowed_attachment_source( $file_path ) {
		$raw_path = realpath( $file_path );

		if ( false === $raw_path ) {
			return false;
		}

		// Normalize separators so the prefix comparison works on Windows as well.
		$real_path = wp_normalize_path( $raw_path );

		/**
		 * Allows third-party code to modify the directories attachment files may be read from.
		 *
		 * @param array  $allowed_dirs the allowed source directories (default: the uploads base directory)
		 * @param string $file_path    the attachment file path being checked
		 */
		$allowed_dirs = apply_filters( 'gravitysmtp_attachment_source_dirs', array( wp_get_upload_dir()['basedir'] ), $file_path );

		foreach ( (array) $allowed_dirs as $dir ) {
			$raw_dir = realpath( $dir );

			if ( false === $raw_dir ) {
				continue;
			}

			$real_dir = wp_normalize_path( $raw_dir );

			if ( 0 === strpos( $real_path, trailingslashit( $real_dir ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the attachment's file extension may be copied into the web-accessible
	 * attachment directory. Blocks executable extensions so a copied attachment
	 * cannot be executed on servers that run PHP inside uploads. Also blocks
	 * hidden files, which have a name that starts with a dot.
	 *
	 * @since 2.3.7
	 *
	 * @param string $file_name the attachment file name.
	 *
	 * @return bool
	 */
	private function has_allowed_extension( $file_name ) {
		// A hidden file such as .htaccess or .user.ini can change how the server runs code in the directory.
		if ( 0 === strpos( $file_name, '.' ) ) {
			return false;
		}

		/**
		 * Allows third-party code to modify the file extensions disallowed from being saved as attachments.
		 *
		 * @param array $disallowed the disallowed file extensions (without leading dots)
		 */
		$disallowed = array_map( 'strtolower', (array) apply_filters( 'gravitysmtp_disallowed_attachment_extensions', array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar' ) ) );

		// Check every dot-separated segment after the base name, not only the
		// final suffix: an intermediate .php segment (e.g. report.php.jpg) can
		// select the PHP handler on Apache AddHandler configurations.
		$segments = explode( '.', $file_name );
		array_shift( $segments );

		foreach ( $segments as $segment ) {
			if ( in_array( strtolower( $segment ), $disallowed, true ) ) {
				return false;
			}
		}

		return true;
	}
}
