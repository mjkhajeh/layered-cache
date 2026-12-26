# Contributing

## Local setup

Use PHP 8.0 or newer and current Composer 2. Run these commands from the repository root:

```sh
composer install
composer validate --strict
composer dump-autoload --optimize --strict-psr --strict-ambiguous
composer audit --locked
composer lint
composer test
composer release
```

Run these commands from a source checkout. Release archives omit the tests.
`composer release` builds `dist/layered-cache.zip` and verifies its file list
and contents against the checkout using ext-zip. Add new runtime files to the
`archive.exclude` exceptions in `composer.json`. Keep `.gitattributes` in sync so
GitHub source archives contain the same files. Commit `composer.lock` for reproducible
CI runs. Applications resolve their own dependency versions.

## Continuous integration

The **Layered Cache** workflow runs on pushes and pull requests.
To run it manually, choose **Actions →
Layered Cache → Run workflow**. PHP 8.0–8.5 jobs check Composer metadata, autoloading,
dependencies, syntax and cache behavior with Redis and Memcached. WordPress jobs
run on PHP 8.3 with MySQL 8.4 and MariaDB 10.11. Once all jobs pass, the release
job checks the ZIP excludes local files, installs the extracted library as a
dependency in a separate Composer project, checks a cache miss followed
by a hit and uploads the `layered-cache` artifact.

## Integration tests

The default tests use temporary files and simulated memory stores. To exercise
real services, enable the PHP extensions and point the tests at local instances:

```sh
TEST_REDIS_PORT=6379 TEST_MEMCACHED_PORT=11211 composer test
```

For WordPress changes, use a disposable WordPress installation with permission
to create, alter and drop tables. The suite creates randomly named tables and
removes them when finished. Run it against a site without another copy of this package loaded.

```sh
WP_LOAD_PATH=/absolute/path/to/wp-load.php composer test:wordpress
node --check wordpress/assets/js/cache.js
```

## Compatibility and pull requests

Keep `src/` independent of WordPress. Put WordPress code under `wordpress/` and
keep host-specific models and configuration in the consuming application. Follow
PSR-4 class names and the surrounding file's indentation. Preserve PHP 8.0 syntax.

For changes to `SimpleCache`, run `composer test:psr16` (also included in
`composer test`). Check the [PSR-16 contract](https://www.php-fig.org/psr/psr-16/)
for key validation, expiration, batch behavior and value types. Exercise the
adapter through `Psr\SimpleCache\CacheInterface` and catch its PSR exceptions.
Keep signing keys private and generate disposable keys for tests.

Include a regression test for bug fixes. Describe changed behavior, compatibility
implications and the commands you ran in your pull request. Update examples and
the Unreleased section of the changelog for public API changes. Exclude generated
files, credentials, local caches and installed dependencies from commits.

## Preparing a release

Move the Unreleased entries in `CHANGELOG.md` under a dated heading such as
`## [X.Y.Z] - YYYY-MM-DD`. Document migration steps and any breaking changes.
Leave a fresh Unreleased heading for future work. Run the local checks above
and verify the CI artifact before tagging the package repository. Composer
derives the version from the tag; leave `version` out of `composer.json`.

Push an annotated tag such as `v1.0.0` on the tested commit. For the first release,
[submit the repository to Packagist](https://packagist.org/packages/submit) using
`https://github.com/mjkhajeh/layered-cache`. Enable the Packagist GitHub hook
for automatic updates. Confirm the tag appears on Packagist and test
`composer require mjkhajeh/layered-cache` in an empty project.
