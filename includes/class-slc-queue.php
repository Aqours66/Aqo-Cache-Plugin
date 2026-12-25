<?php
defined( 'ABSPATH' ) || exit;

/** What the preload and refresh queues share: one batch at a time, fresh reads, pauses and busy-server waits. */
class SLC_Queue {

	/**
	 * An option as it is in the database now. A batch runs for many seconds, and another request may change
	 * the queue meanwhile; get_option() alone would hand back the value this request read earlier.
	 */
	public static function fresh_option( $name, $default = false ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return get_option( $name, $default );
	}

	/**
	 * Only one batch of a kind at a time (WP-Cron and WP-CLI could otherwise take the same URL).
	 * Returns false when another process holds the lock, else the handle for unlock()
	 * (true where lock files do not work: the batch then runs without one).
	 */
	public static function lock( $name ) {
		if ( ! wp_mkdir_p( SLC_LOCK_DIR ) ) {
			return true;
		}
		$file = SLC_LOCK_DIR . '/batch-' . $name . '.lock';
		$fp   = @fopen( $file, 'c' );
		if ( ! $fp ) {
			return true;
		}
		$blocked = 0;
		if ( @flock( $fp, LOCK_EX | LOCK_NB, $blocked ) ) {
			@touch( $file ); // In use: housekeeping must not remove it.
			return $fp;
		}
		fclose( $fp );
		return $blocked ? false : true;
	}

	public static function unlock( $lock ) {
		if ( is_resource( $lock ) ) {
			@flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/** Run $work while holding the lock. Returns null, without running it, when another batch has the lock. */
	public static function exclusive( $name, callable $work ) {
		$lock = self::lock( $name );
		if ( false === $lock ) {
			return null;
		}
		try {
			return $work();
		} finally {
			self::unlock( $lock );
		}
	}

	/** Pause between two pages. False when this run has used up its time. */
	public static function pause( $pause_ms, $deadline ) {
		if ( microtime( true ) >= $deadline ) {
			return false;
		}
		if ( $pause_ms > 0 ) {
			usleep( $pause_ms * 1000 );
		}
		return true;
	}

	/** The server is busy: count it and return how long to wait (30 s, 60 s ... up to 5 minutes). */
	public static function postpone( $defer_option, $tag, array $busy, $left ) {
		$times = (int) get_option( $defer_option, 0 ) + 1;
		update_option( $defer_option, $times, false );
		$wait = min( 300, 30 * (int) pow( 2, min( $times - 1, 4 ) ) );
		if ( 1 === $times || 0 === $times % 10 ) {
			SLC_Debug::log( $tag, sprintf( 'server busy (load %.2f, limit %.2f), %s waits %d s, %d left', $busy[0], $busy[1], $tag, $wait, $left ) );
		}
		return $wait;
	}
}
