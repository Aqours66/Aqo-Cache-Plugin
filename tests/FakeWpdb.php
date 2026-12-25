<?php
/**
 * A small $wpdb on in-memory SQLite, so the cleanup's real SQL runs against real rows and a test can check
 * which rows survive. prepare() and the few MySQL-only forms the cleanup uses are translated.
 */
class SLC_Fake_Wpdb {

	public $prefix             = 'wp_';
	public $posts              = 'wp_posts';
	public $postmeta           = 'wp_postmeta';
	public $comments           = 'wp_comments';
	public $commentmeta        = 'wp_commentmeta';
	public $options            = 'wp_options';
	public $term_relationships = 'wp_term_relationships';

	/** A query containing this text fails, the way $wpdb reports it (false). */
	public $fail_on = '';

	private $db;

	public function __construct() {
		$this->db = new PDO( 'sqlite::memory:' );
		$this->db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		foreach ( array(
			'wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_modified_gmt TEXT)',
			'wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT)',
			'wp_comments (comment_ID INTEGER PRIMARY KEY, comment_approved TEXT)',
			'wp_commentmeta (meta_id INTEGER PRIMARY KEY, comment_id INTEGER)',
			'wp_options (option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT)',
			'wp_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER)',
			'wp_actionscheduler_actions (action_id INTEGER PRIMARY KEY, status TEXT, scheduled_date_gmt TEXT)',
			'wp_actionscheduler_logs (log_id INTEGER PRIMARY KEY, action_id INTEGER)',
		) as $table ) {
			$this->db->exec( "CREATE TABLE $table" );
		}
	}

	public function insert( $table, array $row ) {
		$marks = implode( ',', array_fill( 0, count( $row ), '?' ) );
		$this->db->prepare( "INSERT INTO {$this->prefix}{$table} (" . implode( ',', array_keys( $row ) ) . ") VALUES ($marks)" )->execute( array_values( $row ) );
	}

	/** One column of a table, in order: what is left. */
	public function column( $table, $column ) {
		return $this->db->query( "SELECT $column FROM {$this->prefix}{$table} ORDER BY $column" )->fetchAll( PDO::FETCH_COLUMN );
	}

	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		return preg_replace_callback(
			'/%[sd]/',
			function ( $m ) use ( &$args ) {
				$value = array_shift( $args );
				return '%d' === $m[0] ? (string) (int) $value : $this->db->quote( (string) $value );
			},
			$sql
		);
	}

	private function run( $sql ) {
		$sql = preg_replace( "/^SHOW TABLES LIKE /", "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE ", $sql );
		$sql = preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $sql );
		// SQLite has no DELETE ... LIMIT.
		$sql = preg_replace( '/^DELETE FROM (\S+) WHERE (.+) LIMIT (\d+)$/s', 'DELETE FROM $1 WHERE rowid IN (SELECT rowid FROM $1 WHERE $2 LIMIT $3)', $sql );
		return $this->db->query( $sql );
	}

	public function get_var( $sql ) {
		$value = $this->run( $sql )->fetchColumn();
		return false === $value ? null : $value;
	}

	public function get_col( $sql ) {
		return $this->run( $sql )->fetchAll( PDO::FETCH_COLUMN );
	}

	public function query( $sql ) {
		if ( '' !== $this->fail_on && false !== strpos( $sql, $this->fail_on ) ) {
			return false;
		}
		return $this->run( $sql )->rowCount();
	}
}
