# Base3Ilias

**Base3Ilias** is a component that integrates the [BASE3 Framework](https://github.com/ddbase3/Base3Framework) into the [ILIAS Learning Management System](https://www.ilias.de). It serves as a bridge between the two systems, enabling seamless interoperability and leveraging the strengths of both platforms.

## Overview

This component merges the capabilities of the BASE3 framework with the extensibility of the ILIAS LMS. It allows developers to build advanced, modular, and service-oriented extensions for ILIAS using the structure and features provided by BASE3.

## Installation

Base3Ilias has two roles:

- it is a reusable BASE3 module identified by `base3.json`
- it can provide the native ILIAS component wrapper for private BASE3 installations

The BASE3 module identity is independent from the physical installation path.

At runtime, module discovery uses the physical location of the installed `Base3Ilias` package. Modules under ILIAS `components/` are discovered across that complete directory tree; packages embedded outside it are discovered from their shared module directory. This works even when a UIHook starts the runtime before the adapter plugin initializes. The runtime sets `DIR_BASE3` and `DIR_PLUGIN` from the discovered installation, without requiring a host-specific discovery override.

### Private BASE3 ILIAS installation

Clone this repository directly as the ILIAS component:

```text
components/Base3/Base3Ilias/
├── Base3Ilias.php
├── base3.json
├── src/
└── ...
```

The `Base3Ilias.php` file is only the `Base3` vendor component wrapper. The reusable integration logic stays inside the Base3Ilias module.

### Qualitus product installation

Qualitus installations use `Qualitus/Base3Core` as the native ILIAS component and include this repository as a module below `lib/`:

```text
components/Qualitus/Base3Core/
├── Base3Core.php
├── resources/
└── lib/
    ├── Core/
    ├── CoreFoundation/
    ├── Base3Ilias/
    └── ...
```

In this layout the nested `Base3Ilias.php` wrapper is not an ILIAS component because it is not a direct child of an ILIAS vendor directory. `Qualitus\Base3Core` delegates to the same Base3Ilias component bootstrap.

Only one native wrapper must be installed in a concrete ILIAS installation. Do not install both `components/Base3/Base3Ilias` and `components/Qualitus/Base3Core` with another copy of Base3Ilias at the same time.

## Transitional ILIAS 9 module deployment

ILIAS 9 temporarily loads BASE3 modules from
`Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/Base3IliasAdapter/lib/`.
It does not provide the ILIAS Component Revision `ILIAS\Component\Resource\PublicAsset`
interface. The module class map must be able to include `src/Ilias/ComponentBootstrap.php`
without requiring that interface; the component's asset contributions are loaded
only when the native component bootstrap actually runs on ILIAS 10+.

The native component bootstrap now retains asset contributions when given
an ordinary array as well as when given an `ArrayAccess` object.

The ILIAS 9 `IAssetResolver` returns direct module asset URLs instead of using
ILIAS 10+ asset publishing. For a module installed under the adapter, the
modular chatbot stylesheet is expected at:

`./Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/Base3IliasAdapter/lib/ClientStack/assets/modularchatbot/styles/chatbot.css`

When the chatbot HTML is present but unstyled, inspect the CSS and JS requests
in the browser network panel first. A missing stylesheet is not evidence of a
Component Revision deployment failure on ILIAS 9, because native component
asset deployment is not used there.

This ILIAS 9 path is a transitional deployment and not a long-term supported
installation mode. No additional ILIAS 9 asset publisher or alternate class map
has been introduced.

## Requirements

- ILIAS version >= 10.0
- PHP >= 8.2
- BASE3 Framework
- ResourceFoundation

## Purpose

The main goal of **Base3Ilias** is to allow developers to:

- Use modern, modular PHP architecture inside ILIAS plugins
- Share core logic between ILIAS and non-ILIAS projects using BASE3
- Speed up development and maintain consistency across services
- Usage of already developed BASE3 Plugins like AI tools, chatbot, agent system, reporting, crm, different api connectors and more
- Expose ILIAS Resource Storage Service resources through the ResourceFoundation file-storage contracts

## Authentication contract boundary

`Base3IliasAuth::login()` continues to resolve the current native ILIAS session.
When any explicit credentials array is supplied (including an empty or
incomplete array), it returns `null` without reading the session. BASE3 does
not implement an independent ILIAS credential check or treat the active host
user as proof of the supplied credentials. Native ILIAS login, logout and
session handling remain unchanged.

Run the existing `test/Base3/Base3IliasAuthTest.php` via the repository's
PHPUnit tooling to verify anonymous, native-user and explicit-credential
behavior.

## Native ILIAS user enumeration (9 to 11)

`Base3IliasUsermanager::getAllUsers()` reads the ILIAS user directory via the
existing `ilObjUser::_getUsersForFolder(USER_FOLDER_ID, -1)` API. The `-1`
argument includes active and inactive accounts. Invalid and anonymous user IDs
are excluded. Each returned BASE3 `User` contains its native ID, login, display
name, email and language, taken directly from the native bulk rows; missing
names use the login. Roles are deliberately not resolved for directory entries
(`roles` is empty, `role` is blank). The existing `getUserById()` path continues
to provide native roles when an individual user is requested.

This method is **not** an authorization check. Any HTTP endpoint or other
caller exposing the directory must verify host permissions before sending its
results to the client. The native method returns all rows in memory; large
installations should consider this when using it. There is no additional BASE3
storage or user-directory cache.

A regression test in `test/Base3/Base3IliasUsermanagerGetAllUsersTest.php`
checks identity projection without defining or replacing any global ILIAS
classes. Unlike the removed, previously delivered standalone probe, this test
has no top-level executable statements. Host integration remains to be tested
on deployed ILIAS 9, 10 and 11 installations.

## Native ILIAS user search (9 to 11)

`Base3IliasUsermanager::searchUsers(string $query, int $limit = 20, int $offset = 0): array`
implements the BASE3 `IUsermanager` search contract for ILIAS 9, 10 and 11.
It uses the injected native `ilDBInterface` connection to search `usr_data`
(login, first/last name, concatenated display name, email, or exact numeric ID)
and to read the language from `usr_pref`. Search terms are literal text, including
`%`, `_` and `!`, never SQL fragments. Matching is case-insensitive at the
native database level. Leading/trailing whitespace is ignored. Blank terms
return an empty list; invalid pagination throws `InvalidArgumentException`.

ILIAS limits and offsets each search before fetching results (1..100 users per
page), including inactive accounts, ordered by display name and native ID.
The anonymous account is excluded. Only identity metadata is returned, with
empty `role`/`roles`; there are no per-user lookups, role expansions or caches.
`getAllUsers()` and `getUserById()` remain unchanged.

**Security:** `searchUsers()` does not decide directory-read permissions.
Every caller and HTTP endpoint must explicitly authorize the search with
`IAuthorizationService` and the appropriate native host rights before returning
results to a browser. The adapter itself creates no endpoint. The list contains
personal data, including email addresses; do not publish it anonymously.

No schema migration is required. Install the matching `Core` and `CoreFoundation` update
that adds `IUsermanager::searchUsers()` before deploying the updated ILIAS
adapter, and update other host usermanagers before using that framework there.

## ILIAS database adapter

`Base3IliasDatabase` uses the existing ILIAS database connection. It requires the ILIAS
`ilDBPdoInterface`, which provides `getLastInsertId()` without an additional SQL query.
After each `nonQuery()` the adapter stores the affected-row count and the native PDO insert ID.
On MySQL/MariaDB, statements without an insert ID report `0`. This avoids the former
`SELECT LAST_INSERT_ID(0)` and `SELECT LAST_INSERT_ID()` statements and does not change
the shared transaction connection.

ILIAS MySQL/MariaDB disables the native transaction wrappers even with InnoDB.
`Base3IliasDatabase` therefore executes transaction-control SQL through the existing
`ilDBPdoInterface::manipulate()` on the same connection. It starts a read/write
transaction only after the server has accepted `SET TRANSACTION READ WRITE`, which
rejects an already active transaction without committing it. Commit and rollback
explicitly disable chaining and connection release. Nested transactions and finishing
a transaction not started by the adapter are rejected. Callers must use transactional
tables, avoid implicit-commit statements (including DDL), and not mix native
transaction control with the adapter. No second connection or change to the host
transaction settings is required. Transaction statements do not replace the last
statement's affected-row or insert-ID information.

### Shared connection and session lifecycle (CoreFoundation 5.1.7)

The existing DIC database service remains the only database connection owner.
The adapter reuses the Foundation connection-scope helper. It checks an idle
connection with a read-only probe before new work and calls the native
`ilDBPdoInterface::connect()` only after a recognized connection-loss error
(including the original PDO cause preserved by ILIAS). No application query is
replayed. Inside a transaction or connection scope, a lost connection fails
instead of reconnecting. Logical disconnect detaches the BASE3 adapter, not
the ILIAS service, and is forbidden inside a pinned scope or transaction.

`Base3IliasSession` now requires the existing shared `IDatabase` in its constructor.
The plugin injects it at the existing ISession binding. No extra session,
cookie, database service, storage area or user authorization is introduced.
The adapter adopts only the active ILIAS PHP session on initial start. It uses
the Foundation release/resume logic to save and release before streaming or
long work. Its stable session ID is not proof of authorization. Only
`base3_`-prefixed values are exposed; destroy clears only these values.

ILIAS 11's native `ilSessionDBHandler` reads and writes complete session rows
without a lock between read and write. On a BASE3 resume, the adapter pins the
existing, unexpired `usr_session` row with `SELECT ... FOR UPDATE` on the existing
ILIAS MySQL/MariaDB connection. The same native PHP handler loads and saves the
row, and the short transaction completes before the caller continues. A
missing/expired row, a changed session ID, a changed persisted authentication
binding or a failed save rejects the resume; the adapter cannot recreate a
missing session. Scoped code must be short and session-local, not perform
independent transactions, network requests or long work. The native session
table must use InnoDB or an equivalent transactional engine with row locks.

Existing ILIAS requests that do not use the BASE3 resume boundary retain
their native session behavior. This is not a new global session locking
scheme and does not guarantee serialization of an unrelated ILIAS request
that already loaded a session snapshot. Validate simultaneous normal ILIAS
requests, chatbot requests and logout on the deployed host. The initial
native session retains its host-managed lifecycle. No ILIAS core file or
database schema change is required.

Native API references reviewed against the ILIAS release_11 source:
- https://github.com/ILIAS-eLearning/ILIAS/blob/release_11/components/ILIAS/Database/classes/PDO/class.ilDBPdo.php
- https://github.com/ILIAS-eLearning/ILIAS/blob/release_11/components/ILIAS/Authentication/classes/class.ilAuthSession.php
- https://github.com/ILIAS-eLearning/ILIAS/blob/release_11/components/ILIAS/Authentication/classes/class.ilSessionDBHandler.php
- https://github.com/ILIAS-eLearning/ILIAS/blob/release_11/components/ILIAS/Authentication/classes/class.ilSession.php

Deployment: stop active chatbot turns before updating; apply the patch from the
ILIAS installation root and regenerate the existing BASE3 classmap and
constructor cache. By default these are the two PHP files
`classmap.php` and `ctorcache.php` under the client data
`base3/artifacts/` directory (`DIR_TMP`). Do not delete the whole directory or
any user data. The short-lived pending-turn records created using raw
PHP session storage by older chatbot releases are not imported into the
prefixed ILIAS session storage; restart any outstanding request.

Run the included adapter suites using the established
`bash components/Base3/Base3Ilias/tools/test-base3.sh --filter 'Base3Ilias(Database|Session)'`
command from the ILIAS installation. The session unit tests exercise the
native key API on a disposable PHP file session and mock the native row access;
they do not exercise the production ILIAS database save handler. In a staging
client, verify the transactional engine of `usr_session`, normal navigation
and DB migrations, chat with SSE and session memory, parallel navigation,
cancellation, logout or identity switch while a chat is waiting, and a
subsequent chat following database idle timeout. Verify no expired/deleted
session is recreated and no failed application SQL is replayed.



## Production PHP error reporting

`Base3IliasRuntime` keeps `display_errors` disabled when `DEBUG=0`, but leaves fatal
PHP errors enabled in `error_reporting()` and enables `log_errors`. This ensures
uncaught exceptions remain available in the web server / PHP-FPM error log while
the response does not expose stack traces to clients. `DEBUG=1` retains full
PHP error reporting. The log destination and retention are controlled by the
hosting PHP configuration, not by Base3Ilias.

## ILIAS Resource Storage adapter

Base3Ilias binds `ResourceFoundation\Api\IFileStorageFactory` to an ILIAS-specific factory. The factory opens an existing ILIAS Resource Storage Service area and returns it as a normal `IFileStorage`.

The adapter supports three modes:

- `single_file`: one IRSS resource identified by a RID
- `collection`: one IRSS resource collection identified by an RCID, exposed as a flat file storage
- `container`: one IRSS container resource identified by a RID, exposed with directory structure

The identifier lifecycle stays with the calling domain object. Base3Ilias does not persist RID or RCID values for consumers. Collection member resources created through `write()` or `copy()` are managed internally by the collection storage implementation. The adapter also implements the `IFileStorage` `copy()` and `move()` operations according to the capabilities of each IRSS mode.

The concrete `Base3IliasFileStorageStakeholder` also supports the temporary
ILIAS 9 IRSS stakeholder contract. ILIAS 9 requires a parameterless constructor
but its abstract stakeholder does not provide one or initialize the owner fields.
Base3Ilias initializes these fields to the current ILIAS user ID if available,
otherwise to `SYSTEM_USER_ID` (or `6` when that constant is unavailable). This
change is limited to the stakeholder; the remaining IRSS storage operations have
not been certified against ILIAS 9.

See [ILIAS Resource Storage adapter](docs/ilias-resource-storage.md) for the operation mapping, ownership rules, and compatibility notes.

## License

This project is open-source and available under the GPL 3.0 License.

## Author

Developed and maintained by **Daniel Dahme**  
GitHub: [@ddbase3](https://github.com/ddbase3)

---

Feel free to contribute or report issues via GitHub!

## Documentation

- [Frequently Asked Questions](docs/faq.md)
- [Privacy and data processing](PRIVACY.md)
- [ILIAS Resource Storage adapter](docs/ilias-resource-storage.md)


## BASE3 groups and feature audiences

The ILIAS-hosted Groups and Features administration surfaces use repeatable
user/role/criterion or group/user/criterion assignments. Discoverable code groups
and host-created groups share one effective group view and one criterion evaluator.
All persistable changes remain in ILIAS-backed settings (not the BASE3 core).
See [authorization-audiences.md](docs/authorization-audiences.md) for storage,
access restrictions, versioned migrations, and the `development` navigation rule.


### BASE3 group, feature and developer audiences

ILIAS user and role assignments plus discoverable `IUserCriterion`s share one
audience evaluator for groups and features. A feature can grant access to BASE3
groups, exact ILIAS users, native ILIAS roles and criteria (OR-composed). Native
ILIAS permissions remain authoritative for host resources.

Code-owned group criteria are immutable membership; administrators may add
criteria but cannot remove code-owned members from the UI. The framework owns
`anonymous` and `authenticated`; Base3Ilias owns `administration`, `testing` and
`presentation`; the ILIAS project plugin QualitusIlias owns `development`.
Only one implementation of each logical group name may be installed. Group and Feature
administration requires both native `system/admin` and BASE3 `development`
membership, including for direct HTTP requests. The optional `QualitusIlias`
project plugin owns this project's bootstrap `development` group. Configure a
exact initial ILIAS login name (or a verified, protected complete email address)
in that plugin **before** restricting the UI.

## Shared Groups and Features interfaces

The ILIAS admin navigation now points to the reusable `ClientStack` displays `authorizationgroupsdisplay` and `authorizationfeaturesdisplay`. `Base3IliasAudienceAdministrationAdapter` keeps the native `system/admin` and BASE3 `development` safety boundaries and delegates to Core AudienceCatalog and ClientStack IAudienceEditor. The two previous configuration classes remain only as immutable migration dependencies; their runtime catalog methods are removed. All stored group and feature keys are unchanged. Native ILIAS RBAC is not modified.

The native ILIAS role criterion owns its localized schema and role-ID field
titles in `lang/Criterion/{en,de}.ini`, using the existing
`ITranslation` service. ClientStack does not maintain ILIAS-specific
criterion labels or translation keys.

### Structured diagnostics

The ILIAS runtime now binds the framework's `IDiagnosticRunner` to `DiagnosticRunner`, using the existing `IClassMap`. The runner can be used by installed modules independently of ClientStack and performs no checks during bootstrap. Access to the administration UI and AJAX execution is authorized by the calling display; the runner itself does not make permission decisions or store results.

## General BASE3 log retention diagnostic

`Base3LogRetentionDiagnosticCheck` is a read-only `IDiagnosticCheck` in the privacy scope. It inspects the optional `base3_log` table and uses exactly the cleanup job's `base3logcleanupjob.active` setting and `base3ilias.job.base3logcleanup.retention_hours` state value. The nightly `Base3LogCleanupJob` and the diagnostic use `Base3LogRetention` as their common owner for retention values, cutoff formatting and schema existence. The default retention is 48 hours; the diagnostic checks rows older than retention plus 24 hours to allow the nightly job to execute. A disabled cleanup job reports failure even if no rows are overdue, provided the table exists. Missing tables report `not_applicable`; database problems yield `error`. Only counts are returned. The check never deletes logs.

## Native ILIAS application events (ILIAS 10+)

The native ILIAS component owns `component.xml` subscriptions and its `classes/class.il<Component>AppEventListener.php`. The component delegates received events to `Base3Ilias\Ilias\ApplicationEventDispatcher::handleEvent($component, $name, $parameters)`. The dispatcher boots the common BASE3 runtime for that ILIAS request and fires `Base3Ilias\Event\IliasApplicationEvent` over the existing `Base3\Event\Api\IEventManager`.

`Base3IliasRuntime` registers the event manager before initializing the plugins. This lets arbitrary BASE3 plugins subscribe independently during their own `init()` without depending on one another. `Base3Ilias` does not depend on any individual event consumer. The original source identifier, event name and parameters are preserved for consumers. The dispatcher does not store an event history or implement a secondary event bus.

For `components/Base3/`, `Base3IliasLabHost` is the native event receiver. For the Qualitus layout, `components/Qualitus/Base3Core` is the native event receiver. **Only one host wrapper should subscribe on a deployment.** Updating the reusable module alone does not make ILIAS subscribe to new event sources: update the active native component XML and its existing event-listener method as part of the same deployment. The native component event handler must retain its original user-lifecycle behavior. ILIAS 9 remains supported by its UIHook integration; no ILIAS 9 event receiver is added for indexing, so the index inventory job continues to provide consistency.

Native events are optional acceleration signals, not a guarantee that every content or role change was emitted. Consumers such as MissionBayIlias must provide authoritative periodic reconciliation.

## Unit tests

The `test/` directory contains focused PHPUnit tests for the BASE3 and ILIAS host
adapters, including the module registry, asset and translation resolution,
configuration and display metadata, file-management validation, authorization
boundaries, state storage, log retention and versioned settings migrations.
The filesystem fixtures use temporary module roots and clean up their own files.
Database-facing tests use `IDatabase` mocks and do not modify ILIAS tables.

The `test/Display/` suites exercise all nine ILIAS administration displays. They
cover localized configuration and secret masking, health checks for files,
directories and executable tools, dashboard status and log-file selection,
structured log parsing and capped log tails, error-log file containment and
read limits, request parameter redaction, missing user and object handling,
native role mapping, rendering contracts and endpoint generation. Filesystem
fixtures are temporary and are removed after each test. Tests that need native
ILIAS classes such as `ilIniFile`, `ilTree` and `ilRbacReview` are skipped when
those classes are unavailable, while framework-only checks remain executable
independently. No real ILIAS user, role, repository entry or database record is
modified.

The `test/Service/` suites also exercise the four audience and settings services:
form validation and complex criterion round-trips, discovered feature and group
catalogs, immutable code-owned membership, legacy migration boundaries, nested
group references, atomic validation before writes and administrative entry points.
These tests use isolated settings and class-map doubles; no ILIAS groups, roles or
database records are changed.

Tests use PHPUnit APIs shared by **11.5** (the ILIAS test runner) and **12.5**
(standalone BASE3). The ILIAS test runner uses `tools/test-bootstrap.php` to
register the discovered BASE3 modules' `src/` and `test/` namespaces with the
existing ILIAS Composer loader before running tests. It uses the existing
`Base3IliasModuleRegistry` for module paths and does not change the production
BASE3 autoloader or the standalone PHPUnit bootstrap. The repository's
`make test` target runs the configured suite; its coverage target requires an
installed PHP coverage driver.

The ILIAS-specific bootstrap, RBAC, storage and other host integrations still
require the real host runtime for end-to-end validation. A successful syntax
check or isolated PHP smoke test is not a substitute for a successful PHPUnit
run or an instrumented code- and class-coverage report.

### BASE3 service-adapter unit tests

The additional `test/Base3/` cases exercise request snapshot capture and restoration,
GET/POST source precedence, JSON and nested parameter handling, managed file
storage descriptors and settings/factory delegation, storage traversal rejection,
upload chunk and identifier validation, database-unavailable errors, service
locator precedence, session and authentication boundaries, host language and
configuration URL resolution, and safe usermanager operations. Test fixtures
preserve and restore modified PHP superglobals, including when their original
value was `null`. No test creates an ILIAS user, changes permissions, or writes
to a native resource storage area.

Adapter tests that require active ILIAS resource storage or bootstrap remain
host-dependent. The tests are written against PHPUnit 11.5 and 12.5 APIs,
but coverage percentages must be measured using a compatible PHP coverage
driver in each target environment. Isolated local checks cannot replace either
full host test suite.

### Additional BASE3 adapter coverage

The adapter tests under `test/Base3/` also exercise `Base3IliasBootstrap`,
`Base3IliasFileStorageFactory`, `Base3IliasFileStorageStakeholder`,
`Base3IliasFileStorage`, `Base3IliasManagedFileStorageService`,
`Base3IliasFileManagerHttpService`, `Base3IliasTranslation`,
`Base3IliasClassMap`, `Base3IliasRuntime` and the native user role catalog.
These cases verify resource identification and type validation, IRSS collection
membership and mutations, managed owner creation, copy and deletion,
configuration and catalog lookup, class discovery, file-manager endpoint input,
HTTP JSON status handling and restored process globals. Mocked IRSS and host
services prevent writes to native ILIAS repositories or user/role data.

`Base3IliasFileManagerHttpResponseTest` executes each response in a separate
PHP CLI process because the real response method terminates with `exit`.
The test host must permit PHP CLI subprocess execution for this test class.
The remaining tests use the active ILIAS/BASE3 test autoloader and PHPUnit
mocks; no alternate production service, permission path, or storage model is
introduced. Temporary filesystem fixtures and modified globals are restored.

Run the complete suite with the installed PHPUnit 11.5 (ILIAS) or 12.5
(standalone BASE3) and generate a **new instrumented** line/class coverage
report. Counts of test methods or classes named in test files are not coverage
percentages. In particular, native ILIAS filesystem and ResourceStorage API
behaviour must be verified on each supported host version.

### Additional plugin, authorization, ILIAS component and external container tests

The `test/Base3IliasPluginRegistrationTest.php` suite exercises the real
`Base3IliasPlugin::init()` registration path, canonical BASE3 services, host
container registration, aliases, ownership flags and the native file-storage
factory. The `test/Authorization/` suites exercise native authorization and
administration boundaries, including subject validation, ILIAS RBAC delegation,
create-object type requirements, feature audiences, batch preloading, native
rights catalog filtering and denial before write operations. They use mock
ILIAS RBAC services and do not modify the native rights database.

The `test/Ilias/` suites exercise component-root discovery, client artifact
cleanup and symlink safety, module asset contributions, component initialization
and application-event forwarding. All temporary directories and modified
runtime globals or static fields are restored. The
`test/External/IliasPsrContainerTest.php` suite verifies PSR container
lookup, missing services and delegation to the native ILIAS container.

Run the tests with the host's existing PHPUnit setup (11.5 for ILIAS or 12.5
for a compatible standalone installation). The native host and its classes
must be present for the ILIAS-dependent suites. These tests use only PHPUnit
APIs common to both supported PHPUnit versions. The module's line and class
coverage must be measured with the actual host test runner and a PHP coverage
driver; local isolated checks are not a substitute for that measurement.

### PHPUnit test hygiene

The component bootstrap, event dispatcher, runtime and plugin-registration tests restore static test state using `ReflectionProperty::setValue(null, $value)` for compatibility with recent PHP versions. The file-storage stakeholder tests use controlled ILIAS container and user mocks, including the system-owner path when the user service is absent. Neither test path requires a logged-in native ILIAS user.


## Plugin-owned ILIAS settings

The ILIAS Tools administration UI uses `ClientStack\Display\SettingsDisplay` with classmap-discovered `ISettingsTab` entries. `Base3Ilias/src/SettingsTab/` contributes the nine native ILIAS system displays. Every direct ILIAS display call requires both the tab feature and native `system/admin` authorization. `Base3IliasFileManagerOutput` recognizes only the project-composed, feature-visible `chatbotconfigsettingstab` owner (`uihk-chatbot/default`). The old `IBase3IliasSettings` service and its static list are retired; run the removal script supplied with the joint patch.

## Native mode notices

`IModeInfoProvider` is a discoverable description of one native ILIAS mode notice. It does not store or publish identity data. The actual feature owner supplies the notice, and the existing ILIAS UIHook registers the single native layout provider.

## Historical migration readiness

The existing migration classes in this plugin now implement the independent `ILegacyDatabaseMigration` marker and declare `down(): void` that throws `MigrationException('Not implemented')`. This is not a working reverse migration. Existing `up()` behavior, migration identities, versions, and providers are unchanged. The BASE3 runner skips only the stored checksum comparison for already-applied marked migrations; unapplied migrations still run forward and are recorded in `base3_migrations`. No database data or historical records are modified by this source update. The marker may be removed after the stored checksum has been deliberately reconciled with the final unmarked source file.


### Public BASE3 endpoint on ILIAS 11

`Base3Ilias` contributes `resources/base3.php` as an ILIAS `Endpoint`. The
standard ILIAS resource build (`composer du`) copies the file to
`public/base3.php`. As this PHP request starts outside the ordinary ILIAS
request lifecycle, the endpoint locates the ILIAS root and requires the
existing `vendor/composer/vendor/autoload.php` before calling
`Base3IliasRuntime::bootStandaloneAndDispatch(true)`. ILIAS Composer already
loads BASE3 component `src/` namespaces. No standalone `Base3Framework`
launcher, additional loader, or alternate classmap is installed.

### Classmap artifacts and execution identity

The ILIAS classmap supplies host module paths and manifest namespaces to the
shared scanner. It inherits generation and cache validation; interface-only
modules are indexed without instantiating their declarations.

The shared atomic cache writer applies ordinary file creation permissions before
publication. CLI and web users can share artifacts when the deployment directory
permissions and process umask permit access. Existing owner-only artifacts must
be repaired once by the deployment administrator.

Feature checks for explicitly addressed users resolve the exact native user through
IUsermanager, using the same logical audience as current-user checks. The worker
does not impersonate a logged-in user. Missing users, mismatched IDs, unsupported
subjects, unknown feature permissions, unavailable data and withdrawn audiences do
not allow access. Native repository RBAC and system administration remain unchanged.
The ILIAS audience editor obtains global role suggestions through the existing
IUsermanager; local role IDs remain valid. No Base3Backend installation is required.
