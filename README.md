# quiet-metrics/laravel-metrics

![Quiet Metrics: Laravel bridge](art/banner.png)

> 🇫🇷 [Version française](README.fr.md)

Laravel bridge for [Quiet Metrics](https://quietmetrics.dev) (QuietSystems): automatic server-side pageviews via middleware, a facade for events, publishable configuration. Tracking is 100% server-side and JS-free, with no identification or tracking cookies, invisible to ad blockers. Built on the [core PHP package](https://github.com/Quiet-Metrics/php-metrics) (`quiet-metrics/php-metrics`).

Compatible with Laravel 12 and 13 (illuminate/support ^12 || ^13), PHP >= 8.3.

## Installation

```bash
composer require quiet-metrics/laravel-metrics
```

The service provider and the facade alias are registered automatically (package discovery).

## Upgrading

Each 0.x minor version of the bridge requires the matching minor version of the core SDK `quiet-metrics/php-metrics`: upgrade both together, and only those two.

```bash
composer require quiet-metrics/laravel-metrics:^0.8 --no-update
composer update quiet-metrics/laravel-metrics quiet-metrics/php-metrics
```

A plain `composer require` fails, because the core SDK is locked in `composer.lock`. Composer's error message then suggests `-W`: that option updates every dependency of the project, Laravel included. Read the [CHANGELOG](CHANGELOG.md) before upgrading: it flags changes in what gets counted.

## Configuration

Publish the configuration file (optional; environment variables are enough in most cases):

```bash
php artisan vendor:publish --tag=quiet-metrics-config
```

Environment variables:

```dotenv
# Site keys, from the "Installation" panel of the Quiet Metrics dashboard.
QUIET_METRICS_PUBLIC_KEY=qm_pub_xxxx
# ESSENTIAL for server-side sending: enables signed mode (HMAC), the only
# case where the visitor IP/UA carried by your server are trusted. Without
# it, every hit would carry your server's IP: a single visitor counted.
QUIET_METRICS_SECRET_KEY=qm_sec_xxxx

# Optional:
QUIET_METRICS_ENDPOINT=https://quietmetrics.dev/api/v1/collect
QUIET_METRICS_TRUST_PROXY=false   # true if the app sits behind a reverse proxy / CDN
QUIET_METRICS_SEO_CRAWL=false     # true lets the Quiet Metrics SEO tab crawl the site (see below)
```

## Usage

### Middleware: automatic pageviews

The middleware is registered under the `quiet-metrics` alias. Per route or per group:

```php
Route::middleware('quiet-metrics')->group(function () {
    // ... your web routes
});
```

Globally on the whole web group (`bootstrap/app.php`):

```php
use QuietMetrics\Laravel\Middleware\TrackPageview;

->withMiddleware(function (Middleware $middleware) {
    $middleware->web(append: TrackPageview::class);
})
```

Automatic pageviews are HTML/XHTML documents rendered in response to a `GET`, including 404/500 errors raised by one of your application's routes (`abort(404)`, model not found). Redirects, empty responses (204/205), PDFs, JSON and attachments are excluded, along with AJAX, announced prefetches and opted-out visitors.

**Addresses that match no route are not measured** by the `web` group integration: when no route matches, Laravel runs no group middleware. These 404s include broken links and old addresses, but also most requests from bots probing websites (`/wp-login.php`, `/.env`). To measure them anyway, register the middleware in the global stack, **instead of** the `web` group: `$middleware->append(TrackPageview::class)` in `bootstrap/app.php`. The global stack also covers routes outside the `web` group, such as an admin panel: leave them out with the excluded paths in the site settings. Do not register the middleware in both places, or every page would be counted twice.

From version **0.4.0**, `'track_404' => true` also emits a `404` event with the page path, on the 404s the middleware sees and no others. This option is off by default: each additional event consumes quota. Enable it server-side or through the script’s `data-404` on a given page to avoid duplicate events. Server tracking cannot see pages served by a cache that bypasses PHP.

### Facade: custom events

```php
use QuietMetrics\Laravel\Facades\QuietMetrics;

// Event with properties (scalar values, 30 keys max).
QuietMetrics::event('signup', ['plan' => 'pro']);

// Manual pageview, overridable context (useful outside HTTP requests:
// jobs, artisan commands; `url` is then required).
QuietMetrics::pageview(['url' => 'https://mysite.com/pricing']);
```

You can also inject `QuietMetrics\Tracker` (the interface the `Client` singleton implements) instead of going through the facade: type-hinting the interface is what makes your code replaceable in tests.

### In your tests

From version 0.5.0, `QuietMetrics::fake()` replaces the client with a fake that records instead of sending. The middleware's pageviews go through it too.

```php
use QuietMetrics\Laravel\Facades\QuietMetrics;

QuietMetrics::fake();

$this->post('/register', [...])->assertRedirect();

QuietMetrics::assertEventSent('signup', ['plan' => 'pro']);
QuietMetrics::assertPageviewSent();
```

Other assertions: `assertEventNotSent('name')` and `assertNothingSent()`. The fake records what your application asks for, before the minimization applied when sending.

## Opting out of measurement

A visitor can ask to stop being counted, with no account and without writing to anyone: they visit a page of your site with `?qm_ignore=1`, and `?qm_ignore=0` puts them back into measurement.

```
https://mysite.com/?qm_ignore=1     stop being counted
https://mysite.com/?qm_ignore=0     be counted again
```

The marker is a **first-party cookie of your own site**, named `qm_ignore` with the value `1` (`path=/`, `samesite=lax`, `secure` over https, five years). A dedicated `HandleOptOut` middleware takes care of it, registered globally by the service provider: the marker can therefore be set from **any URL**, not only from the routes you track. Nothing to wire. To handle it yourself, set `quiet-metrics.register_opt_out_middleware` to `false`; the `quiet-metrics-optout` alias stays available.

It holds no identifier (its value is the same for everyone), it is never transmitted to Quiet Metrics, and it exists only to stop measurement: it is an opt-out marker, not a tracker. The JS tracker additionally writes the same value to `localStorage`, but a server-side SDK only ever reads the cookie: one visit therefore covers both tracking modes.

## Render proof (optional)

Server-side measurement counts every page the server sends, robots included. To see how many of those pages a real browser loaded, put the directive in the `<head>` of your layout, on pages served through the `quiet-metrics` middleware:

```blade
@quietMetricsProof
```

It writes a `<script>` tag with a one-time token; the server page view carries the same token, and the browser sends it back when it loads the page. The dashboard then shows the page views **confirmed by the browser**. Needs the secret key; without it, or for a visitor who opted out, it writes nothing. No cookie, nothing stored in the browser.

It is a floor, not a count of people: a visitor whose browser blocks the message (ad blocker, JavaScript off) is not confirmed, and a robot that runs JavaScript is. The usual figures do not change. If the site sets a Content-Security-Policy, allow the service in `script-src` and `connect-src`.

## Visit continuity

When the visitor fingerprint changes mid-visit (4G, then wifi), the same person would otherwise be counted as two unique visitors on the same day. A second **first-party cookie of your own site** closes that gap: `qm_visit`, value `1` (`path=/`, `samesite=lax`, `secure` over https), on a sliding ten-minute window pushed back by every measured hit. Each hit reports whether it was already there as the `c` key of the payload.

Its value is a constant, the same for everyone, so it identifies nobody: it only says that a visit is already under way in this browser. It is never written to someone who has set the opt-out marker, and never written when nothing is measured: the `quiet-metrics` middleware writes it during the response phase, on the very requests whose pageview it sends in `terminate()`. Like the opt-out marker, it is exempt from Laravel cookie encryption, since the JS tracker of the same site has to read the same window.

Note for cached sites: a measured response now carries a `Set-Cookie` header, which some reverse proxies and CDNs treat as a reason not to store the response.

## SEO crawl

The SEO tab of Quiet Metrics only crawls a site that proves it belongs to the account that declared it. Set both variables and the bridge serves that proof automatically at `/.well-known/quietmetrics.json`:

```dotenv
QUIET_METRICS_SECRET_KEY=qm_sec_xxxx
QUIET_METRICS_SEO_CRAWL=true
```

The document is `{"site_verification":["<token>"]}`, where the token is an HMAC-SHA256 computed with your **secret** key (never the key itself; the public key would not do, since it can be read in your pages' HTML). It is answered to `GET` and `HEAD` only, with `Content-Type: application/json` and `Cache-Control: no-store`.

Off by default. Without `QUIET_METRICS_SEO_CRAWL=true`, or without a secret key, nothing is registered: the path belongs to your application (its 404, or its own route), and no crawl happens.

The bridge answers from a global middleware, pushed by the provider only when the option is on, rather than from a route: it runs before routing, outside the `web` group (no session), and it does not depend on `route:cache`. After changing the variable with a cached configuration, run `php artisan config:cache` again.

## Dashboard widget (Filament, optional)

From version 0.7.0, an application that uses Filament 4 or 5 can show the site's figures in its own admin: daily visitors (summed), page views and sessions over the last 30 days with their change on the previous period, a visitors trend, the five most viewed pages, and a link "Open in Quiet Metrics". Filament is only suggested, never required: without it the bridge works as before.

The read API, and so the widget, is reserved for the Pro and Agency plans and ongoing trials: on another plan, the widget says that access was refused.

1. In Quiet Metrics, **Dashboard → API tokens**, create a token restricted to this site. It only reads statistics and is separate from the collection keys: revoking it never stops measurement.
2. Add it to `.env`:

   ```dotenv
   QUIET_METRICS_READ_TOKEN=12|xxxxxxxxxxxxxxxx
   ```

3. Register the widget in your panel provider:

   ```php
   use QuietMetrics\Laravel\Filament\QuietMetricsWidget;

   ->widgets([QuietMetricsWidget::class])
   ```

The figures are read server side from the read API (`summary`, `timeseries`, `breakdown` by page) on the host of `QUIET_METRICS_ENDPOINT`, with short timeouts, and kept ten minutes in the application cache under a hashed key: the token never reaches the browser nor a cache key in clear. A previous value that is `null` or zero, or a comparison window the API marks as not measured, reads "No comparison", never a drop. A refused token or an unreachable service shows a neutral message, never the response body. The widget follows Filament's lazy loading, and every panel user who can see the dashboard sees it: extend the class and override `canView()` to restrict it, or `$period` (an API preset such as `7d`) to change the period. Translations: English and French.

## How it works

The provider builds a `Client` singleton (core package) from the `quiet-metrics` config. The middleware sends the pageview in `terminate()`, after the response has been sent to the visitor: no impact on perceived latency. The context (URL, referrer, IP, User-Agent, language) comes from the `Request` object, never from superglobals: correct under Octane and persistent workers, in tests, and aligned with the host application's trusted proxies. On the core side, only what the platform reads is sent (the page address reduced to its origin, its path and the `utm_source`, `utm_medium`, `utm_campaign` and `ref` parameters; the referrer reduced to its origin), sending is non-blocking (fire-and-forget socket, short cURL fallback) and every failure is silent: analytics never breaks the site.

## Tests

```bash
composer update && composer test
```

Orchestra Testbench suite against the core package's HTTP capture server: signed middleware pageview (HMAC verified), exclusions (JSON, PDF, POST, redirects), `event` facade, configured singleton.

## Security

Found a flaw? Report it privately: see [SECURITY.md](SECURITY.md).

## License

MIT. A [QuietSystems](https://quietsystems.dev) product for [Quiet Metrics](https://quietmetrics.dev).
