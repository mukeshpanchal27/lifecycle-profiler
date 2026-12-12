# Lifecycle Profiler

Lifecycle Profiler is a WordPress plugin that times the whole request. It measures bootstrap, the load time of each plugin, every hook callback, the template, template parts and blocks. It saves each run as a report, so you can compare a page before and after a change. It also sends the results in the `Server-Timing` header and offers a timing API.

## Status

Version 1.0.0 is ready for wordpress.org, but it is not submitted yet. See the [milestones](https://github.com/mukeshpanchal27/lifecycle-profiler/milestones) for the roadmap.

## Usage

1. Activate the plugin.
2. Log in as an administrator, and load the page you want to profile.
3. Click **Profiler** in the admin bar. It opens the report of that page.

There is no switch. While the plugin is active, every front-end page that an administrator loads is profiled. To stop profiling, deactivate the plugin.

These requests are not profiled, so they cost nothing and do not fill the report list:

- wp-admin pages. To profile them too, add `define( 'LIFECYCLE_PROFILER_PROFILE_ADMIN', true );` to `wp-config.php`. A filter cannot do this, because the profiler decides before plugins load.
- AJAX, cron, REST and XML-RPC requests.
- Static files that WordPress serves as a 404 page, such as a missing image or `favicon.ico`.
- Downloads from Tools > Export, which would otherwise be held in memory.

On HTTPS sites and on localhost, the admin bar item also shows the request time, such as "Profiler: 53.7 ms". Browsers share the `Server-Timing` header with scripts only on those sites.

Each profiled page load saves a report. The plugin keeps the newest 20 reports without a label. A report with a label is never deleted automatically, so label the reports you want to keep, such as a baseline. You can also delete a report or download it as JSON. Click **Compare reports** to see two reports side by side, with the change for each row, largest change first.

Only users with the `manage_options` capability are profiled. Visitors and other logged-in users are never profiled, and they never get the `Server-Timing` header.

The report shows:

- the request, the total time and how much profiler time it left out
- load time and hook time for each mu-plugin, plugin, theme, drop-in and core
- the 20 slowest hook callbacks, with the hook, the priority and the file and line where each one is defined
- the main phases of the request, from bootstrap to shutdown. The phases add up to the total time.
- the template, each template part and each block type, slowest first
- custom spans from the timing API

The JSON download has every callback, not only the slowest 20.

Each profiled response also has a `Server-Timing` header. It has one metric for each phase, and `lp-overhead` for the profiler time left out. Your browser's developer tools show it in the network panel.

## How it differs from Query Monitor

Query Monitor shows what happened during one request: database queries, HTTP calls, PHP errors, enqueued assets and more. It does not save anything, and it does not time each hook callback.

Lifecycle Profiler shows where the time went. It times phases, plugin load, every callback, templates and blocks, and it saves reports so you can compare runs. It does not list queries or errors.

The two plugins work well together. Use Query Monitor to find a slow query or an error. Use Lifecycle Profiler to measure the page before and after your fix. In an early review, the totals of both plugins matched for the same page.

## Timing API

```php
lifecycle_profiler_start( 'my-plugin: build menu' );
build_menu();
$ms = lifecycle_profiler_stop( 'my-plugin: build menu' );
```

Outside a profiled request, both functions do nothing, and `lifecycle_profiler_stop()` returns `null`.

## How it works

On activation, the plugin writes `0-lifecycle-profiler-loader.php` to `mu-plugins/`. The loader runs before regular plugins, so the profiler can time plugin load. If the file is missing or out of date, an administrator's next admin page load writes it again. On deactivation, the plugin removes the file. On multisite, the file stays while the plugin is still active on another site or for the whole network.

The profiler must decide whether to profile a request before regular plugins load, when WordPress cannot check the login yet. So when an administrator logs in, the plugin sets its own signed cookie, `lifecycle_profiler_session`. On multisite, the cookie name ends with the site ID. The cookie lasts as long as the login, and logging out removes it. If the user can no longer be profiled, for example after losing the capability, the next request removes the cookie and stops the timers. An administrator who was logged in before the plugin was active gets the cookie on their next request, and profiling starts with the request after that.

During a profiled request, the profiler wraps every hook callback in a timer. At shutdown it saves the report in its own option, `lifecycle_profiler_report_{id}`, with autoload off. The `lifecycle_profiler_reports` option lists the saved reports. The `lifecycle_profiler_max_reports` filter changes how many reports to keep.

## Data and uninstall

The plugin sends no data to any other site. A report holds the URL of the profiled request, the ID of the user who profiled it, and the times. Reports stay in the database, in options with autoload off.

Deleting the plugin removes every option that starts with `lifecycle_profiler_`, on every site of a network, and the loader file in `mu-plugins/`.

## Limits

- A hook callback that takes an argument by reference gets a copy during a profiled request. Changes it makes to an array or scalar argument are lost. Objects are not affected.
- Each profiled response is buffered in memory until shutdown, so the header can be sent. The browser gets the first byte only when the whole request is done, so time to first byte equals the full request time. Do not read time to first byte in the network panel while profiling.
- The same page gets a different time on every request. In an early review, single runs of an unchanged page ranged from 46 to 122 ms. Profile each side of a change several times, and compare typical runs, not one request against one request.
- mu-plugins whose file names sort before `0-lifecycle-profiler-loader.php`, such as `00-…`, load before the profiler, so their load time is not measured.
- Two profiled requests that end at the same moment can both update the report list. One of the two reports may then be missing from the list.
- A request that ends before `init` sends no header and saves no report, because the profiler cannot confirm the user yet.
- On multisite, every site administrator can profile their own site. The report then shows the network plugins' callbacks, file paths and times.
- Some template files are not timed as template parts, such as the file `comments_template()` loads. See [0002: How to time template parts](docs/decisions/0002-template-part-timing.md).

## Overhead

For requests that are not profiled, the plugin adds about 1 ms or less. A profiled request takes about 18 ms longer, or about 36%, because the profiler wraps and times every hook callback. Only administrators pay that cost.

| Case | Logged out | Logged in |
| --- | --- | --- |
| Plugin inactive | 47.2 ms | 49.0 ms |
| Plugin active, not profiled | 47.4 ms (+0.2 ms) | 50.4 ms (+1.3 ms) |
| Plugin active, profiled | Not possible | 66.9 ms (+17.9 ms) |

Each number is the median response time of `/sample-page/`, averaged over three runs. Each run made 100 requests per case after 10 warm-up requests. The site was the wp-env development site with PHP 7.4, WordPress 7.1.5 and Twenty Twenty-Five, in Docker on macOS. The numbers are from 2026-11-20, with version 1.0.0.

The "logged in, not profiled" case used the administrator account without the profiler cookie.

The results change from run to run by up to about 2 ms. The logged-in case without profiling showed +1.0 ms to +1.5 ms. The profiled case showed +16.9 ms to +18.7 ms. It includes about 3 ms that the profiler spends at the start of each profiled request to time its own costs.

Reports leave out the profiler's own time. The profiler adds up the time its own code runs, and every time in a report subtracts it. Two costs happen outside the profiler's code: WordPress calling the profiler for every hook, and calling each callback wrapper. The profiler times both at the start of each profiled request, and subtracts them too. Each report shows how much time it left out, and the `Server-Timing` header sends it as `lp-overhead`.

On `/sample-page/`, the report total was within about 1 ms of the server time without a session, in 5 of 6 runs of 20 requests each. Before the profiler left out its own time, reports were about 6 ms, or 13%, slower than the page.

To measure your own site, start wp-env and run:

```sh
bin/measure-overhead.sh /sample-page/ 100
```

## Requirements

- PHP 7.4 or later
- WordPress 6.8 or later

## Local development

You need Node.js and Docker.

Run the tools with `npm exec --no --`, not `npx`. `npx` downloads a package that is not installed and runs its install scripts. `npm exec --no --` runs only the packages in `package-lock.json`, and fails if one is missing.

```sh
npm ci
composer install
npm exec --no -- wp-env start
```

`npm ci` installs exactly the versions in `package-lock.json`.

The site runs at http://localhost:8888 with the plugin active. Log in with `admin` and `password`.

A second site has the [Excimer](https://www.mediawiki.org/wiki/Excimer) PHP extension installed. Use it to check the profiler's results against a sampling profiler:

```sh
npm exec --no -- wp-env start --config=.wp-env.excimer.json
```

This site runs at http://localhost:8890.

### Coding standards

PHPCS checks the code against the WordPress coding standards and PHP 7.4 compatibility. The rules are in `phpcs.xml.dist`.

```sh
composer lint
composer format
```

`composer format` fixes what PHPCBF can fix by itself.

### Tests

The PHPUnit tests run in the wp-env tests container with the WordPress core test suite. Start wp-env and install the Composer packages first.

```sh
composer install
npm run test:php
npm run test:php:multisite
```

PHPUnit uses the database of the tests site at http://localhost:8889, and it reinstalls WordPress there on every run. Run `npm exec --no -- wp-env clean tests` to get that site back.

The end-to-end tests use Playwright with Chromium, against the development site at http://localhost:8888. They log in as `admin`, check the header and the admin bar item, and log out. Set `WP_BASE_URL` to use another site.

```sh
npm exec --no -- playwright install chromium
npm run test:e2e
```

## Continuous integration

GitHub Actions runs these checks on every pull request and on trunk:

| Workflow | What it checks |
| --- | --- |
| PHP lint | Syntax on PHP 7.4 to 8.5 |
| Coding standards | PHPCS |
| PHPUnit | The PHPUnit tests, as a single site and as a multisite |
| End-to-end tests | The Playwright tests |
| Plugin Check | The release files, with the official [Plugin Check](https://github.com/wordpress/plugin-check-action) tool. It posts its results on the pull request. |
| Spell check | Misspellings, with [typos](https://github.com/crate-ci/typos). Allowed words are in `.github/typos.toml`. |
| Build zip | Builds the release zip and checks its files |

Every action is pinned to a full commit hash, with the exact tag name in a comment, for example `actions/checkout@3d3c42e5… # v7.0.1`. A tag can move to other code, but a hash cannot. Dependabot proposes updates for actions, Composer and npm every Monday. It waits two weeks after a Composer or npm release.

## Releasing

See [docs/releasing.md](docs/releasing.md). In short:

- `bin/build-zip.sh` builds `build/lifecycle-profiler.zip` from the files that `.distignore` does not exclude.
- `npm run assets:wordpress-org` makes the banners, icons and screenshots in `.wordpress-org/`.
- Pushing a version tag such as `v1.0.0` deploys the release to wordpress.org.

## Documentation

- [Contributing](CONTRIBUTING.md)
- [Security policy](SECURITY.md): how to report a security problem privately
- [Code of conduct](CODE_OF_CONDUCT.md)
- [0001: Plugin name, slug, prefix and minimum versions](docs/decisions/0001-naming.md)
- [0002: How to time template parts](docs/decisions/0002-template-part-timing.md)
- [Security review](docs/security-review.md)
- [Releasing](docs/releasing.md)

## License

[GPL-3.0-or-later](LICENSE)
