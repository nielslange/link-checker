# WP Link Checker

WP-CLI command to validate **internal** links in post content against published content on the same site (using WordPress `url_to_postid()`). External URLs are ignored.

Quick links: [Installing](#installing) | [Usage](#usage) | [Contributing](#contributing)

## Installing

Installing this package requires WP-CLI v0.23.0 or greater. Update to the latest stable release with `wp cli update`.

Once you have done so, install the package from Git:

```sh
wp package install git@github.com:nielslange/wp-cli-link-checker.git
```

Or install from a local path (development):

```sh
wp package install /path/to/link-checker
```

If `composer global` plugins interfere with `wp package install`, run:

```sh
cd ~/.wp-cli/packages && composer update --no-plugins
```

You can also drop the project into `wp-content/plugins/` and activate **WP Link Checker (WP-CLI)**; the command registers when WP-CLI runs.

## Usage

Run from a WordPress install (or pass `--path`):

```sh
wp link-checker
```

```sh
wp link-checker --only-broken
```

### Parameters

The command accepts the following optional parameters:

- `--post-type=<types>` — Comma-separated post types to **scan** (default: `post,page`).
- `--lang=<slug>` — Limit scanned posts to one language (Polylang or WPML when available).
- `--format=<format>` — Output: `table`, `csv`, or `json` (default: `table`).
- `--dry-run` — List internal links that would be checked (no resolution).
- `--only-broken` — Output only rows where the link does not resolve to published content.
- `--progress` — Show a progress bar while scanning posts.
- `--show-edit` — Include the wp-admin edit URL for each source post (hidden by default).
- `--show-details` — Include machine-readable `code` and `message` for each link (hidden by default).

Output columns by default: `result` (✅ / ❌), `post_id`, `post_type`, `permalink`, `url`. With `--show-edit`, `edit` is included after `permalink`. With `--show-details`, `code` and `message` are included after `url`.

Exit code **1** if any broken internal links are found (useful in CI).

### Examples

Check posts and pages (default):

```sh
wp link-checker
```

Only German content (with Polylang):

```sh
wp link-checker --lang=de --only-broken
```

JSON for scripting:

```sh
wp link-checker --format=json --only-broken
```

Include edit links and show progress:

```sh
wp link-checker --show-edit --progress --only-broken
```

Include status code and message for failures:

```sh
wp link-checker --show-details --only-broken
```

Scan only pages:

```sh
wp link-checker --post-type=page
```

Dry run (see which URLs would be checked):

```sh
wp link-checker --dry-run
```

## Contributing

Contributions are welcome. Feel free to open an [issue](https://github.com/nielslange/wp-cli-link-checker/issues) or [pull request](https://github.com/nielslange/wp-cli-link-checker/pulls).
