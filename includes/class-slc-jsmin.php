<?php
defined( 'ABSPATH' ) || exit;

/**
 * JavaScript minifier (pure PHP, no dependencies).
 *
 * It is a real tokenizer, not a line-based regex: strings, template literals (with nested ${ }),
 * regular expression literals and comments are recognised, so whitespace and comments can be removed
 * anywhere without touching code inside strings or regexes.
 *
 * What it does:    removes all comments (except /*! ... *\/ and @license / @preserve blocks), collapses and removes
 *                  whitespace, and keeps a newline only where removing it could change how the code is parsed
 *                  (automatic semicolon insertion: after ) ] } and words, before ++ -- etc).
 * What it does not: rename variables or rewrite code (no mangling, no dead-code removal). Output is always the same
 *                  program, just smaller. Typical saving is 30-50% before gzip.
 *
 * minify() returns null when the file cannot be tokenized with confidence (unterminated string, unbalanced
 * brackets, ...). The caller then leaves the original file alone.
 */
class SLC_JS_Minifier {

	/** Words whose "( ... )" ends a statement head, so a "/" right after the ")" starts a regular expression. */
	private static $paren_stmt_keywords = array(
		'if'    => 1,
		'for'   => 1,
		'while' => 1,
		'with'  => 1,
	);

	/** Words after which a "/" starts a regular expression instead of a division. */
	private static $regex_keywords = array(
		'return'     => 1,
		'typeof'     => 1,
		'instanceof' => 1,
		'in'         => 1,
		'of'         => 1,
		'new'        => 1,
		'delete'     => 1,
		'void'       => 1,
		'throw'      => 1,
		'case'       => 1,
		'do'         => 1,
		'else'       => 1,
		'yield'      => 1,
		'await'      => 1,
	);

	/**
	 * @param string $js Source code.
	 * @return string|null Minified code, or null if the source could not be processed safely.
	 */
	public static function minify( $js ) {
		$js = (string) $js;
		if ( 0 === strncmp( $js, "\xEF\xBB\xBF", 3 ) ) {
			$js = substr( $js, 3 );
		}
		$len   = strlen( $js );
		$i     = 0;
		$out   = '';
		$stack = array();

		$last      = ''; // Last significant character that was written.
		$last2     = ''; // The one before it.
		$word      = ''; // The last token, if it was a word (identifier, keyword, number).
		$was_regex = false;
		$after_stmt_paren = false; // The last token was the ")" that closes if/for/while/with ( ... ).
		$ws        = false; // Whitespace seen since the last token.
		$nl        = false; // ...and it contained a line break.
		$glue      = false; // Output already ends with a newline (after a kept comment).
		$wmask     = self::word_mask();

		while ( $i < $len ) {
			$c = $js[ $i ];

			// ---- Whitespace.
			if ( ' ' === $c || "\t" === $c || "\n" === $c || "\r" === $c || "\f" === $c || "\v" === $c ) {
				$n  = strspn( $js, " \t\r\n\f\v", $i );
				$ws = true;
				if ( ! $nl && false !== strpbrk( substr( $js, $i, $n ), "\r\n" ) ) {
					$nl = true;
				}
				$i += $n;
				continue;
			}

			// ---- Comments.
			if ( '/' === $c && $i + 1 < $len ) {
				$d = $js[ $i + 1 ];
				if ( '/' === $d ) {
					$i += strcspn( $js, "\r\n", $i );
					$ws = true;
					continue;
				}
				if ( '*' === $d ) {
					$end = strpos( $js, '*/', $i + 2 );
					if ( false === $end ) {
						return null;
					}
					$comment = substr( $js, $i, $end + 2 - $i );
					$i       = $end + 2;
					$keep    = ( isset( $comment[2] ) && '!' === $comment[2] ) || false !== strpos( $comment, '@license' ) || false !== strpos( $comment, '@preserve' );
					// Only keep a comment between statements, never inside an expression.
					if ( $keep && ( '' === $last || false !== strpos( ';{}', $last ) ) ) {
						if ( '' !== $out && "\n" !== substr( $out, -1 ) ) {
							$out .= "\n";
						}
						$out .= $comment . "\n";
						$ws   = false;
						$nl   = false;
						$glue = true;
					} else {
						$ws = true;
						if ( false !== strpbrk( $comment, "\r\n" ) ) {
							$nl = true;
						}
					}
					continue;
				}
			}

			// ---- One token.
			$type = 'punct';
			if ( '"' === $c || "'" === $c ) {
				$end = self::scan_string( $js, $len, $i );
				if ( false === $end ) {
					return null;
				}
				$tok  = substr( $js, $i, $end - $i );
				$i    = $end;
				$type = 'string';
			} elseif ( '`' === $c ) {
				$end = self::scan_template( $js, $len, $i );
				if ( false === $end ) {
					return null;
				}
				$tok  = substr( $js, $i, $end - $i );
				$i    = $end;
				$type = 'template';
			} elseif ( '/' === $c && ( $after_stmt_paren || self::regex_allowed( $last, $last2, $word ) ) ) {
				$end = self::scan_regex( $js, $len, $i );
				if ( false === $end ) {
					return null;
				}
				$tok  = substr( $js, $i, $end - $i );
				$i    = $end;
				$type = 'regex';
			} else {
				$n = strspn( $js, $wmask, $i );
				if ( $n > 0 ) {
					$tok  = substr( $js, $i, $n );
					$i   += $n;
					$type = 'word';
				} else {
					$tok = $c;
					$i++;
					if ( '(' === $c || '[' === $c || '{' === $c ) {
						// "S" marks a "(" that opens an if/for/while/with head.
						$stack[] = ( '(' === $c && '' !== $word && isset( self::$paren_stmt_keywords[ $word ] ) ) ? 'S' : $c;
					} elseif ( ')' === $c || ']' === $c || '}' === $c ) {
						$open = array_pop( $stack );
						$stmt = ( 'S' === $open );
						if ( $stmt ) {
							$open = '(';
						}
						if ( null === $open || ( '(' === $open ? ')' : ( '[' === $open ? ']' : '}' ) ) !== $c ) {
							return null;
						}
					}
				}
			}

			// ---- Separator between the previous token and this one.
			if ( '' !== $out && ! $glue && $ws ) {
				$first = $tok[0];
				if ( $nl ) {
					$peek = ( 'punct' === $type && $i < $len ) ? $js[ $i ] : '';
					if ( self::newline_removable( $last, $last2, $tok, $first, $peek ) ) {
						$out .= self::needs_space( $last, $first, $was_regex ) ? ' ' : '';
					} else {
						$out .= "\n";
					}
				} elseif ( self::needs_space( $last, $first, $was_regex ) ) {
					$out .= ' ';
				}
			}

			$out      .= $tok;
			$tl        = strlen( $tok );
			$last2     = $tl > 1 ? $tok[ $tl - 2 ] : $last;
			$last      = $tok[ $tl - 1 ];
			$word      = 'word' === $type ? $tok : '';
			$after_stmt_paren = ! empty( $stmt ) && ')' === $tok;
			$stmt             = false;
			$was_regex = 'regex' === $type;
			$ws        = false;
			$nl        = false;
			$glue      = false;
		}

		if ( ! empty( $stack ) ) {
			return null;
		}
		return '' === $out ? '' : $out . "\n";
	}

	/* ------------------------------------------------------------------
	 * Decisions
	 * ------------------------------------------------------------------ */

	private static function is_word( $c ) {
		if ( '' === $c ) {
			return false;
		}
		$o = ord( $c );
		return ( $o >= 48 && $o <= 57 ) || ( $o >= 65 && $o <= 90 ) || ( $o >= 97 && $o <= 122 ) || 95 === $o || 36 === $o || 92 === $o || $o >= 128;
	}

	private static function word_mask() {
		static $mask = null;
		if ( null === $mask ) {
			$mask = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_$\\';
			for ( $k = 128; $k < 256; $k++ ) {
				$mask .= chr( $k );
			}
		}
		return $mask;
	}

	/** Is a single space required between these two characters to keep them as separate tokens? */
	private static function needs_space( $prev, $next, $prev_was_regex ) {
		if ( self::is_word( $prev ) && self::is_word( $next ) ) {
			return true;
		}
		if ( $prev_was_regex && self::is_word( $next ) ) {
			return true; // "/a/ in b" must not become the flags "in".
		}
		if ( ( '+' === $prev && '+' === $next ) || ( '-' === $prev && '-' === $next ) ) {
			return true; // "a + +b" must not become "a++b".
		}
		if ( '/' === $prev && '/' === $next ) {
			return true; // Would start a comment.
		}
		if ( '<' === $prev && '!' === $next ) {
			return true; // Would look like an HTML comment opener.
		}
		if ( '.' === $next && $prev >= '0' && $prev <= '9' ) {
			return true; // "1 .toString()".
		}
		return false;
	}

	/**
	 * A line break can only be dropped when the code parses identically without it.
	 * Anything uncertain keeps the newline (this is what makes automatic semicolon insertion safe).
	 */
	private static function newline_removable( $last, $last2, $tok, $first, $peek ) {
		// After these characters the statement obviously continues (or a new one has just begun).
		if ( '' === $last || false === strpos( '{([,;:=?&|^<>*%!~+-.', $last ) ) {
			// ...but the line break may stay if the next token cannot continue anything anyway.
			return self::next_continues( $tok, $first, $peek );
		}
		if ( ( '+' === $last || '-' === $last ) && $last2 === $last ) {
			// Postfix "a++" followed by a new statement.
			return self::next_continues( $tok, $first, $peek );
		}
		return true;
	}

	/** Tokens that can never start a statement, so a line break before them is not a statement break. */
	private static function next_continues( $tok, $first, $peek ) {
		if ( 'punct' !== self::kind( $tok ) ) {
			return false;
		}
		if ( false !== strpos( ')]},;:?=&|^<>*%', $first ) ) {
			return true;
		}
		if ( '.' === $first ) {
			return ! ( '' !== $peek && $peek >= '0' && $peek <= '9' );
		}
		if ( '+' === $first || '-' === $first ) {
			return $peek !== $first; // "++" / "--" after a line break starts a new statement.
		}
		return false;
	}

	private static function kind( $tok ) {
		return 1 === strlen( $tok ) && ! self::is_word( $tok ) && '"' !== $tok && "'" !== $tok && '`' !== $tok && '/' !== $tok ? 'punct' : 'other';
	}

	private static function regex_allowed( $last, $last2, $word ) {
		if ( '' === $last ) {
			return true;
		}
		if ( '' !== $word ) {
			return isset( self::$regex_keywords[ $word ] );
		}
		if ( ( '+' === $last || '-' === $last ) && $last2 === $last ) {
			return false; // "i++ / 2" is a division.
		}
		return false !== strpos( '(,=:[!&|?{};+-*%<>~^}', $last );
	}

	/* ------------------------------------------------------------------
	 * Scanners. Each returns the index just after the literal, or false.
	 * ------------------------------------------------------------------ */

	private static function scan_string( $js, $len, $i ) {
		$q = $js[ $i ];
		$j = $i + 1;
		while ( $j < $len ) {
			$j += strcspn( $js, $q . "\\\r\n", $j );
			if ( $j >= $len ) {
				return false;
			}
			$ch = $js[ $j ];
			if ( $ch === $q ) {
				return $j + 1;
			}
			if ( '\\' === $ch ) {
				// Backslash + CRLF is a line continuation.
				$j += ( isset( $js[ $j + 2 ] ) && "\r" === $js[ $j + 1 ] && "\n" === $js[ $j + 2 ] ) ? 3 : 2;
				continue;
			}
			return false; // Raw line break inside a string.
		}
		return false;
	}

	private static function scan_template( $js, $len, $i ) {
		$j = $i + 1;
		while ( $j < $len ) {
			$j += strcspn( $js, "\\`$", $j );
			if ( $j >= $len ) {
				return false;
			}
			$ch = $js[ $j ];
			if ( '\\' === $ch ) {
				$j += 2;
			} elseif ( '`' === $ch ) {
				return $j + 1;
			} elseif ( $j + 1 < $len && '{' === $js[ $j + 1 ] ) {
				$j = self::scan_template_expr( $js, $len, $j + 2 );
				if ( false === $j ) {
					return false;
				}
			} else {
				$j++;
			}
		}
		return false;
	}

	/** Skips the code inside ${ ... } (the opening brace is already consumed). */
	private static function scan_template_expr( $js, $len, $j ) {
		$depth = 1;
		while ( $j < $len ) {
			$ch = $js[ $j ];
			if ( '"' === $ch || "'" === $ch ) {
				$j = self::scan_string( $js, $len, $j );
			} elseif ( '`' === $ch ) {
				$j = self::scan_template( $js, $len, $j );
			} elseif ( '/' === $ch && $j + 1 < $len && '/' === $js[ $j + 1 ] ) {
				$j += strcspn( $js, "\r\n", $j );
				continue;
			} elseif ( '/' === $ch && $j + 1 < $len && '*' === $js[ $j + 1 ] ) {
				$end = strpos( $js, '*/', $j + 2 );
				$j   = false === $end ? false : $end + 2;
			} else {
				if ( '{' === $ch ) {
					$depth++;
				} elseif ( '}' === $ch ) {
					$depth--;
					if ( 0 === $depth ) {
						return $j + 1;
					}
				}
				$j++;
				continue;
			}
			if ( false === $j ) {
				return false;
			}
		}
		return false;
	}

	private static function scan_regex( $js, $len, $i ) {
		$j        = $i + 1;
		$in_class = false;
		while ( $j < $len ) {
			$ch = $js[ $j ];
			if ( '\\' === $ch ) {
				$j += 2;
				continue;
			}
			if ( "\n" === $ch || "\r" === $ch ) {
				return false;
			}
			if ( $in_class ) {
				if ( ']' === $ch ) {
					$in_class = false;
				}
			} elseif ( '[' === $ch ) {
				$in_class = true;
			} elseif ( '/' === $ch ) {
				$j++;
				return $j + strspn( $js, self::word_mask(), $j ); // Flags.
			}
			$j++;
		}
		return false;
	}
}
