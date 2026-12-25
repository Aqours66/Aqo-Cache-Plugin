<?php
defined( 'ABSPATH' ) || exit;

/**
 * Part of SLC_Cache: client address, HTTPS detection, trusted proxies and the HTTP requests the plugin makes to its own site.
 * Moved out of class-slc-cache.php in 1.46.0 without any change to the code.
 */
trait SLC_Cache_Net {

	/* ------------------------------------------------------------------
	 * Request helpers
	 * ------------------------------------------------------------------ */

	public static function is_https() {
		if ( is_ssl() ) {
			return true;
		}
		if ( ! isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) || ! is_string( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) || false === stripos( $_SERVER['HTTP_X_FORWARDED_PROTO'], 'https' ) ) {
			return false;
		}
		// Anyone can send this header, and it decides which cached copy is written and served.
		// Believe it only from a proxy we trust (see trusts_forwarded_proto()) or a private address.
		return self::trusts_forwarded_proto() || self::remote_is_private();
	}

	/**
	 * Whether X-Forwarded-Proto is believed from any client address: the "Trust the proxy header" setting,
	 * Cloudflare being switched on in Speedlane, the SLC_TRUST_FORWARDED_PROTO constant, or the
	 * slc_trust_forwarded_proto filter.
	 */
	public static function trusts_forwarded_proto() {
		if ( defined( 'SLC_TRUST_FORWARDED_PROTO' ) ) {
			return (bool) SLC_TRUST_FORWARDED_PROTO;
		}
		if ( SLC_Settings::get( 'cache_trust_proto' ) || SLC_Settings::get( 'cf_enabled' ) ) {
			return true;
		}
		return (bool) apply_filters( 'slc_trust_forwarded_proto', false );
	}

	/** True when the connecting address is a loopback, private or reserved one (a proxy on the same network). */
	public static function remote_is_private() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '';
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/** Cloudflare's published address ranges (https://www.cloudflare.com/ips/). Change them with the slc_cloudflare_ranges filter. */
	public static function cloudflare_ranges() {
		$ranges = array(
			'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
			'190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
			'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
			'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
		);
		$ranges = apply_filters( 'slc_cloudflare_ranges', $ranges );
		return is_array( $ranges ) ? $ranges : array();
	}

	/** Whether $ip (IPv4 or IPv6) lies inside the CIDR range $cidr. */
	public static function ip_in_range( $ip, $cidr ) {
		list( $subnet, $bits ) = array_pad( explode( '/', (string) $cidr, 2 ), 2, null );
		$a = @inet_pton( (string) $ip );
		$b = @inet_pton( (string) $subnet );
		if ( false === $a || false === $b || strlen( $a ) !== strlen( $b ) ) {
			return false;
		}
		$bits = null === $bits ? strlen( $a ) * 8 : max( 0, min( strlen( $a ) * 8, (int) $bits ) );
		$full = intdiv( $bits, 8 );
		if ( $full && 0 !== strncmp( $a, $b, $full ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( ! $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
		return ( ord( $a[ $full ] ) & $mask ) === ( ord( $b[ $full ] ) & $mask );
	}

	/**
	 * The visitor's address. Behind Cloudflare REMOTE_ADDR is Cloudflare's own address, shared by many visitors,
	 * so CF-Connecting-IP is used instead, but only when the request really came from a Cloudflare address (or,
	 * with Cloudflare switched on in Speedlane, from a proxy on this network). Anyone else could send that header.
	 * Returns '' when no valid address is known.
	 */
	public static function client_ip() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '';
		if ( false === filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		$header = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && is_string( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? trim( $_SERVER['HTTP_CF_CONNECTING_IP'] ) : '';
		if ( '' === $header || false === filter_var( $header, FILTER_VALIDATE_IP ) ) {
			return $remote;
		}
		$trusted = false;
		foreach ( self::cloudflare_ranges() as $range ) {
			if ( self::ip_in_range( $remote, $range ) ) {
				$trusted = true;
				break;
			}
		}
		if ( ! $trusted && SLC_Settings::get( 'cf_enabled' ) && self::remote_is_private() ) {
			$trusted = true;
		}
		return $trusted ? $header : $remote;
	}

	/* ------------------------------------------------------------------
	 * Loopback requests (preload, refresh, checks)
	 * ------------------------------------------------------------------ */

	/**
	 * Hosts whose certificate check is switched off right now: host => time it is checked again.
	 * A certificate failure on one of this site's own addresses switches the check off for that host only,
	 * for an hour (filter slc_ssl_relax_seconds). The value written by 1.39.3 and older (one switch for
	 * everything, for a day) is dropped, so checking starts again at once after the update.
	 */
	public static function ssl_relaxed_hosts() {
		$value = get_transient( 'slc_ssl_relaxed' );
		if ( false === $value ) {
			return array();
		}
		if ( ! is_array( $value ) ) {
			delete_transient( 'slc_ssl_relaxed' );
			return array();
		}
		$out = array();
		foreach ( $value as $host => $until ) {
			if ( is_string( $host ) && (int) $until > time() ) {
				$out[ $host ] = (int) $until;
			}
		}
		return $out;
	}

	/**
	 * Whether Speedlane's requests check the SSL certificate. On by default; it is switched off for one host
	 * for an hour only after a request to that host failed because of the certificate (self-signed, staging,
	 * a server that cannot reach itself over HTTPS). Pass the address to ask about that host; without one the
	 * answer is false while any host is unchecked. Force it either way with the SLC_SSL_VERIFY constant or the
	 * slc_ssl_verify filter.
	 */
	public static function ssl_verify( $url = '' ) {
		if ( defined( 'SLC_SSL_VERIFY' ) ) {
			return (bool) SLC_SSL_VERIFY;
		}
		$relaxed = self::ssl_relaxed_hosts();
		if ( '' === (string) $url ) {
			$verify = ! $relaxed;
		} else {
			$verify = ! isset( $relaxed[ strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) ) ] );
		}
		return (bool) apply_filters( 'slc_ssl_verify', $verify, (string) $url );
	}

	/** True when a failed request looks like a certificate / TLS problem. */
	public static function is_ssl_error( $res ) {
		if ( ! is_wp_error( $res ) ) {
			return false;
		}
		return 1 === preg_match( '/ssl|certificate|tls|cURL error (35|51|58|60|77|83)/i', (string) $res->get_error_message() );
	}

	/** Whether $url is an address of this site (home or site address, the www twin, or a host listed as extra). */
	private static function is_own_url( $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		foreach ( self::allowed_hosts() as $allowed ) {
			if ( $host === preg_replace( '/:\d+$/', '', (string) $allowed ) ) {
				return true;
			}
		}
		return false;
	}

	/** Switch the certificate check off for the host of $url, for a limited time, and let the health check know. */
	private static function relax_ssl( $url, $why ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return;
		}
		$secs          = max( 300, (int) apply_filters( 'slc_ssl_relax_seconds', HOUR_IN_SECONDS ) );
		$list          = self::ssl_relaxed_hosts();
		$list[ $host ] = time() + $secs;
		set_transient( 'slc_ssl_relaxed', $list, max( $list ) - time() );
		update_option( 'slc_ssl_last', array( 'host' => $host, 'why' => substr( (string) $why, 0, 160 ), 't' => time() ), false );
		delete_option( SLC_Health::OPTION ); // Worked out again the next time it is read, so the warning shows up.
		SLC_Debug::log( 'ssl', 'certificate check failed for ' . $host . ' (' . substr( (string) $why, 0, 160 ) . '), not checking it for the next ' . (int) round( $secs / 60 ) . ' minutes' );
	}

	/**
	 * The refresh secret never goes over an HTTPS connection whose certificate is not checked, because anyone
	 * in the middle could read it. Only an explicit define( 'SLC_SSL_VERIFY', false ) allows that.
	 */
	private static function guard_secret( $url, array $args ) {
		$unchecked = empty( $args['sslverify'] );
		$explicit  = defined( 'SLC_SSL_VERIFY' ) && ! SLC_SSL_VERIFY;
		if ( $unchecked && ! $explicit && 0 === stripos( (string) $url, 'https:' ) && ! empty( $args['headers'] ) && is_array( $args['headers'] ) ) {
			foreach ( array_keys( $args['headers'] ) as $name ) {
				if ( 0 === strcasecmp( (string) $name, 'X-SLC-Refresh' ) ) {
					unset( $args['headers'][ $name ] );
				}
			}
		}
		return $args;
	}

	/**
	 * wp_remote_get() for requests to this site: verifies the certificate. If that is what fails, on one of this
	 * site's own addresses, the check is switched off for that host for an hour and the request is repeated
	 * (without the refresh secret).
	 */
	public static function http_get( $url, array $args = array() ) {
		$args['sslverify'] = self::ssl_verify( $url );
		$res               = wp_remote_get( $url, self::guard_secret( $url, $args ) );
		if ( $args['sslverify'] && ! defined( 'SLC_SSL_VERIFY' ) && self::is_ssl_error( $res ) && self::is_own_url( $url ) && apply_filters( 'slc_ssl_fallback', true, $url ) ) {
			self::relax_ssl( $url, $res->get_error_message() );
			$args['sslverify'] = false;
			$res               = wp_remote_get( $url, self::guard_secret( $url, $args ) );
		}
		return $res;
	}
}
