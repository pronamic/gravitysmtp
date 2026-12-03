<?php

namespace Gravity_Forms\Gravity_SMTP\Models;

use Gravity_Forms\Gravity_SMTP\Connectors\Endpoints\Save_Plugin_Settings_Endpoint;
use Gravity_Forms\Gravity_SMTP\Data_Store\Data_Store_Router;
use Gravity_Forms\Gravity_SMTP\Models\Hydrators\Hydrator_Factory;
use Gravity_Forms\Gravity_SMTP\Models\Traits\Can_Compare_Dynamically;
use Gravity_Forms\Gravity_SMTP\Utils\Booliesh;
use Gravity_Forms\Gravity_SMTP\Utils\Recipient_Parser;
use Gravity_Forms\Gravity_SMTP\Utils\SQL_Filter_Parser;

class Event_Model {

	use Can_Compare_Dynamically;

	protected $table_name = 'gravitysmtp_events';

	/**
	 * @var Hydrator_Factory $hydrator_factory
	 */
	protected $hydrator_factory;

	/**
	 * @var Data_Store_Router
	 */
	protected $opts;

	/**
	 * @var Recipient_Parser
	 */
	protected $recipient_parser;

	/**
	 * The ID of the most-recently-created record.
	 *
	 * @var int
	 */
	protected $latest_id;

	/**
	 * @var SQL_Filter_Parser
	 */
	protected $filter_parser;

	protected $queryable = array(
		'id',
		'date_created',
		'date_updated',
		'service',
		'subject',
		'message',
		'status',
	);

	protected $fillable = array(
		'date_created',
		'date_updated',
		'service',
		'subject',
		'message',
		'extra',
		'status',
	);

	public function __construct( $hydrator_factory, $plugin_opts, $recipient_parser, $filter_parser ) {
		$this->hydrator_factory = $hydrator_factory;
		$this->opts             = $plugin_opts;
		$this->recipient_parser = $recipient_parser;
		$this->filter_parser    = $filter_parser;
	}

	protected function get_table_name() {
		global $wpdb;

		return $wpdb->prefix . $this->table_name;
	}

	/**
	 * Truncates a string to at most $max_bytes bytes without splitting a
	 * multi-byte UTF-8 character. A plain substr() can land mid-character,
	 * producing invalid UTF-8 that MySQL rejects, silently failing the insert.
	 *
	 * @param string $string
	 * @param int    $max_bytes
	 *
	 * @return string
	 */
	protected function truncate_utf8_safe( $string, $max_bytes ) {
		if ( strlen( $string ) <= $max_bytes ) {
			return $string;
		}

		$truncated = substr( $string, 0, $max_bytes );

		$last = strlen( $truncated ) - 1;
		while ( $last >= 0 && ( ord( $truncated[ $last ] ) & 0xC0 ) === 0x80 ) {
			$last--;
		}

		if ( $last < 0 ) {
			return '';
		}

		$byte  = ord( $truncated[ $last ] );
		$width = 1;
		if ( ( $byte & 0xE0 ) === 0xC0 ) {
			$width = 2;
		} elseif ( ( $byte & 0xF0 ) === 0xE0 ) {
			$width = 3;
		} elseif ( ( $byte & 0xF8 ) === 0xF0 ) {
			$width = 4;
		}

		if ( $last + $width > strlen( $truncated ) ) {
			$truncated = substr( $truncated, 0, $last );
		}

		return $truncated;
	}

	public function get_latest_id() {
		return $this->latest_id;
	}

	public function all() {
		global $wpdb;

		$sql = 'SELECT * FROM %1$s ORDER BY %2$s DESC;';

		$results = $wpdb->get_results( $wpdb->prepare( $sql, $this->get_table_name(), 'date_updated' ), ARRAY_A );

		return $this->hydrate( $results );
	}

	public function find( $where ) {
		global $wpdb;

		$post_hydrate_filters = array();
		$table_name           = $this->get_table_name();
		$values               = array();
		$sql                  = "SELECT mt.* FROM $table_name AS mt WHERE ";

		foreach ( $where as $condition ) {

			if ( count( $condition ) === 3 ) {
				$key        = $condition[0];
				$comparator = $condition[1];
				$value      = $condition[2];
			} else {
				$key        = $condition[0];
				$comparator = '=';
				$value      = $condition[1];
			}

			if ( ! in_array( $key, $this->queryable ) ) {
				$post_hydrate_filters[] = array( 'key' => $key, 'value' => $value, 'comparator' => $comparator );
				continue;
			}

			$key = sprintf( 'mt.%s', $key );

			$sql      .= sprintf( '%s %s %%s AND ', $key, $comparator );
			$values[] = $value;
		}

		$sql = rtrim( $sql, ' AND ' ) . ';';
		if ( strpos( $sql, '%s' ) !== false ) {
			$sql = $wpdb->prepare( $sql, $values );
		} else {
			$sql = rtrim( $sql, ' WHERE;' ) . ';';
		}
		$results  = $wpdb->get_results( $sql, ARRAY_A );
		$hydrated = $this->hydrate( $results );

		return array_filter( $hydrated, function ( $row ) use ( $post_hydrate_filters ) {
			foreach ( $post_hydrate_filters as $ph_condition ) {
				if ( ! isset( $row[ $ph_condition['key'] ] ) ) {
					return false;
				}

				$value_a = $row[ $ph_condition['key'] ];
				$value_b = $ph_condition['value'];

				if ( ! $this->compare( $value_a, $value_b, $ph_condition['comparator'] ) ) {
					return false;
				}
			}

			return true;
		} );
	}

	public function slice( $count, $offset = 0 ) {
		global $wpdb;
		$table_name = $this->get_table_name();

		$sql     = "SELECT * FROM $table_name LIMIT %d, %d;";
		$results = $wpdb->get_results( $wpdb->prepare( $sql, $offset, $count ), ARRAY_A );

		return $this->hydrate( $results );
	}

	public function count( $search_term = null, $search_type = null, $filters = array() ) {
		global $wpdb;
		$table_name    = $this->get_table_name();
		$search_clause = null;

		if ( ! empty( $search_term ) ) {
			$search_clause = $this->get_search_clause_for_all_forms( $search_term, $search_type );
			$search_clause = 'WHERE ' . preg_replace( '/ AND$/', '', $search_clause );
		}

		$filter_clause = null;

		if ( ! empty( $filters ) ) {
			$filter_clause = $this->filter_parser->process_filters( $filters );
			if ( empty( $search_clause ) ) {
				$filter_clause = 'WHERE ' . $filter_clause;
			} else {
				$filter_clause = ' AND ' . $filter_clause;
			}
		}

		$sql     = "SELECT COUNT(1) as 'count' FROM $table_name $search_clause $filter_clause;";
		$results = $wpdb->get_row( $sql, ARRAY_A );

		return (int) $results['count'];
	}

	public function paginate( $page, $per_page, $max_date = false, $search_term = null, $search_type = null, $sort_by = null, $sort_order = null, $filters = array() ) {
		global $wpdb;
		$table_name          = $this->get_table_name();
		$offset              = ( $page - 1 ) * $per_page;

		if ( ! $max_date ) {
			$max_date = current_time( 'mysql', true );
		}
		if ( empty( $sort_by ) ) {
			$sort_by = 'date_created';
		}
		if ( empty( $sort_order ) ) {
			$sort_order = 'DESC';
		}

		// Ensure sort column is one of the approved options.
		$allowed_sort_columns = array( 'date_created', 'status', 'service', 'subject' );
		$sort_by              = in_array( $sort_by, $allowed_sort_columns ) ? $sort_by : 'date_created';

		$allowed_directions = array( 'ASC', 'DESC' );
		$sort_order = in_array( $sort_order, $allowed_directions ) ? $sort_order : 'DESC';

		$search_clause = null;

		if ( ! empty( $search_term ) ) {
			$search_clause = $this->get_search_clause_for_all_forms( $search_term, $search_type );
		}

		$filter_clause = null;

		if ( ! empty( $filters ) ) {
			$filter_clause = $this->filter_parser->process_filters( $filters, true );
		}

		$prepared_sql = $wpdb->prepare(
			"SELECT mt.* FROM $table_name AS mt WHERE $search_clause $filter_clause `date_created` <= %s ORDER BY `$sort_by` $sort_order LIMIT %d, %d",
			$max_date,
			$offset,
			$per_page
		);

		$results = $wpdb->get_results( $prepared_sql, ARRAY_A );

		return $this->hydrate( $results );
	}

	/**
	 * Get the search clause for a term, with the correct form of the term for each column.
	 *
	 * Subjects are raw text. HTML message bodies can have escaped characters, so they are searched for the raw
	 * and the escaped term. The extra column is a serialized array. Its structure has double quotes in each
	 * row, so it is searched for the escaped term only, the same as before 2.3.7.
	 *
	 * @since 2.3.7
	 *
	 * @param string $search_term The raw search term.
	 * @param string $search_type The search type.
	 *
	 * @return string
	 */
	private function get_search_clause_for_all_forms( $search_term, $search_type ) {
		$escaped_term = htmlspecialchars( $search_term, ENT_QUOTES );

		// A term with no special character has one form. The search is then the same for all columns.
		if ( $escaped_term === $search_term ) {
			return $this->get_search_clause( $search_term, $search_type );
		}

		switch ( $search_type ) {
			case 'subject':
				$searches = array( array( $search_term, 'subject' ) );
				break;
			case 'content':
				$searches = array( array( $search_term, 'content' ), array( $escaped_term, 'content' ) );
				break;
			case 'email_and_headers':
				$searches = array( array( $escaped_term, 'email_and_headers' ) );
				break;
			default:
				$searches = array(
					array( $search_term, 'subject' ),
					array( $search_term, 'content' ),
					array( $escaped_term, 'content' ),
					array( $escaped_term, 'email_and_headers' ),
				);
		}

		$clauses = array();

		foreach ( $searches as $search ) {
			$clauses[] = preg_replace( '/ AND$/', '', $this->get_search_clause( $search[0], $search[1] ) );
		}

		return '( ' . implode( ' OR ', $clauses ) . ' ) AND';
	}

	private function get_search_clause( $search_term, $search_type ) {
		global $wpdb;

		// Escape LIKE wildcards inside the term, then wrap it in the intended
		// surrounding wildcards so % and _ in user input match literally.
		$like = '%' . $wpdb->esc_like( $search_term ) . '%';

		switch ( $search_type ) {
			case 'email_and_headers':
				$prepared_sql = $wpdb->prepare(
					'`extra` LIKE %s AND',
					$like
				);
				break;
			case 'content':
				$prepared_sql = $wpdb->prepare(
					'`message` LIKE %s AND',
					$like
				);
				break;
			case 'subject':
				$prepared_sql = $wpdb->prepare(
					'`subject` LIKE %s AND',
					$like
				);
				break;
			default:
				$prepared_sql = $wpdb->prepare(
					'( `subject` LIKE %s OR `message` LIKE %s OR `extra` LIKE %s ) AND',
					$like,
					$like,
					$like
				);
		}

		return $prepared_sql;
	}

	public function create( $service, $status, $to, $from, $subject, $message, $extra ) {
		if ( ! $this->is_logging_enabled() ) {
			return 0;
		}

		if ( ! $this->save_email_body() ) {
			$message                  = '';
			$extra['message_omitted'] = true;
		}

		global $wpdb;

		unset ( $extra['params']['body'] );

		$extra['to']   = $to;
		$extra['from'] = $from;

		$wpdb->insert(
			$this->get_table_name(),
			array(
				'date_created' => current_time( 'mysql', true ),
				'date_updated' => current_time( 'mysql', true ),
				'status'       => $status,
				'service'      => $service,
				'subject'      => $this->truncate_utf8_safe( $subject, 95 ), // DB Column is varchar(100), trim with some buffer space for non-Latin chars.
				'message'      => $message,
				'extra'        => serialize( $extra ),
			)
		);

		$created_id      = $wpdb->insert_id;
		$this->latest_id = $created_id;

		do_action( 'gravitysmtp_after_mail_created', $created_id, compact( 'service', 'status', 'to', 'from', 'subject', 'message', 'extra' ) );

		return $created_id;
	}

	/**
	 * Get the record that marks the retention cutoff for a max-records limit:
	 * the newest row that falls outside the kept range.
	 *
	 * Records are ordered by `date_created` and then `id`, so that records sharing
	 * the same `date_created` second (e.g. several notifications sent by a single
	 * form submission) still have a single, exact cutoff between them.
	 *
	 * Returns null when there are not more than `$limit` records, meaning
	 * there is nothing to delete.
	 *
	 * @since 2.3.5
	 *
	 * @param int $limit
	 *
	 * @return array|null An array with `date_created` (GMT) and `id` keys, or null.
	 */
	public function get_retention_cutoff( $limit ) {
		global $wpdb;

		$table_name = $this->get_table_name();

		$sql = $wpdb->prepare( "SELECT `date_created`, `id` FROM $table_name ORDER BY `date_created` DESC, `id` DESC LIMIT %d, 1", $limit );
		$row = $wpdb->get_row( $sql, ARRAY_A );

		if ( empty( $row ) ) {
			return null;
		}

		return array(
			'date_created' => $row['date_created'],
			'id'           => (int) $row['id'],
		);
	}

	/**
	 * Delete records created on or before the given (GMT) date, in bounded-size
	 * chunks so a large log can be cleared without an unbounded transaction or
	 * a single query that runs long enough to be killed mid-request.
	 *
	 * When `$max_id` is given, records created in the same second as `$date_gmt`
	 * are only deleted up to and including that id. This keeps the newer records
	 * of that second, which a date-only comparison would also delete.
	 *
	 * @since 2.3.5
	 *
	 * @param string   $date_gmt
	 * @param int|null $max_id
	 * @param int      $chunk_size
	 *
	 * @return bool False if a delete query failed, true otherwise.
	 */
	public function delete_before_in_chunks( $date_gmt, $max_id = null, $chunk_size = 5000 ) {
		global $wpdb;

		$table_name = $this->get_table_name();

		if ( $max_id === null ) {
			$where = $wpdb->prepare( "`date_created` <= %s", $date_gmt );
		} else {
			$where = $wpdb->prepare( "`date_created` < %s OR ( `date_created` = %s AND `id` <= %d )", $date_gmt, $date_gmt, $max_id );
		}

		$wpdb->query( "SET FOREIGN_KEY_CHECKS = 0;" );

		if ( $this->is_attachment_deletion_enabled() ) {
			return $this->delete_with_attachments_in_chunks( $where, $chunk_size );
		}

		$sql = "DELETE FROM $table_name WHERE $where LIMIT " . (int) $chunk_size;

		do {
			$deleted = $wpdb->query( $sql );

			if ( $deleted === false ) {
				return false;
			}
		} while ( $deleted >= $chunk_size );

		return true;
	}

	/**
	 * Delete expired events in chunks and remove the attachments the plugin saved for them.
	 *
	 * Each chunk is selected by id first, so the files removed always belong to the rows deleted in that chunk.
	 *
	 * @since 2.3.5
	 *
	 * @param string $where      Prepared WHERE clause that selects expired rows.
	 * @param int    $chunk_size Rows per chunk.
	 *
	 * @return bool
	 */
	private function delete_with_attachments_in_chunks( $where, $chunk_size ) {
		global $wpdb;

		$table_name = $this->get_table_name();
		$select     = "SELECT id, extra FROM $table_name WHERE $where LIMIT " . (int) $chunk_size;

		do {
			$rows = $wpdb->get_results( $select, ARRAY_A );

			if ( ! is_array( $rows ) ) {
				return false;
			}

			if ( empty( $rows ) ) {
				return true;
			}

			foreach ( $rows as $row ) {
				$this->delete_saved_attachments( $row['extra'] );
			}

			$ids = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );

			if ( $wpdb->query( "DELETE FROM $table_name WHERE id IN ( $ids )" ) === false ) {
				return false;
			}
		} while ( count( $rows ) >= $chunk_size );

		return true;
	}

	/**
	 * Delete the attachment files the plugin saved for one event.
	 *
	 * Only files copied into the plugin uploads folder are deleted. Without the saved flag, the
	 * paths in extra belong to whatever code called wp_mail() and must not be touched.
	 *
	 * @since 2.3.5
	 *
	 * @param string $extra Serialized extra data for the event.
	 *
	 * @return void
	 */
	private function delete_saved_attachments( $extra ) {
		$extra = maybe_unserialize( $extra );

		if ( empty( $extra['attachments_saved'] ) || empty( $extra['attachments'] ) || ! is_array( $extra['attachments'] ) ) {
			return;
		}

		foreach ( $extra['attachments'] as $path ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}

			// Each event has its own folder. rmdir only succeeds once it is empty.
			@rmdir( dirname( $path ) );
		}
	}

	public function update( $values, $id ) {
		// Don't do anything for 0 id.
		if ( empty( $id ) ) {
			return;
		}

		if ( isset( $values['extra'] ) && ! $this->save_email_body() ) {
			unset( $values['message'] );
			$extra                    = isset( $values['extra'] ) ? unserialize( $values['extra'] ) : array();
			$extra['message_omitted'] = true;
			$values['extra']          = serialize( $extra );
		}

		if ( isset( $values['subject'] ) ) {
			$values['subject'] = $this->truncate_utf8_safe( $values['subject'], 95 ); // DB Column is varchar(100), trim with some buffer space for non-Latin chars
		}

		if ( isset( $values['message'] ) && strlen( $values['message'] ) > 64500 ) {
			$values['message']          = substr( $values['message'], 0, 64500 ) . __( '...(original message truncated)', 'gravitysmtp' );
			$extra                      = isset( $values['extra'] ) ? unserialize( $values['extra'] ) : array();
			$extra['message_truncated'] = true;
			$values['extra']            = serialize( $extra );
		}

		global $wpdb;

		$self   = $this;
		$values = array_filter( $values, function ( $key ) use ( $self ) {
			return in_array( $key, $self->fillable );
		}, ARRAY_FILTER_USE_KEY );

		$wpdb->update(
			$this->get_table_name(),
			$values,
			array( 'id' => $id )
		);

		do_action( 'gravitysmtp_after_mail_updated', $id, $values );
	}

	public function delete( $id ) {
		global $wpdb;

		$wpdb->query( "SET FOREIGN_KEY_CHECKS = 0;" );
		$wpdb->delete( $this->get_table_name(), array( 'id' => $id ) );
	}

	public function delete_before( $date ) {
		global $wpdb;

		$table_name = $this->get_table_name();
		$query      = $wpdb->prepare( "DELETE FROM $table_name WHERE `date_created` <= %s", get_gmt_from_date( $date ) );

		$wpdb->query( "SET FOREIGN_KEY_CHECKS = 0;" );
		$wpdb->query( $query );
	}

	public function delete_all() {
		global $wpdb;
		$table_name = $this->get_table_name();

		$wpdb->query( "SET FOREIGN_KEY_CHECKS = 0;" );
		$wpdb->query( "TRUNCATE TABLE $table_name" );
	}

	public function get_counts() {
		global $wpdb;
		$table_name = $this->get_table_name();

		$sql            = "SELECT service, COUNT(id) AS count FROM {$table_name} GROUP BY service";
		$service_counts = $wpdb->get_results( $sql, ARRAY_A );

		$sql           = "SELECT status, COUNT(id) AS count FROM {$table_name} GROUP BY status";
		$status_counts = $wpdb->get_results( $sql, ARRAY_A );

		$total = array_sum( wp_list_pluck( $service_counts, 'count' ) );

		return array(
			'total'   => $total,
			'service' => $service_counts,
			'status'  => $status_counts,
		);
	}

	protected function hydrate( $rows ) {
		static $hydrators = array();

		foreach ( $rows as $idx => $row ) {
			if ( ! isset( $row['service'] ) ) {
				$row['service'] = 'err';
			}

			$service = $row['service'];

			if ( $service === 'amazon-ses' ) {
				$service = 'amazon';
			}

			// Cleanup bad old data.
			if ( $row['service'] === 'phpmail' ) {
				$row['service'] = 'php';
			}

			// Default to empty object in extra
			if ( ! isset( $row['extra'] ) ) {
				$row['extra'] = '{}';
			}

			$extra = strpos( $row['extra'], '{' ) === 0 ? json_decode( $row['extra'], true ) : unserialize( $row['extra'] );

			try {
				if ( isset( $hydrators[ $service ] ) ) {
					$hydrator = $hydrators[ $service ];
				} else {
					$hydrator              = $this->hydrator_factory->create( $service );
					$hydrators[ $service ] = $hydrator;
				}
			} catch ( \Exception $e ) {
				$hydrator = false;
			}

			$row['source']       = isset( $extra['source'] ) ? $extra['source'] : __( 'N/A', 'gravitysmtp' );
			$row['email_counts'] = $this->get_email_counts( $extra );
			$row['can_resend']   = empty( $extra['message_truncated'] ) && empty( $extra['message_omitted'] ) && empty( $extra['attachments_incomplete'] ) && ( empty( $extra['attachments'] ) || ( ! empty( $extra['attachments_saved'] ) ) );

			if ( $hydrator ) {
				$rows[ $idx ] = $hydrator->hydrate( $row );
			} else {
				$rows[ $idx ] = $row;
			}
		}

		return $rows;
	}

	public function get( $id ) {
		global $wpdb;
		$table_name = $this->get_table_name();

		$sql = $wpdb->prepare( "SELECT * FROM $table_name WHERE id = %s", $id );

		$email = $wpdb->get_row( $sql, ARRAY_A );

		$hydrated = $this->hydrate( array( $email ) );

		return $hydrated[0];
	}

	public function get_earliest_event_date() {
		static $found;

		if ( ! empty( $found ) ) {
			return $found;
		}

		global $wpdb;
		$table_name = $this->get_table_name();

		$sql     = $wpdb->prepare( "SELECT date_created FROM $table_name ORDER BY date_created ASC LIMIT %d, %d", 0, 1 );
		$results = $wpdb->get_results( $sql, ARRAY_A );

		if ( empty( $results ) ) {
			return gmdate( 'Y-m-d 00:00:00', time() );
		}

		$found = get_date_from_gmt( $results[0]['date_created'] );

		return gmdate( 'Y-m-d 00:00:00', strtotime( $found ) );
	}

	public function get_top_sending_sources( $start, $end ) {
		global $wpdb;
		$table_name = $this->get_table_name();

		$sql = $wpdb->prepare( "SELECT SUBSTRING_INDEX(
								SUBSTRING_INDEX( SUBSTRING(extra, (INSTR(extra, CONCAT('source', '\";')) + CHAR_LENGTH('source') + 1)), '\"', 2),
								'\"', -1) as source,
								count(*) as total
								FROM ( SELECT * FROM $table_name WHERE date_created >= %s AND date_created <= %s ORDER BY date_created DESC LIMIT 0, 5000 ) AS timeboxed
								GROUP BY source
								ORDER BY total DESC
								LIMIT 0, 8", get_gmt_from_date( $start ), get_gmt_from_date( $end ) );

		$results = $wpdb->get_results( $sql, ARRAY_A );

		return $results;
	}

	public function get_all_sending_sources() {
		global $wpdb;
		$table_name = $this->get_table_name();

		$sql = $wpdb->prepare( "SELECT SUBSTRING_INDEX(
								SUBSTRING_INDEX( SUBSTRING(extra, (INSTR(extra, CONCAT('source', '\";')) + CHAR_LENGTH('source') + 1)), '\"', 2),
								'\"', -1) as source
								FROM ( SELECT * FROM $table_name LIMIT 0, %d ) AS timeboxed
								GROUP BY source", 5000 );

		$results = $wpdb->get_results( $sql, ARRAY_A );
		$sources = wp_list_pluck( $results, 'source' );

		$filtered = array_filter( $sources, function ( $source ) {
			if ( strpos( $source, ':[' ) !== false || strpos( $source, ':{' ) !== false ) {
				return false;
			}

			if ( $source === 'headers' || $source === 'params' || $source === 'to' || $source === 'message_omitted' ) {
				return false;
			}

			return true;
		} );

		return $filtered;
	}

	public function get_top_recipients( $start, $end ) {
		global $wpdb;

		$table_name = $this->get_table_name();

		$sql = $wpdb->prepare( "SELECT SUBSTRING_INDEX(
				               	SUBSTRING_INDEX( SUBSTRING(extra, (INSTR(extra, CONCAT('email', '\";')) + CHAR_LENGTH('email') + 1)), '\"', 2),
				               	'\"', -1) as recipients,
						       	count(*) as total
								FROM ( SELECT * FROM $table_name WHERE date_created >= %s AND date_created <= %s ORDER BY date_created DESC LIMIT 0, 5000 ) AS timeboxed
								GROUP BY recipients
								ORDER BY total DESC
								LIMIT 0, 8", get_gmt_from_date( $start ), get_gmt_from_date( $end ) );

		$results = $wpdb->get_results( $sql, ARRAY_A );

		return $results;
	}

	public function get_event_stats( $start, $end ) {
		global $wpdb;

		$table_name = $this->get_table_name();

		$sql = $wpdb->prepare( "SELECT status, count( * ) AS total FROM ( SELECT * FROM $table_name WHERE date_created >= %s AND date_created <= %s AND status != 'pending' ORDER BY date_created DESC ) AS timeboxed GROUP BY status", get_gmt_from_date( $start ), get_gmt_from_date( $end ) );

		$results = $wpdb->get_results( $sql, ARRAY_A );

		$return = array(
			'failed' => 0,
			'sent' => 0,
		);

		// Map to key/value pair.
		foreach ( $results as $result ) {
			$return[ $result['status'] ] = (int) $result['total'];
		}

		return $return;
	}


	public function get_chart_data( $start, $end ) {
//		switch ( $period ) {
//			case 'day':
//			default:
//				$format = '%b %d';
//				break;
//			case 'month':
//				$format = '%b %Y';
//				break;
//			case 'hour':
//				$format = '%H:00 %b %d';
//				break;
//		}
//
		global $wpdb;

		$table_name = $this->get_table_name();

//		$sql = $wpdb->prepare( "SELECT count(*) as total, DATE_FORMAT(date_created, %s) as date_created, date_created as sort_date, status FROM ( SELECT * FROM $table_name WHERE date_created >= %s AND date_created <= %s AND status != 'pending' ) AS timeboxed GROUP BY DATE_FORMAT(date_created, %s), status", $format, get_gmt_from_date( $start ), get_gmt_from_date( $end ), $format );
		$sql = $wpdb->prepare( "SELECT date_created, status FROM $table_name WHERE date_created >= %s AND date_created <= %s AND status != 'pending'", get_gmt_from_date( $start ), get_gmt_from_date( $end ) );

		$results = $wpdb->get_results( $sql, ARRAY_A );

		// Merge partially-sent with sent for chart display — partially-sent emails were successfully delivered.
		foreach ( $results as &$row ) {
			if ( $row['status'] === 'partially-sent' ) {
				$row['status'] = 'sent';
			}
		}

		return $results;
	}

	private function get_email_counts( $extra ) {
		return $this->recipient_parser->get_email_counts( $extra );
	}

	private function is_logging_enabled() {
		$logging_enabled = $this->opts->get_plugin_setting( Save_Plugin_Settings_Endpoint::PARAM_EVENT_LOG_ENABLED, 'true' );

		return Booliesh::get( $logging_enabled );
	}

	private function is_attachment_deletion_enabled() {
		$deletion_enabled = $this->opts->get_plugin_setting( Save_Plugin_Settings_Endpoint::PARAM_DELETE_ATTACHMENTS_ENABLED, 'false' );

		return Booliesh::get( $deletion_enabled );
	}

	private function save_email_body() {
		$save_email_body = $this->opts->get_plugin_setting( Save_Plugin_Settings_Endpoint::PARAM_SAVE_EMAIL_BODY_ENABLED, 'true' );

		return empty( $save_email_body ) ? true : $save_email_body !== 'false';
	}

}
