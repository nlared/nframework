# Testing setup

How to prepare an environment to run the tests. What each test covers and how to write new ones is in
[tests/README.md](tests/README.md).

## Requirements

- PHP **8.4+** (PHPUnit 13), with the framework's extensions, including `mongodb`: the tests use its BSON types.
- No MongoDB server: `tests/bootstrap.php` sets `$m = null` and a minimal `$config`.
- Xdebug or PCOV, only for the coverage report.

## Install

PHPUnit, Pint and PHPStan are development dependencies of `includes/composer.json`:

```bash
cd includes
php composer.phar install --ignore-platform-reqs   # without --no-dev
cd ..
```

## Run

```bash
./run-tests.sh             # all tests
./run-tests.sh unit        # tests/Unit
./run-tests.sh feature     # tests/Feature
./run-tests.sh coverage    # HTML report in coverage/ (needs Xdebug or PCOV)
```

## Other checks

```bash
./includes/vendor/bin/phpstan analyse --memory-limit=2G   # static analysis of includes/
./includes/vendor/bin/pint --test                         # code style, without changing files
```

## Continuous integration

GitHub Actions ([tests.yml](.github/workflows/tests.yml)) runs all tests and PHPStan on PHP 8.4 and 8.5 for every push
or pull request to `master`. It can also be started by hand from the Actions tab.

## Configuration files

| File | Purpose |
|---|---|
| `phpunit.xml` | Test suites (`Unit`, `Feature`), bootstrap and coverage sources |
| `tests/bootstrap.php` | Loads Composer and the framework classes, with a simulated `$config` and `$m` |
| `phpstan.neon.dist` | PHPStan level and paths |
| `phpstan-baseline.neon` | Known PHPStan errors; fix errors instead of adding them here |
| `.github/workflows/tests.yml` | Continuous integration |
| `.github/dependabot.yml` | Pull requests for new versions of Composer packages and GitHub Actions |
| `run-tests.sh` | Shortcut for the commands above |
