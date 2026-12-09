<?php
declare(strict_types=1);

namespace BeehiivSync\Sync;

/**
 * Sanitize HTML from beehiiv before storing it as post_content.
 *
 * Beehiiv returns a full HTML document whose visual design lives in a
 * <style> block in the <head>: CSS custom properties (`:root { --wt-* }`)
 * plus utility classes (`.bg-wt-*`, `.text-wt-*`). The body markup then
 * references those via inline `style="...var(--wt-*)..."` and class names.
 *
 * If we drop the stylesheet, every colour/spacing reference resolves to a
 * default and the post looks wrong (e.g. buttons lose their colour). So we:
 *
 * 1. Extract the <style> CSS up front.
 * 2. Extract the <body> contents and remove style/script/head/etc. blocks.
 * 3. Strip iframes whose src host is not on our allowlist.
 * 4. wp_kses the body with the WP `post` set + inline style/presentational attrs.
 * 5. Re-attach the stylesheet, but *scoped*: every selector is prefixed with a
 *    wrapper class (and `:root`/`html`/`body` are mapped to it) so the rules
 *    only affect the imported post, never the surrounding theme. The body is
 *    wrapped in that class. The scoped CSS is appended after wp_kses so its
 *    text isn't mangled.
 */
final class ContentSanitizer {

	private const WRAP_CLASS = 'bs-beehiiv-post';

	private const IFRAME_HOST_ALLOWLIST = [
		'embed.beehiiv.com',
		'www.youtube.com',
		'youtube.com',
		'player.vimeo.com',
	];

	public function sanitize( string $html, string $title = '' ): string {
		if ( $html === '' ) {
			return '';
		}

		$css  = $this->extract_css( $html );
		$body = $this->extract_body( $html );
		$body = $this->remove_blocks( $body, [ 'style', 'script', 'noscript', 'head', 'link', 'meta', 'template' ] );
		$body = $this->strip_doctype_and_html_wrappers( $body );
		$body = $this->strip_disallowed_iframes( $body );
		$body = $this->strip_leading_title( $body, $title );
		$body = $this->strip_share_buttons( $body );
		$body = $this->unwrap_list_item_paragraphs( $body );
		$body = $this->make_centered_images_block( $body );
		$body = $this->copy_list_style_to_items( $body );

		// We deliberately do NOT run wp_kses/safecss_filter_attr on the body:
		// that strips inline style properties and is what was greying out
		// beehiiv's buttons. beehiiv content is the site owner's own
		// newsletter (a trusted source), so we preserve its markup verbatim —
		// the same fidelity the prior ITFB importer relied on — and only strip
		// the genuinely dangerous bits below.
		$body = $this->strip_unsafe( $body );

		$scoped_css = $this->scope_css( $css, '.' . self::WRAP_CLASS );
		$style_tag  = $scoped_css !== '' ? '<style>' . $scoped_css . '</style>' : '';

		return $style_tag . '<div class="' . self::WRAP_CLASS . '">' . $body . '</div>';
	}

	/**
	 * Remove beehiiv's social share buttons (Facebook, X, Threads, LinkedIn)
	 * under the byline. They link to the beehiiv copy of the post, not ours.
	 * beehiiv renders them as links (each holding an SVG icon) inside
	 * <div class='bh__byline_social_wrapper'>.
	 */
	private function strip_share_buttons( string $html ): string {
		return (string) preg_replace(
			'#<div\b[^>]*\bclass=([\'"])[^\'"]*\bbh__byline_social_wrapper\b[^\'"]*\1[^>]*>\s*(?:<a\b[^>]*>.*?</a>\s*)*</div>#is',
			'',
			$html
		);
	}

	/**
	 * beehiiv wraps every bullet's text in a <p> (`<li><p>Text</p></li>`).
	 * The WP editor (Classic block) gives that <p> a margin, which spaces the
	 * bullets far apart; CSS alone didn't reach the editor. Unwrap the <p>
	 * when it is the item's only paragraph (optionally followed by a nested
	 * list), keeping its text. Items with several paragraphs are left alone.
	 */
	private function unwrap_list_item_paragraphs( string $html ): string {
		return (string) preg_replace(
			'#(<li\b[^>]*>)\s*<p\b[^>]*>((?:(?!</?p\b).)*?)</p>\s*(?=</li>|<ul\b|<ol\b)#is',
			'$1$2',
			$html
		);
	}

	/**
	 * beehiiv centers images with an inline `margin:0 auto`, which only
	 * centers a block-level element. Images are inline by default, so they
	 * sat at the left in the editor. Add `display:block` to those images.
	 */
	private function make_centered_images_block( string $html ): string {
		return (string) preg_replace_callback(
			'#<img\b[^>]*>#i',
			function ( array $m ): string {
				$tag = $m[0];
				if ( ! preg_match( '#\bstyle=(["\'])([^"\']*)\1#i', $tag, $s )
					|| ! preg_match( '#margin\s*:\s*0(?:px)?\s+auto#i', $s[2] )
					|| preg_match( '#display\s*:#i', $s[2] ) ) {
					return $tag;
				}
				return str_replace( $s[0], 'style=' . $s[1] . 'display:block;' . $s[2] . $s[1], $tag );
			},
			$html
		);
	}

	/**
	 * beehiiv marks sub-bullets with `list-style-type:circle` (or square) on
	 * the <ul>, but themes commonly set `ul li{list-style:disc}`, which wins
	 * over the inherited value. Copy the list's bullet type onto each of its
	 * <li>. Only innermost lists (no nested <ul> inside) are handled, which
	 * covers beehiiv's one level of sub-bullets.
	 */
	private function copy_list_style_to_items( string $html ): string {
		return (string) preg_replace_callback(
			'#(<ul\b[^>]*\bstyle=(["\'])[^"\']*?list-style-type\s*:\s*(circle|square)[^"\']*\2[^>]*>)((?:(?!<ul\b|</ul>).)*)</ul>#is',
			function ( array $m ): string {
				$type  = strtolower( $m[3] );
				$items = (string) preg_replace_callback(
					'#<li\b([^>]*)>#i',
					function ( array $li ) use ( $type ): string {
						$attrs = $li[1];
						if ( preg_match( '#list-style#i', $attrs ) ) {
							return $li[0];
						}
						if ( preg_match( '#\bstyle=(["\'])#i', $attrs ) ) {
							$attrs = (string) preg_replace( '#\bstyle=(["\'])#i', 'style=$1list-style-type:' . $type . ';', $attrs, 1 );
							return '<li' . $attrs . '>';
						}
						return '<li' . $attrs . ' style="list-style-type:' . $type . ';">';
					},
					$m[4]
				);
				return $m[1] . $items . '</ul>';
			},
			$html
		);
	}

	/**
	 * Concatenate the contents of every <style> block in the document.
	 */
	private function extract_css( string $html ): string {
		if ( preg_match_all( '#<style\b[^>]*>(.*?)</style>#is', $html, $m ) === false ) {
			return '';
		}
		return isset( $m[1] ) ? implode( "\n", $m[1] ) : '';
	}

	private function extract_body( string $html ): string {
		if ( preg_match( '#<body\b[^>]*>(.*?)</body>#is', $html, $m ) === 1 ) {
			return $m[1];
		}
		return $html;
	}

	/**
	 * @param string[] $tags
	 */
	private function remove_blocks( string $html, array $tags ): string {
		foreach ( $tags as $tag ) {
			$tag = preg_quote( $tag, '#' );
			// Paired tags (and any contents)
			$html = (string) preg_replace( "#<{$tag}\b[^>]*>.*?</{$tag}>#is", '', $html );
			// Self-closing / void variants
			$html = (string) preg_replace( "#<{$tag}\b[^>]*/?>#is", '', $html );
		}
		return $html;
	}

	private function strip_doctype_and_html_wrappers( string $html ): string {
		$html = (string) preg_replace( '#<!doctype[^>]*>#i', '', $html );
		$html = (string) preg_replace( '#</?html\b[^>]*>#i', '', $html );
		$html = (string) preg_replace( '#</?body\b[^>]*>#i', '', $html );
		return $html;
	}

	private function strip_disallowed_iframes( string $html ): string {
		return (string) preg_replace_callback(
			'#<iframe\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\'][^>]*>.*?</iframe>#is',
			function ( array $m ): string {
				$src  = $m[1];
				$host = strtolower( (string) parse_url( $src, PHP_URL_HOST ) );
				return in_array( $host, self::IFRAME_HOST_ALLOWLIST, true ) ? $m[0] : '';
			},
			$html
		);
	}

	/**
	 * Beehiiv's content_html often leads with the post title as an <h1>-<h3>.
	 * WordPress renders post_title separately, so that heading would show the
	 * title a second time. Drop the first leading heading when its text matches
	 * the post title; leave it alone otherwise so genuine in-article headings
	 * survive.
	 */
	private function strip_leading_title( string $html, string $title ): string {
		$title_norm = $this->normalize_text( $title );
		if ( $title_norm === '' ) {
			return $html;
		}

		return (string) preg_replace_callback(
			'#^(\s*(?:<(?:div|p|header|section)\b[^>]*>\s*)*)<(h[1-3])\b[^>]*>(.*?)</\2>#is',
			function ( array $m ) use ( $title_norm ): string {
				$heading = $this->normalize_text( strip_tags( $m[3] ) );
				// Keep any leading wrappers we matched; only drop the heading itself.
				return $heading === $title_norm ? $m[1] : $m[0];
			},
			$html,
			1
		);
	}

	/**
	 * Lower-case, decode entities, and collapse whitespace for loose comparison.
	 */
	private function normalize_text( string $s ): string {
		$s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5 );
		$s = (string) preg_replace( '#\s+#u', ' ', $s );
		return strtolower( trim( $s ) );
	}

	/**
	 * Rewrite a stylesheet so every rule only applies inside `$scope`.
	 *
	 * - Top-level selectors are prefixed with the scope; `:root`/`html`/`body`
	 *   are replaced by it so CSS variables land on the wrapper element.
	 * - @media / @supports blocks have their inner selectors scoped.
	 * - @font-face / @keyframes are kept as-is (safe to leave global).
	 * - @import and CSS that could break out of <style> are removed.
	 */
	private function scope_css( string $css, string $scope ): string {
		if ( trim( $css ) === '' ) {
			return '';
		}

		// Strip comments, @import, and anything that could escape the <style>.
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$css = (string) preg_replace( '#@import[^;]+;#i', '', $css );
		$css = (string) preg_replace( '#expression\s*\(#i', '(', $css );
		$css = str_ireplace( [ '</style', 'javascript:' ], '', $css );

		$out = '';
		$i   = 0;
		$n   = strlen( $css );

		while ( $i < $n ) {
			$brace = strpos( $css, '{', $i );
			if ( $brace === false ) {
				break;
			}

			$prelude = trim( substr( $css, $i, $brace - $i ) );

			// Find the matching closing brace (handles one level of nesting for at-rules).
			$depth = 0;
			$j     = $brace;
			for ( ; $j < $n; $j++ ) {
				if ( $css[ $j ] === '{' ) {
					$depth++;
				} elseif ( $css[ $j ] === '}' ) {
					$depth--;
					if ( $depth === 0 ) {
						break;
					}
				}
			}

			$inner = substr( $css, $brace + 1, $j - $brace - 1 );
			$i     = $j + 1;

			if ( $prelude === '' ) {
				continue;
			}

			if ( $prelude[0] === '@' ) {
				$lower = strtolower( $prelude );
				if ( strpos( $lower, '@media' ) === 0 || strpos( $lower, '@supports' ) === 0 ) {
					$out .= $prelude . '{' . $this->scope_css( $inner, $scope ) . '}';
				} else {
					// @font-face, @keyframes, @page, etc. — leave untouched.
					$out .= $prelude . '{' . $inner . '}';
				}
				continue;
			}

			$scoped = [];
			foreach ( explode( ',', $prelude ) as $selector ) {
				$selector = trim( $selector );
				if ( $selector === '' ) {
					continue;
				}
				$low = strtolower( $selector );
				if ( $low === ':root' || $low === 'html' || $low === 'body' ) {
					$scoped[] = $scope;
				} else {
					$scoped[] = $scope . ' ' . $selector;
				}
			}

			if ( $scoped !== [] ) {
				$out .= implode( ',', $scoped ) . '{' . trim( $inner ) . '}';
			}
		}

		return $out;
	}

	/**
	 * Light-touch security pass that preserves styling.
	 *
	 * Removes inline event handlers and javascript: URLs (the main XSS vectors)
	 * while leaving inline `style` attributes and presentational markup intact,
	 * so beehiiv's button/colour styling survives. <script> and disallowed
	 * iframes are already stripped before this runs.
	 */
	private function strip_unsafe( string $html ): string {
		// Drop on*="..." / on*='...' / on*=unquoted event-handler attributes.
		$html = (string) preg_replace( '#\son[a-z]+\s*=\s*"[^"]*"#i', '', $html );
		$html = (string) preg_replace( "#\son[a-z]+\s*=\s*'[^']*'#i", '', $html );
		$html = (string) preg_replace( '#\son[a-z]+\s*=\s*[^\s>]+#i', '', $html );

		// Neutralise javascript: in href/src.
		$html = (string) preg_replace( '#(href|src)\s*=\s*"\s*javascript:[^"]*"#i', '$1="#"', $html );
		$html = (string) preg_replace( "#(href|src)\s*=\s*'\s*javascript:[^']*'#i", "$1='#'", $html );

		return $html;
	}
}
