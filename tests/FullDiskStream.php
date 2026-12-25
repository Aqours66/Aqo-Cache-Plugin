<?php
/**
 * A tiny in-memory file system (slcfull://...) that can run out of space part-way through a write,
 * so the tests can see what the plugin does when the disk fills up.
 */
class FullDiskStream {

	/** @var array path => contents */
	public static $files = array();
	/** @var int|null Bytes the "disk" still accepts; null = unlimited. */
	public static $space = null;

	public $context;
	private $path;
	private $buffer = '';
	private $pos    = 0;

	public static function register() {
		if ( ! in_array( 'slcfull', stream_get_wrappers(), true ) ) {
			stream_wrapper_register( 'slcfull', __CLASS__ );
		}
		self::$files = array();
		self::$space = null;
	}

	public function stream_open( $path, $mode, $options, &$opened ) {
		$this->path = $path;
		if ( false !== strpos( $mode, 'r' ) ) {
			if ( ! isset( self::$files[ $path ] ) ) {
				return false;
			}
			$this->buffer = self::$files[ $path ];
		} elseif ( false !== strpos( $mode, 'x' ) && isset( self::$files[ $path ] ) ) {
			return false;
		}
		self::$files[ $path ] = isset( self::$files[ $path ] ) && false !== strpos( $mode, 'r' ) ? self::$files[ $path ] : '';
		return true;
	}

	public function stream_write( $data ) {
		$take = strlen( $data );
		if ( null !== self::$space ) {
			$take = min( $take, self::$space );
			self::$space -= $take;
		}
		self::$files[ $this->path ] .= substr( $data, 0, $take ); // What did fit stays on the "disk".
		return $take;
	}

	public function stream_read( $count ) {
		$out = substr( $this->buffer, $this->pos, $count );
		$this->pos += strlen( $out );
		return $out;
	}

	public function stream_eof() {
		return $this->pos >= strlen( $this->buffer );
	}

	public function stream_stat() {
		return array( 'size' => strlen( self::$files[ $this->path ] ?? '' ), 'mode' => 0100644 );
	}

	public function stream_close() {}

	public function stream_flush() {
		return true;
	}

	public function stream_lock( $op ) {
		return true;
	}

	public function stream_set_option( $option, $arg1, $arg2 ) {
		return false;
	}

	public function url_stat( $path, $flags ) {
		if ( ! isset( self::$files[ $path ] ) ) {
			return false;
		}
		return array( 'size' => strlen( self::$files[ $path ] ), 'mode' => 0100644, 'mtime' => time() );
	}

	public function unlink( $path ) {
		if ( ! isset( self::$files[ $path ] ) ) {
			return false;
		}
		unset( self::$files[ $path ] );
		return true;
	}

	public function rename( $from, $to ) {
		if ( ! isset( self::$files[ $from ] ) ) {
			return false;
		}
		self::$files[ $to ] = self::$files[ $from ];
		unset( self::$files[ $from ] );
		return true;
	}

	public function stream_metadata( $path, $option, $value ) {
		return false;
	}
}
