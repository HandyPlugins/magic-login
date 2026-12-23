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
	const BOUNDARY_TAG = '#^</?(?:a|br|hr|p|div|table|tbody|thead|tr|td|th|ul|ol|li|h[1-6]|center|section|blockquote|body|html|head|style|title|!)(?![a-z0-9])#i';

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

		return self::remove_unsafe( $message );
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
	 *
	 * @return string
	 */
	private static function remove_unsafe( $message ) {
		// Split into text (even) and tags (odd). As in HTML, quotes only matter after "=".
		$parts = preg_split( '#(<[a-z/!](?:[^>=]++|=\s*"[^"]*"|=\s*\'[^\']*\'|=)*+>)#i', $message, -1, PREG_SPLIT_DELIM_CAPTURE );

		if ( false === $parts ) {
			return self::remove_all( $message );
		}

		$result = '';
		$prefix = ''; // Text since the last whitespace or boundary tag.

		foreach ( $parts as $index => $part ) {
			if ( $index % 2 ) {
				$result .= self::filter_tag( $part );
				if ( preg_match( self::BOUNDARY_TAG, $part ) ) {
					$prefix = '';
				}
				continue;
			}

			foreach ( preg_split( '/(' . self::PLACEHOLDER . ')/', $part, -1, PREG_SPLIT_DELIM_CAPTURE ) as $position => $text ) {
				if ( $position % 2 ) {
					$result .= self::can_start_url( $prefix ) ? $text : ' '; // See remove_all() for the space.
					$prefix .= '/'; // The following text belongs to this link.
					continue;
				}

				$result .= $text;
				$length  = strcspn( strrev( $text ), " \t\r\n\f" );
				$prefix  = strlen( $text ) === $length ? $prefix . $text : substr( $text, strlen( $text ) - $length );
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
		return ! preg_match( '#[./\\\\=?@%\#]#', html_entity_decode( $prefix, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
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

		$result = '';
		$parts  = preg_split( '/([^\s>\/=]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))/', $tag, -1, PREG_SPLIT_DELIM_CAPTURE );

		foreach ( (array) $parts as $part ) {
			if ( preg_match( '/^(href\s*=\s*["\']?\s*\{\{MAGIC_LINK\}\})(.*)$/is', $part, $matches ) ) {
				$result .= $matches[1] . self::remove_all( $matches[2] );
			} else {
				$result .= self::remove_all( $part );
			}
		}

		return $result;
	}
}
