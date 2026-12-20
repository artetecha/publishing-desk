# Publishing Desk

Publishing Desk lets any AI assistant that speaks the [Model Context Protocol](https://modelcontextprotocol.io) hand a finished article to WordPress, so you no longer copy, paste, tag and upload by hand.

You write with the assistant. When the piece is ready, you say "send it to the blog". The assistant reads the site's categories, tags and editorial guidelines, generates a hero image with its alt text, caption and description, and saves the post as a **draft**. It then gives you a preview link, and you publish it.

It is a WordPress plugin built on the core [Abilities API](https://make.wordpress.org/core/2025/11/10/abilities-api-in-wordpress-6-9/) and the official [MCP Adapter](https://github.com/WordPress/mcp-adapter). The site itself is the MCP server: there is no separate service to host, and no client is privileged. It works the same from Claude, ChatGPT, LibreChat, Cursor or a local model, and the same abilities are reachable over plain REST for tools such as n8n.

## What it does

- **Markdown to real blocks.** Converts CommonMark plus tables, strikethrough and task lists into paragraph, heading, list, quote, code, table, separator and image blocks. The output passes the block editor's own validator, so posts open without "unexpected content" warnings.
- **Native footnotes.** Markdown `[^1]` footnotes become WordPress core footnotes, editable in the editor.
- **Quote attributions.** A blockquote that ends with a paragraph starting "— " stores that line as the quote's citation.
- **Uses your taxonomy, not a new one.** Assistants see every category, tag and custom post taxonomy (for example Series) with usage counts. Unknown categories are refused, with the valid list, before anything is written. New tags are created and reported.
- **Generated hero images, fully described.** Images are generated on the server through a swappable provider (OpenRouter by default), down-scaled and stored as WebP. Alt text, title, caption and description are filled in, and the prompt and model are recorded for provenance. The assistant can preview the image before it uses it.
- **Translations across sites.** Links a post to its versions in other languages, even on other domains, and prints `hreflang` alternates.
- **Search description.** Prints the excerpt as the meta description when no SEO plugin does.
- **Editorial guidelines.** Free text the site owner writes once (spelling, Bible version, tag policy, image style). Every assistant reads it before preparing a post.

## Safe by default

- Assistants create **drafts** or **pending** posts. Scheduling needs the `publish_posts` capability. Publishing directly is off unless the site owner sets `PUBLISHING_DESK_ALLOW_PUBLISH`.
- Live posts cannot be changed through the tool unless publishing is allowed.
- Agent content always passes through `wp_kses_post()`, even for administrators. A prompt-injected `<script>` cannot reach a page because an admin's key was used (filter: `publishing_desk_filter_content`).
- `delete-image` only removes images the tool created and that no post uses.
- Every ability checks WordPress capabilities. A dedicated Editor account with its own Application Password is the recommended set-up.

## Tools

| MCP tool | Purpose |
|---|---|
| `publishing-desk-get-site-profile` | Language, guidelines, taxonomies with terms, allowed statuses, image availability. Call first. |
| `publishing-desk-save-article` | Create a post from Markdown, or update one you created earlier. |
| `publishing-desk-generate-image` | Generate an image and store it with full metadata. |
| `publishing-desk-preview-image` | Return the image as MCP image content, so the assistant and the user can see it. |
| `publishing-desk-import-image` | Store an existing image from a URL or base64. |
| `publishing-desk-delete-image` | Discard an unused image the tool created. |
| `publishing-desk-list-articles` | Recent posts with status and links. |
| `publishing-desk-get-article` | One post's content, footnotes, terms and image. |

## Requirements

- WordPress 6.9 or later (Abilities API), PHP 8.1 or later, the `dom` extension
- The [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin, active
- HTTPS (Application Passwords require it outside local environments)

## Installation

**With Composer** (Bedrock-style or Composer-managed sites):

```bash
composer config allow-plugins.automattic/jetpack-autoloader true
composer require artetecha/publishing-desk
wp plugin activate mcp-adapter publishing-desk
```

This also installs the [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin (`wordpress/mcp-adapter`), so do not add `wpackagist-plugin/mcp-adapter` as well. The adapter uses the `automattic/jetpack-autoloader` Composer plugin, which your project has to allow, as the first line does.

Your site must load Composer's autoloader (most Composer-managed set-ups do this in `wp-config.php`), because the plugin depends on `league/commonmark`.

**From a release zip:** download `publishing-desk.zip` from the releases page. It bundles its other dependencies, but not MCP Adapter: install and activate [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) from the plugin directory first, then install Publishing Desk like any plugin.

## Configuration

Set any of these as a PHP constant in `wp-config.php`, or as an environment variable of the same name. The `publishing_desk_config` filter has the last word.

| Setting | Default | |
|---|---|---|
| `PUBLISHING_DESK_OPENROUTER_API_KEY` | (none) | Enables image generation. Keep it in an environment variable. |
| `PUBLISHING_DESK_IMAGE_MODEL` | `google/gemini-2.5-flash-image` | Any OpenRouter image model ID. |
| `PUBLISHING_DESK_IMAGE_PROVIDER` | `openrouter` | Select a provider registered via `publishing_desk_image_providers`. |
| `PUBLISHING_DESK_IMAGE_FORMAT` | `webp` | `webp`, `jpeg` or `original`. |
| `PUBLISHING_DESK_IMAGE_MAX_WIDTH` | `2048` | Larger images are down-scaled. |
| `PUBLISHING_DESK_IMAGE_QUALITY` | `82` | Encoder quality. |
| `PUBLISHING_DESK_ALLOW_PUBLISH` | `false` | Let assistants publish immediately. |
| `PUBLISHING_DESK_ALLOW_SCHEDULE` | `true` | Let assistants schedule, for users who can publish. |
| `PUBLISHING_DESK_META_DESCRIPTION` | `true` | Print the excerpt as the meta description when no SEO plugin is active. |

Write the editorial guidelines under **Settings → Publishing Desk**, or with `wp option update publishing_desk_guidelines "…"`.

## Connecting an assistant

The endpoint is `https://example.com/wp-json/publishing-desk/mcp` (Streamable HTTP). Create an Application Password under **Users → Profile**, and authenticate with HTTP Basic credentials:

```bash
AUTH=$(printf '%s' 'editor-user:xxxx xxxx xxxx xxxx xxxx xxxx' | base64)
```

**Claude Code**

```bash
claude mcp add --transport http publishing-desk https://example.com/wp-json/publishing-desk/mcp \
  --header "Authorization: Basic $AUTH"
```

**JSON-configured clients** (LibreChat, Cursor, Cherry Studio and others; the key names vary slightly):

```json
{
  "mcpServers": {
    "publishing-desk": {
      "type": "streamable-http",
      "url": "https://example.com/wp-json/publishing-desk/mcp",
      "headers": { "Authorization": "Basic BASE64_CREDENTIALS" }
    }
  }
}
```

**Clients that only run local (stdio) servers:** bridge with [`mcp-remote`](https://www.npmjs.com/package/mcp-remote):

```json
{ "command": "npx", "args": ["mcp-remote", "https://example.com/wp-json/publishing-desk/mcp", "--header", "Authorization:Basic BASE64_CREDENTIALS"] }
```

**Web chat apps that accept custom connectors** only by OAuth cannot use Application Passwords yet. OAuth support is on the roadmap. Where an app accepts a fixed request header, use the Basic header above.

**Plain HTTP (n8n, scripts):** the JSON-safe abilities are also available through the Abilities REST API, for example `POST /wp-json/wp-abilities/v1/abilities/publishing-desk/save-article/run` with `{"input": {…}}`.

If a CDN or WAF (Cloudflare, for instance) sits in front of the site, allow authenticated `POST` requests to `/wp-json/publishing-desk/mcp`.

## Adding an image provider

```php
add_filter( 'publishing_desk_image_providers', function ( array $providers ) {
	$providers['my-provider'] = new My_Provider(); // implements PublishingDesk\Images\ImageProvider
	return $providers;
} );
```

Then set `PUBLISHING_DESK_IMAGE_PROVIDER` to `my-provider`.

## Development

CI runs the checks below on every push and pull request. You can run the same ones locally. You need PHP 8.1+ with the `dom`, `gd` and `pdo_sqlite` extensions, plus Composer, [WP-CLI](https://wp-cli.org/) (as `wp`) and Node 22. No database server or Docker is needed.

```bash
composer install
npm ci
```

**Coding standards.** PHPCS with the WordPress Coding Standards, configured in `phpcs.xml.dist`:

```bash
composer lint
```

**Test site.** `tests/bin/install-wp.sh` installs a throwaway WordPress with SQLite in `build/wp`. It adds MCP Adapter, the Series plugin (for a custom taxonomy), this checkout as a symlink, and a fake image provider (`tests/support/fake-image-provider.php`), so no image API key is needed:

```bash
composer test:install                                      # WP_VERSION=6.9 or WP_TEST_DIR=… to change
```

**Converter tests.** These convert `tests/fixtures/*.md`, check the result and write `tests/output/*.html`:

```bash
composer test
```

**Block validation.** This runs the block editor's own validator over that output:

```bash
npm run validate-blocks
```

**MCP smoke test.** This drives the MCP endpoint end to end: handshake, tool list, image generation and preview, saving the fixture article, and the refusals.

```bash
php -S 127.0.0.1:8080 -t build/wp &
export WP_PATH=build/wp
export MCP_AUTH="admin:$(wp --path=build/wp eval 'echo WP_Application_Passwords::create_new_application_password( 1, array( "name" => "local" ) )[0];')"
npm run mcp-smoke
```

A scheduled CI job also runs the block validation every week against the newest `@wordpress/blocks` and `@wordpress/block-library`, so a markup change in the editor shows up before it reaches users. Each release builds `publishing-desk.zip`, installs it into a fresh site and runs the converter tests against it before publishing.

## Roadmap

- OAuth 2.1 (authorisation code with PKCE and dynamic client registration), so web chat apps can connect by signing in to WordPress
- Sideloading images referenced inside the article body
- More image providers

## Licence

GPL-2.0-or-later, like WordPress.
