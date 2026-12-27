# nframework tests

PHPUnit 13 suite (PHP 8.4+). It does not need a MongoDB server. To install the dependencies see
[TESTING_SETUP.md](../TESTING_SETUP.md).

## Running

From the project root:

```bash
./run-tests.sh [unit|feature|coverage]
./includes/vendor/bin/phpunit tests/Unit/FunctionsTest.php        # one file
./includes/vendor/bin/phpunit --filter testMethodName             # one test
```

## What is covered

`tests/Feature/RequestSecurityTest.php` checks the CSRF origin validation and safe redirects. The rest is in
`tests/Unit/`:

| Area | Tests |
|---|---|
| Core and helpers | `FunctionsTest`, `CoreFixesTest`, `CacheTest`, `BrowserLanguageTest` |
| Components and databinding | `BaseClassTest`, `HelperFunctionsTest`, `BaseStorageTest`, `EmbeddedValidationTest`, `InputMCETest`, `MapShapeTest`, `SignaturePadTest`, `SuggestTest`, `DenueTest`, `NotificationsTest` |
| Tables | `TableTest` (`Table` and `TableF`), `NfTableSchemaTest`, `TablefIATest` |
| Users and passkeys | `UserTest`, `UserAuthenticationTest` (sign-in, creation and groups, with in-memory collections), `NfWebAuthnTest` (with the simulated authenticator in `SoftAuthenticator.php`) |
| API, jobs, real time and push | `NfApiTest`, `JobTest`, `JobDashboardTest`, `NfSSETest`, `NfPushTest` |
| AI and antivirus | `NfAITest`, `ClamAVTest` |
| SAT | `EfirmaTest`, `XMLSTest`, `XMLSGeneratorTest`, `SatImportLibTest`, `CfdiNormalizarTest`, `DetecnoTest`, `TredicomTest` |
| Installation and updates | `NfSiteLayoutTest`, `NfUpgraderTest`, `NfIndexesTest`, `NfGitTest` |
| Repository rules | `DocblocksTest` (docblocks in `includes/`), `DocsCatalogTest` (`docs/components.json` matches the pages and classes), `TestSuiteTest` (one test class per file) |

Not covered: pages that need a real database, a web server or a browser.

## Writing tests

- Put the file in `tests/Unit/`, with a single test class named like the file (`ExampleTest.php` → `ExampleTest`).
  PHPUnit silently ignores any other test class in it; `TestSuiteTest` fails if there is one.
- `include.php` is not loaded, because it connects to MongoDB. If the class you test is not in `tests/bootstrap.php`,
  `require_once` it in the test.
- For code that uses MongoDB, move the logic into a static method without database access and test that, or use the
  fake collections in `CoreFixesTest.php` (`FakeMongo`, `FakeCollection`) to check what is sent to the database.
- Do not call external services: test how the request is built and how the response is read.
- Tests must not print anything or raise warnings: `phpunit.xml` makes the run fail.

```php
<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ExampleTest extends TestCase
{
    public function testRemovesTrailingSeparator(): void
    {
        $this->assertSame('/var/www', remove_trailing_separator('/var/www/'));
    }
}
```

## Troubleshooting

- **PHPUnit is not installed**: dependencies were installed with `--no-dev`; repeat the install without it.
- **`Class "MongoDB\BSON\..." not found`**: the `mongodb` extension is missing in the CLI (`php -m | grep mongodb`).
- **No code coverage driver available**: install Xdebug or PCOV.
