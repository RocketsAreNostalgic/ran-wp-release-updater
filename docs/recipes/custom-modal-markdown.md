# Custom View details modal and Markdown

**Release updater technical documentation** · Rockets Are Nostalgic

---

Use this recipe when you want WordPress's **View version … details** modal to render fuller Markdown than the built-in subset, or to add icons, banners, and extra tabs. **This filter runs for plugins' View details modal only, not themes.**

By default, the updater renders a zero-dependency safe Markdown subset (`##`–`####`, `-`/`*` lists, paragraphs, `` `code` ``, `**bold**`, `https://` links) capped at 16 KiB with all `<img>` tags stripped. Only hook this filter when you need formatting or sections the default modal omits.

## What you need

- A plugin registered with the release updater (for example `example-plugin/example-plugin.php`).
- A Markdown renderer bundled in your plugin and **prefixed into your own namespace** (with PHP-Scoper or Strauss) so two plugins bundling different versions never clash.
- Local icon or banner images inside your plugin folder.

## 1. Hook `ran_wp_release_updater_package_details_v1`

Add this filter alongside your updater registration:

```php
<?php

add_filter(
	'ran_wp_release_updater_package_details_v1',
	static function ( object $details, array $context ): object {
		// Always check package_file: several plugins can share one copy of this library.
		if ( 'example-plugin/example-plugin.php' !== $context['package_file'] ) {
			return $details;
		}

		if ( '' !== trim( $context['raw_notes'] ) ) {
			// raw_notes is untrusted remote text (capped at 16 KiB); enable safe mode.
			$converter = new \ExamplePlugin\Vendor\League\CommonMark\CommonMarkConverter(
				array(
					'html_input'         => 'strip',
					'allow_unsafe_links' => false,
				)
			);
			$html      = (string) $converter->convert( $context['raw_notes'] );
			// Strip remote images so opening View details never contacts third-party hosts.
			$html      = (string) preg_replace( '#<img\b[^>]*>#i', '', $html );
			if ( is_string( $context['release_url'] ) && '' !== $context['release_url'] ) {
				$html .= '<p><a href="' . htmlspecialchars( $context['release_url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '">View full release notes</a></p>';
			}
			$details->sections['changelog'] = $html;
		}

		$details->sections['faq'] = '<h3>Does this keep my settings?</h3><p>Yes. Updating replaces plugin files only.</p>';
		$details->icons           = array( '1x' => plugins_url( 'assets/icon-128x128.png', __FILE__ ) );
		$details->banners         = array( 'low' => plugins_url( 'assets/banner-772x250.png', __FILE__ ) );

		return $details;
	},
	10,
	2
);
```

Why each guard matters:

- **Check `$context['package_file']` first.** Coexisting plugins share one runtime and one filter; skipping the guard alters other plugins' modals.
- **Enable your renderer's safe mode.** `$context['raw_notes']` is untrusted remote text truncated to 16,384 bytes (16 KiB) on a UTF-8 boundary. In `league/commonmark`, set `'html_input' => 'strip'` (or `'escape'`) and `'allow_unsafe_links' => false`.
- **Strip remote `<img>` tags from notes.** Post-filter sanitization allows `img[src,alt]` so your plugin can display local screenshots via `plugins_url()`. If your Markdown renderer emits `<img src="https://...">` from `raw_notes`, viewing details makes the admin's browser contact those third-party servers.

## 2. Know what survives post-filter `wp_kses()`

After your filter returns, the updater runs `wp_kses()` on every section and restores locked fields:

| Output from your filter | Result after sanitization |
| --- | --- |
| `h2`, `h3`, `h4`, `p`, `ul`, `ol`, `li`, `code`, `pre`, `strong`, `em`, `blockquote`, `br`, `hr` | **Kept** (without attributes). |
| `a` with `https://` `href` | **Kept**, rewritten to `<a href="..." rel="noopener noreferrer">`. Non-`https://` links are unwrapped; `target` and other attributes are stripped. |
| `img` with `src` and `alt` | **Kept** for `https://` or same-site (`plugins_url()` / `content_url()`) URLs. `data:` URIs and URLs with `()'";{}<>\s` are dropped. |
| `h1`, `h5`, `h6`, `table` (`thead`/`tbody`/`tr`/`th`/`td`), `del`, `s`, `input`, `div`, `span` | **Tag stripped** (inner text remains). Start headings at `##` and use lists instead of tables. |
| All `id` and `class` attributes | **Stripped** (including heading anchors and `<code class="language-php">`). |
| `slug`, `version`, `download_link`, `external` | **Locked** and always restored. `contributors` and `ratings` are removed. |

Section keys must match `a–z`, `0–9`, `_`, or `-` (1–64 bytes); `homepage` and `donate_link` require `https://`.

## How do I know it worked?

1. Install an older version of your plugin on a WordPress site with a newer release published.
2. Open **Plugins**, click **Check for updates**, then click **View version … details**.
3. Confirm your rendered changelog, **FAQ** tab, icon, and banner appear, and that another updater-managed plugin's modal stays untouched.

## When something goes wrong

| Symptom or code | Likely cause | Fix |
| --- | --- | --- |
| Filter never runs | Target is a theme, no newer release (`no_newer_candidate`), `policy_disabled` / `policy_forced_off`, or `filesystem_unsupported`. | Verify an active plugin target with an offered update on a `direct` filesystem site. |
| Another plugin's modal changed | Missing `$context['package_file']` guard. | Return `$details` immediately for other plugins. |
| Tables, `#` headings, strikethrough, or classes vanished | Stripped by post-filter `wp_kses()`. | Use `##`–`####`, bullet lists, and plain code blocks. |
| Icons or banners missing | `data:` URI, cross-host `http://`, or disallowed URL characters. | Serve icons and banners via `plugins_url()`. |

Malformed or oversized notes never block discovery or installation.

## Where next

- [Integrating the release updater](../integration.md#release-notes-view-details-modal-and-admin-tools): built-in modal behavior and `icons`/`banners` options on `plugin()`.
- [Using another release host](../other-hosts.md): supplying `notes` or `changelog_html` from `releases.json` or a custom source.
- [Failure codes](../failure-codes.md): look up why an update is not offered.
