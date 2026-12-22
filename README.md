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
- Every ability checks WordPress capabilities, whichever way the assistant signs in. A dedicated Editor account is the recommended set-up.
- Assistants that sign in with OAuth get a token for the MCP endpoint only. It cannot be used on any other REST route or in the admin, and the user can revoke it at any time (see [Security model](#security-model)).

## Tools

| MCP tool | Purpose |
|---|---|
| `publishing-desk-get-site-profile` | Language, guidelines, taxonomies with terms, allowed statuses, image availability. Call first. |
| `publishing-desk-save-article` | Create a post from Markdown, or update one you created earlier. |
| `publishing-desk-generate-image` | Generate an image and store it with full metadata. |
| `publishing-desk-preview-image` | Return the image as MCP image content, so the assistant and the user can see it. Its current alt text, title, caption and description travel in the image block's `_meta`. |
| `publishing-desk-import-image` | Store an existing image from a URL or base64. |
| `publishing-desk-list-media` | Images in the media library, newest first, with their IDs and text fields. Search by title, caption, description or file name, or list only images without alt text. |
| `publishing-desk-update-image` | Change the alt text, title, caption or description of any image in the media library, including ones uploaded by hand. |
| `publishing-desk-delete-image` | Discard an unused image the tool created. |
| `publishing-desk-list-articles` | Posts with status, dates and links, most recently modified first, or newest publication date first with `orderby: "date"`. |
| `publishing-desk-get-article` | One post's content, footnotes, terms and image. |

## Requirements

- WordPress 6.9 or later (Abilities API), PHP 8.1 or later, the `dom` extension
- The [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin, active
- HTTPS. Application Passwords and OAuth both refuse plain HTTP outside a `local` environment.

## Installation

**With Composer** (Bedrock-style or Composer-managed sites):

```bash
composer config allow-plugins.automattic/jetpack-autoloader true
composer require artetecha/publishing-desk
wp plugin activate mcp-adapter publishing-desk
```

This also installs the [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin (`wordpress/mcp-adapter`), so do not add `wpackagist-plugin/mcp-adapter` as well. The adapter uses the `automattic/jetpack-autoloader` Composer plugin, which your project has to allow, as the first line does.

Your site must load Composer's autoloader (most Composer-managed set-ups do this in `wp-config.php`), because the plugin depends on `league/commonmark`. MCP Adapter also needs this in `wp-config.php`, before WordPress loads:

```php
define( 'WP_MCP_AUTOLOAD', false );
```

Without it, MCP Adapter looks for an autoloader inside its own plugin directory. A Composer-managed site never has one there, so the adapter stops loading and Publishing Desk has no MCP endpoint. With the constant set, the adapter's classes come from your project's autoloader.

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
| `PUBLISHING_DESK_OAUTH_DCR` | `true` | Allow Dynamic Client Registration, for OAuth clients that predate Client ID Metadata Documents. |
| `PUBLISHING_DESK_OAUTH_ACCESS_TTL` | `3600` | OAuth access token lifetime, in seconds. |
| `PUBLISHING_DESK_OAUTH_REFRESH_TTL` | `2592000` | OAuth refresh token lifetime, in seconds (30 days). Each refresh starts it again. |
| `PUBLISHING_DESK_OAUTH_TRUSTED_CLIENT_HOSTS` | (empty) | If set, only OAuth clients from these hosts may connect. Use an array, or a comma-separated string as an environment variable. The host is the `client_id` URL's host for metadata-document clients, and the redirect URI's host for registered clients. |
| `PUBLISHING_DESK_TRUST_FORWARDED_PROTO` | `false` | Treat `X-Forwarded-Proto: https` as HTTPS on the OAuth endpoints. Turn it on only behind a proxy that always sets this header (see [Behind a proxy or CDN](#behind-a-proxy-or-cdn)). |

Write the editorial guidelines under **Settings → Publishing Desk**, or with `wp option update publishing_desk_guidelines "…"`.

## Connecting an assistant

The endpoint is `https://example.com/wp-json/publishing-desk/mcp` (Streamable HTTP). There are two ways to sign in, and both work on the same endpoint.

### Sign in with OAuth

Clients that support MCP's OAuth flow need only the endpoint URL. This includes claude.ai custom connectors, Claude Code, MCP Inspector and other web and desktop apps. The client sends you to your WordPress site, where you log in as usual and approve the connection. Each user connects with their own account.

```bash
claude mcp add --transport http publishing-desk https://example.com/wp-json/publishing-desk/mcp
```

The consent screen appears on every connection. It shows the app's name and the host it really comes from, the account you are signed in as, and what the app will be able to do. Connected apps appear under **Users → Profile → Connected apps**, where you can revoke them. Administrators see everyone's connections under **Settings → Publishing Desk**.

### Application Password (HTTP header)

For clients configured with a fixed `Authorization` header, and for automation, create an Application Password under **Users → Profile** and authenticate with HTTP Basic credentials:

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

**Plain HTTP (n8n, scripts):** the JSON-safe abilities are also available through the Abilities REST API, for example `POST /wp-json/wp-abilities/v1/abilities/publishing-desk/save-article/run` with `{"input": {…}}`.

### Behind a proxy or CDN

These paths must reach WordPress (PHP) and must not be cached or blocked by a CDN or WAF:

| Path | Used for |
|---|---|
| `/.well-known/oauth-protected-resource` and `/.well-known/oauth-protected-resource/wp-json/publishing-desk/mcp` | Protected Resource Metadata (RFC 9728) |
| `/.well-known/oauth-authorization-server` | Authorization Server Metadata (RFC 8414) |
| `/publishing-desk/oauth/authorize` | The sign-in and consent page |
| `/wp-json/publishing-desk/mcp` | The MCP endpoint (authenticated `POST`, `GET` and `DELETE`) |
| `/wp-json/publishing-desk/oauth/*` | Token, registration and revocation endpoints |

Some servers have rules that serve `/.well-known/` from disk and return 404 for anything missing. Those rules must pass these two documents to `index.php`. On a subdirectory install (`https://example.com/blog`), the metadata URLs that clients build start at the host root, for example `/.well-known/oauth-authorization-server/blog`. The server for the root of the host must send them to the WordPress install. With plain permalinks, the authorization page is `/?publishing-desk-oauth=authorize` instead of the clean path, and the REST URLs use `?rest_route=`. The metadata documents always advertise the right URLs.

The OAuth endpoints refuse plain HTTP, so WordPress has to know when a request arrived over HTTPS. If TLS ends at a proxy or CDN (Cloudflare, a load balancer, Upsun's router), check that `is_ssl()` is true for HTTPS requests. If it isn't, add this to `wp-config.php` above "That's all, stop editing!":

```php
if ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO'] ) {
	$_SERVER['HTTPS'] = 'on';
}
```

Only do this when the proxy always sets or overwrites `X-Forwarded-Proto`. Alternatively, set `PUBLISHING_DESK_TRUST_FORWARDED_PROTO`, which applies the same rule to the OAuth endpoints only. On Apache with PHP-FPM or CGI, the `Authorization` header can be dropped before it reaches PHP. Add `CGIPassAuth On` (or the usual `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]`). Both Application Passwords and OAuth need the header.

Behind a proxy, every request also arrives from the proxy's address. The Dynamic Client Registration limit (10 an hour per address) would then be shared by everyone. Tell Publishing Desk which header holds the visitor's address, again only if the proxy always sets it. For example, in a must-use plugin:

```php
add_filter( 'publishing_desk_oauth_client_ip', function ( $ip ) {
	return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $ip; // Cloudflare. Elsewhere, the address your proxy appends to X-Forwarded-For.
} );
```

### Security model

- **One server, your login.** The WordPress site is both the OAuth authorization server and the protected resource. Users sign in with their WordPress account; there is no external identity provider. The token's single scope, `publishing-desk`, grants nothing by itself: WordPress capabilities decide what each tool may do, exactly as with Application Passwords. A user needs `edit_posts` to connect at all.
- **Clients.** The preferred way is a Client ID Metadata Document: the `client_id` is an https URL that publishes the client's name and redirect URIs. That document is fetched with a 5-second timeout and a 64 KB limit. Redirects are not followed, and private and loopback addresses are blocked. Dynamic Client Registration is still on by default for older clients. It is rate-limited to 10 registrations per IP address per hour (behind a proxy, see the `publishing_desk_oauth_client_ip` filter above), and a registration not used within a day is deleted. Its names are self-declared, and the consent screen says so. Redirect URIs must be https, or http on a loopback address. They must match exactly, except for the port of a loopback redirect.
- **The flow.** Authorization code with PKCE (S256 only) and resource indicators (RFC 8707). An invalid `client_id` or `redirect_uri` shows an error page and never redirects. Authorization responses carry `iss` (RFC 9207). The consent page cannot be framed.
- **Tokens.** Tokens are opaque random values with recognisable prefixes, `pdat_` for access and `pdrt_` for refresh, so secret scanners catch leaks. Only their SHA-256 hashes are stored. Access tokens last an hour and work only on the MCP endpoint, only in the `Authorization` header. The route is checked again at dispatch, so no other REST route, batch request, admin screen or admin-ajax call accepts them. Refresh tokens rotate on every use. Reusing an old one revokes every token from that sign-in, and so does reusing an authorization code. Changing or resetting a password revokes all of that user's tokens, and deleting a user deletes them. Unused codes expire after 10 minutes.
- **Not included:** OpenID Connect, `private_key_jwt`, consent per tool, more than one scope, and network-wide clients on multisite.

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

**OAuth smoke test.** This drives the full OAuth flow through the real login and consent pages. It covers discovery, registration, authorization, tokens, refresh rotation, metadata-document clients and every refusal. It needs two more servers: a static one for client metadata documents, and the same site as `production` to check that plain HTTP is refused.

```bash
mkdir -p build/cimd
php -S 127.0.0.1:8081 -t build/cimd &
PD_TEST_ENVIRONMENT=production php -S 127.0.0.1:8082 -t build/wp &
wp --path=build/wp user update admin --user_pass=local-test-password
WP_PATH=build/wp CIMD_DIR=build/cimd ADMIN_PASS=local-test-password npm run oauth-smoke
```

A scheduled CI job also runs the block validation every week against the newest `@wordpress/blocks` and `@wordpress/block-library`, so a markup change in the editor shows up before it reaches users. Each release builds `publishing-desk.zip`, installs it into a fresh site and runs the converter tests against it before publishing.

## Roadmap

- Sideloading images referenced inside the article body
- More image providers

## Licence

GPL-2.0-or-later, like WordPress.
