<?php
/**
 * Guards the login placeholders used in outgoing emails.
 *
 * @package MagicLogin
 */

namespace MagicLogin;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * An email can mix the site's own template with text typed by a visitor. This
 * class removes the placeholders that would put a login link inside another URL
 * (e.g. https://example.org/?p={{MAGIC_LINK}}) or that a visitor submitted.
 */
class MailPlaceholderGuard {

	/**
	 * Placeholders that turn into a login link.
	 */
	const PLACEHOLDER = '\{\{MAGIC_LINK\}\}';

	/**
	 * Tags that separate text, so a URL cannot continue after them.
	 */
	const BOUNDARY_TAG = '#^</?(?:br|hr|p|div|table|tbody|thead|tr|td|th|ul|ol|li|h[1-6]|center|section|blockquote|body|html)(?![a-z0-9])#i';

	/**
	 * One attribute, read the way a browser reads it: quotes only count right after "name=".
	 */
	const ATTRIBUTE = '(?:=[^ \t\r\n\f/>=]*+|[^ \t\r\n\f/>=]++)(?:[ \t\r\n\f]*+=[ \t\r\n\f]*+(?:"[^"]*+(?:"|\z)|\'[^\']*+(?:\'|\z)|[^ \t\r\n\f>"\'][^ \t\r\n\f>]*+))?+';

	/**
	 * Remove unsafe placeholders from an email message
	 *
	 * @param string $message Email message.
	 *
	 * @return string
	 */
	public static function filter( $message ) {
		if ( ! preg_match( '/' . self::PLACEHOLDER . '/', $message ) ) {
			return $message;
		}

		if ( self::is_submitted_by_visitor() ) {
			return self::remove_all( $message );
		}

		// Removing a placeholder can change where a tag ends, so repeat until nothing changes.
		for ( $i = 0; $i < 10; $i++ ) {
			$before  = $message;
			$message = self::remove_unsafe( self::remove_unsafe( $before, false ), true );

			if ( $before === $message ) {
				return $message;
			}
		}

		return self::remove_all( $message );
	}

	/**
	 * Remove all placeholders, including the URL encoded ones
	 *
	 * A space is left in their place. Otherwise the text around a nested placeholder,
	 * e.g. {{MAGIC{{MAGIC_LINK}}_LINK}}, would join into a new one.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	public static function remove_all( $text ) {
		return (string) preg_replace( '/(?:\{\{|%7B%7B)MAGIC_LINK(?:\}\}|%7D%7D)/i', ' ', $text );
	}

	/**
	 * Whether the current request carries a placeholder sent by someone who can't manage content
	 *
	 * @return bool
	 */
	private static function is_submitted_by_visitor() {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$input = wp_json_encode(
			[
				$_GET,
				$_POST,
				json_decode( (string) file_get_contents( 'php://input' ), true ),
				isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : '',
				isset( $_SERVER['HTTP_REFERER'] ) ? $_SERVER['HTTP_REFERER'] : '',
			],
			JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
		);
		// phpcs:enable

		// Match the bare name, so the way braces are encoded doesn't matter.
		return preg_match( '/MAGIC_LINK/', rawurldecode( (string) $input ) ) && ! current_user_can( 'edit_others_posts' );
	}

	/**
	 * Remove placeholders that are not at the start of a URL
	 *
	 * @param string $message Email message.
	 * @param bool   $outlook Whether to read the content of <!--[if ...]> comments, as Outlook does.
	 *
	 * @return string
	 */
	private static function remove_unsafe( $message, $outlook ) {
		// Split into text (even) and markup (odd): comments, declarations, elements without inner tags, and tags.
		$parts = preg_split(
			'~(' . ( $outlook ? '(?!<!--\[if[^>]*>)' : '' ) . '<!--(?:-?>|.*?(?:--!?>|\z))'
			. '|<(?:[!?]|/(?![a-z]))[^>]*+(?:>|\z)'
			. '|<style\b.*?(?:</style|\z)|<script\b.*?(?:</script|\z)|<title\b.*?(?:</title|\z)'
			. '|</?[a-z][^ \t\r\n\f/>]*+(?:[ \t\r\n\f/]++|' . self::ATTRIBUTE . ')*+(?:>|\z))~is',
			$message,
			-1,
			PREG_SPLIT_DELIM_CAPTURE
		);

		if ( false === $parts ) {
			return self::remove_all( $message );
		}

		$result = '';
		$prefix = ''; // Text since the last whitespace or boundary tag.
		$glued  = ''; // Text since the last whitespace, as it reads once the tags are stripped.

		foreach ( $parts as $index => $part ) {
			if ( $index % 2 ) {
				if ( 0 === strpos( $part, '<!--' ) && ! ( $outlook && 0 === stripos( $part, '<!--[if' ) ) ) {
					$result .= 0 === stripos( $part, '<!--[if' ) ? $part : self::remove_all( $part );
					continue;
				}

				// After these elements, or with another tag inside, a browser may split the rest differently, so don't trust any of it.
				$inner_tag = preg_match( '#^<(?:style|script|title)\b#i', $part ) ? '#<(?!/style|/script|/title|!--)[a-z/!?]#i' : '#<[a-z/!?]#i';
				if (
					preg_match( '#^<(?:!\[CDATA\[|(?:textarea|xmp|iframe|noembed|noframes|plaintext)\b)#i', $part )
					|| preg_match( $inner_tag, $part, $matches, 0, 1 )
				) {
					return $result . self::remove_all( implode( '', array_slice( $parts, $index ) ) );
				}

				$result .= self::filter_tag( $part );
				if ( preg_match( self::BOUNDARY_TAG, $part ) ) {
					$prefix = '';
				}
				continue;
			}

			foreach ( preg_split( '/(' . self::PLACEHOLDER . ')/', $part, -1, PREG_SPLIT_DELIM_CAPTURE ) as $position => $text ) {
				if ( $position % 2 ) {
					if ( ! self::can_start_url( $prefix ) ) {
						$text = ' '; // See remove_all() for the space.
					} elseif ( ! self::can_start_url( $glued ) ) {
						$text = ' ' . $text; // Keep the link apart when a plain text version is made from the HTML.
					}

					$result .= $text;
					$prefix .= '/'; // The following text belongs to this link.
					$glued  .= '/';
					continue;
				}

				$result .= $text;
				$length  = strcspn( strrev( $text ), " \t\r\n\f" );
				$is_word = strlen( $text ) === $length;
				$text    = substr( $text, strlen( $text ) - $length );
				$prefix  = $is_word ? $prefix . $text : $text;
				$glued   = $is_word ? $glued . $text : $text;
			}
		}

		return $result;
	}

	/**
	 * Whether a URL can start right after the given text
	 *
	 * @param string $prefix Text before the placeholder, without whitespace.
	 *
	 * @return bool
	 */
	private static function can_start_url( $prefix ) {
		$prefix = html_entity_decode( $prefix, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$prefix = preg_replace( '/(?<!:)[.?]+$/D', '', $prefix ); // The end of a sentence.

		// The last three are other forms of the dot that browsers accept in domain names.
		return ! preg_match( '#[./\\\\=?@%\#]|\xE3\x80\x82|\xEF\xBC\x8E|\xEF\xBD\xA1#', $prefix );
	}

	/**
	 * Inside a tag, keep a placeholder only at the start of its own attribute
	 *
	 * @param string $tag HTML tag.
	 *
	 * @return string
	 */
	private static function filter_tag( $tag ) {
		if ( ! preg_match( '/' . self::PLACEHOLDER . '/', $tag ) ) {
			return $tag;
		}

		// Styles, scripts, titles and unclosed tags.
		if ( preg_match( '/^<(?:style|script|title)\b|[^>]$/iD', $tag ) ) {
			return self::remove_all( $tag );
		}

		// Split into separators (even) and the tag name and attributes (odd).
		$parts  = (array) preg_split( '~(^<[^ \t\r\n\f/>]*+|' . self::ATTRIBUTE . ')~', $tag, -1, PREG_SPLIT_DELIM_CAPTURE );
		$result = '';

		foreach ( $parts as $index => $part ) {
			// Without whitespace before the attribute, it could be a part of a URL in a plain text email.
			if (
				$index % 2
				&& preg_match( '/[ \t\r\n\f]$/D', $parts[ $index - 1 ] )
				&& preg_match( '/^(href[ \t\r\n\f]*=[ \t\r\n\f]*["\']?[ \t\r\n\f]*\{\{MAGIC_LINK\}\})(.*)$/is', $part, $matches )
			) {
				$result .= $matches[1] . self::remove_all( $matches[2] );
			} else {
				$result .= self::remove_all( $part );
			}
		}

		return $result;
	}
}
