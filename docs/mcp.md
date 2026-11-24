# Connect your site to an MCP client

Connect Claude Code, Claude Desktop, Cursor, or another MCP client to your
site's PaywallProject tools. MCP is optional. It needs WordPress 6.9 or newer
and the free [WordPress MCP Adapter](https://wordpress.org/plugins/mcp-adapter/)
plugin. PaywallProject itself still supports WordPress 6.5.
This guide was tested with MCP Adapter 0.7.1.

## Quickstart

Open PaywallProject → Settings → AI and MCP. The checklist at the top shows
what is ready. Then follow the three steps on that screen.

1. Install the Adapter. Click Install MCP Adapter. PaywallProject downloads the
   plugin from WordPress.org and activates it. Skip this step if the checklist
   already shows the Adapter as active.
2. Connect. Choose your app and click Connect. WordPress creates an
   Application Password for your account and shows it once, already filled in
   to every app's setup.
3. Pick your app, then paste or click. Choose the tab for your app, copy its
   setup, and click Test connection. A working connection reports
   `Connected: N tools available.`, where N is the number of tools.

Each app tab works like this:

- Claude Code: copy the command and run it once in a terminal. It adds the
  server for every project on that computer. Run `claude mcp list` to check it.
- Cursor: click Add to Cursor and confirm in Cursor. If the button does nothing,
  paste the JSON into `~/.cursor/mcp.json` (all projects) or `.cursor/mcp.json`
  (one project).
- Claude Desktop: download `claude_desktop_config.json`, or copy the JSON into
  Settings → Developer → Edit Config. Restart Claude Desktop. It needs Node.js,
  because Desktop reaches the site through the `@automattic/mcp-wordpress-remote@0.5.4` bridge.
- Other MCP clients: use the URL and the Authorization header shown.

The connection acts as you, with your permissions. Your app can do what your
WordPress account can do, and nothing more. Each tool still checks its own
capability when it runs.

## Connect your staff

Give each staff member their own WordPress account with the PaywallProject
Support role (`ppaccess_support`). That role can read subscriber data, edit
profiles, cancel, resume, and change plans, manage article gifts, and resend
support emails. It cannot issue refunds, edit levels or settings, relink Stripe
IDs, create subscribers, or create billing portal links. It has no
PaywallProject screens in wp-admin.

Staff connect themselves. They sign in, open Profile, and use the
PaywallProject MCP section there: Connect, pick an app, and Test connection.
Use an administrator account only when the extra tools are needed.

## Keep the password safe

Every snippet on the setup screen contains your Application Password.

- Do not share a snippet, paste it into a chat, or commit it to a repository.
- The Add to Cursor link carries the password inside the URL. Anyone who sees
  the link can read it. Use the JSON instead if the link might be logged or shared.
- WordPress shows the password once. Reload the page and it is gone. Click
  Connect again for a new one.
- Revoke a connection under Your connections when you stop using an app or a
  snippet leaks. The app stops working at once.

Create one connection per app, so you can revoke one without the others.
PaywallProject never stores or logs the plain password. WordPress keeps only a hash.

## If the test fails

Test connection calls your site's own MCP endpoint with the new password,
the way your app will. It names the fix for each failure:

- MCP Adapter not active: use step 1, or activate it under Plugins.
- Application Passwords turned off: they need HTTPS, and a host setting or
  security plugin can disable them. Turn them back on.
- Authorization header removed: common on Apache with PHP-FPM or FastCGI.
  Add this line to the WordPress section of `.htaccess`, or ask your host to
  pass the Authorization header to PHP:

	```apache
	RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
	```

- Loopback blocked: your host stops the site from calling itself. Apps on other
  computers may still connect, so try one. Site Health → Info shows loopback status.
- Certificate not verified: the test checks your site's SSL certificate before
  it sends the password. Install a valid certificate; your host can help. On a
  local development site, see Testing on a local site below.
- Endpoint redirected: the test never follows a redirect, because that would
  send the password to another address. Set Settings → General → Site Address
  (URL) to the address your site redirects to, for example the https or www one.
- Endpoint on another address: a plugin changed the REST API URL to a host that
  is not your site. The test stops before it sends the password.
- No permission: the account holds no PaywallProject capability. Use an
  administrator, or give the user the PaywallProject Support role.
- WordPress too old: update to 6.9 or newer.
- Password rejected: the connection was revoked. Click Connect again.

### Testing on a local site

Local tools such as Cove, Local, Valet, and mkcert sign certificates with their
own certificate authority. Your browser trusts it, but WordPress checks
certificates against its own bundle, so the test reports that the certificate
couldn't be verified. Add a must-use plugin on the local site that trusts your
local authority for requests to the site itself. Point it at your authority's
root certificate, for example `$(mkcert -CAROOT)/rootCA.pem`, or
`~/Library/Application Support/Caddy/pki/authorities/local/root.crt` for Caddy:

```php
<?php
add_filter(
    'http_request_args',
    static function ( $args, $url ) {
        if ( wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
            $args['sslcertificates'] = '/path/to/root-ca.pem';
        }
        return $args;
    },
    10,
    2
);
```

The test still verifies the certificate; it now trusts your local authority.
If you can't do that, the test also follows WordPress's own filter for loopback
requests. Add `add_filter( 'https_local_ssl_verify', '__return_false' );` to a
must-use plugin to skip the check. Do this on a local site only, never on a
live one.

If Install MCP Adapter reports that file changes are disabled
(`DISALLOW_FILE_MODS`), that the site needs FTP credentials, or that only a
network administrator can install plugins on a multisite network, install the
Adapter by hand. See the next section.

## Advanced / manual setup

Use these steps on sites where the buttons cannot run, or to script a setup.

### Prepare the site

1. Update WordPress to at least 6.9.
2. Install and activate MCP Adapter 0.7.1. With WP-CLI, run:

	```sh
	wp plugin install https://downloads.wordpress.org/plugin/mcp-adapter.0.7.1.zip --activate
	```

3. Open PaywallProject → Settings → AI and MCP. Check that WordPress,
   MCP Adapter, and Application Passwords all report ready.
4. Copy the endpoint shown under Advanced: set up by hand. For a site at
   `https://example.com`, it is `https://example.com/wp-json/paywallproject/mcp`.
   Use the displayed URL if WordPress runs in a subdirectory or uses different REST URLs.

Use HTTPS with a certificate your client trusts.

### Create an Application Password by hand

1. Sign in as the user who will connect and open Profile.
2. Under Application Passwords, enter a name such as `Claude Code` and click
   Add Application Password.
3. Copy the generated Application Password. WordPress shows it only once.
   Use it with the WordPress username, rather than the user's normal login password.

Revoke it from that user's profile when it is no longer needed. Keep client
configuration files private and out of source control.

### Claude Code

Replace the endpoint, `STAFF-USERNAME`, and `APPLICATION-PASSWORD` below.
Run this command in a terminal with Claude Code installed:

```sh
claude mcp add --scope user --transport http paywallproject https://example.com/wp-json/paywallproject/mcp \
	--header "Authorization: Basic $(printf '%s' 'STAFF-USERNAME:APPLICATION-PASSWORD' | base64 | tr -d '\n')"
```

Run `claude mcp list` and check that `paywallproject` connects. Open Claude Code
and ask, "Use PaywallProject to show this site's system status."
Approve the read tool when prompted. The answer includes the site's Stripe mode.
If Claude Code was already open, restart it to load the new connection.

### Claude Desktop

Install Node.js with `npx` available on your PATH. In Claude Desktop, open
Settings → Developer → Edit Config. Add this entry to the existing
`mcpServers` object, replacing the URL, username, and Application Password:

```json
{
	"mcpServers": {
		"paywallproject": {
			"command": "npx",
			"args": ["-y", "@automattic/mcp-wordpress-remote@0.5.4"],
			"env": {
				"WP_API_URL": "https://example.com/wp-json/paywallproject/mcp",
				"WP_API_USERNAME": "STAFF-USERNAME",
				"WP_API_PASSWORD": "APPLICATION-PASSWORD"
			}
		}
	}
}
```

Restart Claude Desktop and ask for the site's system status through PaywallProject.
The bridge runs over stdio and sends requests to your site over HTTPS.
We tested version 0.5.4 by initializing the bridge and listing all PaywallProject
tools through the custom route. Set `WP_API_URL` to the full endpoint.
A bare domain selects the Adapter's default server, where PaywallProject tools
are not exposed. Older bridge versions are not covered by this guide.
If Desktop cannot find `npx`, set `command` to its absolute path on your computer.

PaywallProject does not offer a one-click Claude Desktop extension (`.mcpb`).
That format has no remote server type, so an extension would have to bundle the
bridge and its `node_modules` inside this plugin and keep them updated.
The config file above does the same job with the tested bridge.

### Cursor

Generate the Basic auth value in a terminal, replacing the credentials:

```sh
printf '%s' 'STAFF-USERNAME:APPLICATION-PASSWORD' | base64 | tr -d '\n'
```

In Cursor, open Customize to manage MCP servers. For manual setup, edit
`.cursor/mcp.json` in your project (`~/.cursor/mcp.json` for all projects).
In the MCP configuration,
add this server. Replace the URL and `BASE64-VALUE` with the value you generated:

```json
{
	"mcpServers": {
		"paywallproject": {
			"url": "https://example.com/wp-json/paywallproject/mcp",
			"headers": {
				"Authorization": "Basic BASE64-VALUE"
			}
		}
	}
}
```

Check that Cursor shows the server as connected. Ask the agent for this site's
system status and approve the read tool. Treat the Basic auth value as a password.

## Approve writes and handle limits

Check the Stripe mode before any billing action. MCP cannot switch that mode.
For a money move, ask for a preview, review the amount and target, then approve
the commit with its `quote_id`. Quotes expire after ten minutes and work once.
A refund does not cancel a subscription or remove access. Request cancellation
separately, choosing `immediate` or `period_end` explicitly.

Keep your client's tool approvals enabled. Destructive annotations help the client
ask for approval. WordPress capabilities enforce which actions your staff can run.
Write operations record their actor and result in the audit log.

Each Application Password has a shared allowance of 30 write attempts per UTC
clock minute, across all write tools. Without an Application Password, the bucket
belongs to the user. Attempts that reach a write callback count even when the
operation fails. Reads and previews do not use the allowance. Concurrent calls
reserve slots atomically. Internal PHP, WP-CLI, and cron calls outside REST
requests are exempt. The allowance resets at the next minute boundary.

When a tool says `MCP write limit reached. Wait 12 seconds before trying again.`,
wait for the stated duration. A refused write does not create an audit row, consume
a quote, or call Stripe. If its quote is still valid, retry with the same quote.
A database failure also refuses the write before it runs.

To change the allowance, add a filter in a site plugin or mu-plugin. This example
allows five writes per minute. Returning zero refuses all writes and keeps reads available.

```php
add_filter( 'ppaccess_mcp_write_limit', static fn(): int => 5 );
```

## Import subscribers from another system

Give your AI client the export from your old paywall, such as a CSV, and ask
it to move the subscribers in. The client maps the export's columns to
PaywallProject fields and calls `list-levels` to match old plans to levels.
Then it calls `preview-import-subscribers` with up to 500 rows. At most 100 of
those rows can carry Stripe IDs.

The preview changes nothing. It returns `create`, `update`, or `skip` for each
row, with the reason for each skip and any warnings. Stripe IDs are checked in
Stripe, read only. A row with only a `customer_id` gets that customer's running
subscription. The preview flags a subscription whose metadata `user_id` or
`level_id` came from the old system. Stripe renewals follow that metadata, so
fix it in Stripe after the import. The import result gives the values to set.

Review the preview, then approve `import-subscribers` with its `import_token`.
The token lasts 30 minutes, and only the person who previewed can use it. The
import writes exactly the previewed rows. It charges nothing, creates nothing
in Stripe, and sends no email. Each row is recorded in the audit log. A retry
with the same token returns the first result and writes nothing again. Preview
the same rows again to confirm that nothing is left to change.

### Straight from the old system

Instead of rows, `preview-import-subscribers` can read the old system itself.
Set `source` and send no rows:

| `source` | Reads | Needs |
| --- | --- | --- |
| `leakypaywall` | Leaky Paywall's subscriber user meta and settings on this site, even with the plugin deactivated | Leaky Paywall subscribers on this site. Readers only: its group accounts, payments, and paywall settings come over in Tools → Import subscribers |
| `memberpress`, `pmpro`, `rcp`, `woocommerce` | That plugin's tables on this site, even with the plugin deactivated | The plugin's data on this site |
| `stripe` | The subscriptions in the connected Stripe account, canceled ones left out | Stripe connected |
| `ghost`, `memberful` | Their API | A key the person pasted in Tools → Import subscribers within the last hour |

Nothing is ever asked for or sent in the chat: the AI client never sees an API
key. Each call reads up to 100 readers. Import that page with its
`import_token`, then call again with `cursor` set to `source.next_cursor` until
`source.done` is true.

Each old plan maps to a level, and each old status to a PaywallProject status:

- `plan_map` maps an old plan's key or label to a level slug or ID, or to
  `"skip"`. `"*"` covers every plan you don't list, so
  `{"price_123": "digital", "*": "skip"}` imports only that price.
- `status_map` does the same for statuses.
- Anything not mapped uses the suggested level or status. A plan is suggested
  the level with the same name, the level whose Stripe price or product it is,
  or, for WooCommerce, the level its product is mapped to.

`source.plans` and `source.statuses` show the mapping used, with reader counts.
`source.left_out` lists readers left out before the preview, with the reason:
`plan_not_mapped`, `plan_left_out`, `status_left_out`, or `merged` (another
record with the same email had a better status or a later end date).

Some readers can't keep their billing: Memberful charges cards itself, and a
WordPress plugin may bill through PayPal. Those rows come back with the warning
`resubscribe_needed`. They keep access until their end date, and the import
marks them. While a marked reader has no subscription here, the renewal
reminder email reaches them before that date, even on a renewing level.
WooCommerce Subscriptions readers keep WooCommerce billing: they are linked by
their WooCommerce subscription number, and PaywallProject's WooCommerce
integration keeps their access in step with each renewal.

## Check a connection

- For a 401 response, check the username and Application Password. Confirm that
  Application Passwords are enabled and that your host forwards the Authorization header.
- For a 403 response or `Permission denied`, check the user's role and the tool's permissions.
- For a missing endpoint, check that MCP Adapter is active and copy the URL from AI and MCP.
- For missing PaywallProject tools, use the custom endpoint rather than the Adapter's default server.
- For a certificate error, install a trusted certificate. Keep TLS verification enabled.

## Full tool list

This list comes from the live server's `tools/list` response with MCP Adapter 0.7.1.
Names use `paywallproject-` on the wire. If you maintain a repository checkout,
regenerate the list with:

```sh
node tests/E2E/helpers/mcp.mjs --base https://example.com --user STAFF-USERNAME \
	--password-file /private/path/application-password.txt list > /tmp/paywallproject-tools.json
node -e 'const fs = require("node:fs"); const data = JSON.parse(fs.readFileSync("/tmp/paywallproject-tools.json", "utf8")); console.log(data.tools.map(t => "- `" + t.name + "`").sort().join("\n"));'
```

- `paywallproject-add-group-member`
- `paywallproject-add-subscription`
- `paywallproject-adjust-article-gifts`
- `paywallproject-apply-coupon-to-subscription`
- `paywallproject-article-gift-report`
- `paywallproject-billing-portal-link`
- `paywallproject-cancel-subscription`
- `paywallproject-change-plan`
- `paywallproject-create-group`
- `paywallproject-create-subscriber`
- `paywallproject-dashboard-stats`
- `paywallproject-delete-coupon`
- `paywallproject-delete-ip-exception`
- `paywallproject-delete-level`
- `paywallproject-find-subscribers`
- `paywallproject-get-audit-log`
- `paywallproject-get-email-template`
- `paywallproject-get-event-log`
- `paywallproject-get-group`
- `paywallproject-get-level`
- `paywallproject-get-post-access`
- `paywallproject-get-reading-history`
- `paywallproject-get-settings`
- `paywallproject-get-subscriber-stripe-state`
- `paywallproject-get-subscriber`
- `paywallproject-get-system-status`
- `paywallproject-get-transaction`
- `paywallproject-import-subscribers`
- `paywallproject-list-coupons`
- `paywallproject-list-extra-orders`
- `paywallproject-list-extras`
- `paywallproject-list-gifts`
- `paywallproject-list-groups`
- `paywallproject-list-ip-exceptions`
- `paywallproject-list-levels`
- `paywallproject-list-transactions`
- `paywallproject-mark-extra-shipped`
- `paywallproject-preview-add-subscription`
- `paywallproject-preview-import-subscribers`
- `paywallproject-preview-plan-change`
- `paywallproject-preview-reactivation`
- `paywallproject-preview-refund`
- `paywallproject-preview-subscriber-expiry`
- `paywallproject-reactivate-subscription`
- `paywallproject-reader-activity`
- `paywallproject-reconcile-subscriber`
- `paywallproject-refund-transaction`
- `paywallproject-relink-stripe-ids`
- `paywallproject-remove-group-member`
- `paywallproject-remove-subscription-discount`
- `paywallproject-resend-gift-email`
- `paywallproject-resend-group-invite`
- `paywallproject-resend-welcome-email`
- `paywallproject-resume-subscription`
- `paywallproject-run-export-template`
- `paywallproject-save-coupon`
- `paywallproject-save-email-template`
- `paywallproject-save-ip-exception`
- `paywallproject-save-level`
- `paywallproject-save-registration-field`
- `paywallproject-send-test-email`
- `paywallproject-send-test-webhook`
- `paywallproject-set-post-access`
- `paywallproject-set-subscriber-expiry`
- `paywallproject-update-group-seats`
- `paywallproject-update-settings`
- `paywallproject-update-subscriber-profile`
- `paywallproject-void-open-invoice`
- `paywallproject-warm-leads`
