# Slothsoft Unity

[![Packagist Version](https://img.shields.io/packagist/v/slothsoft/unity)](https://packagist.org/packages/slothsoft/unity)
[![PHP Version Support](https://img.shields.io/packagist/php-v/slothsoft/unity)](https://www.php.net/)
[![Documentation](https://img.shields.io/badge/docs-reference-blue.svg)](https://faulo.github.io/slothsoft-unity/)
[![Test Status](https://github.com/Faulo/slothsoft-unity/actions/workflows/ci-tests.yml/badge.svg)](https://github.com/Faulo/slothsoft-unity/actions/workflows/ci-tests.yml)
[![license badge](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

Unity automation helpers for slothsoft packages and CI jobs.

This package wraps Unity Hub, Unity Editor batchmode, Unity project/package metadata, Steam build file generation, DocFX setup, and Farah executable assets behind PHP classes and Composer binaries. It is primarily used for repeatable CI workflows around Unity projects: install the required editor, prepare licensing, install modules, run tests, build players, execute editor methods, inspect project settings, and create temporary projects for local packages.

This is an older slothsoft package with active Unity automation code and some historical compatibility code. Most classes in `src/` are still live; the `Slothsoft\Unity\MLAgents` namespace is legacy and should not be used for new code.

## Compatibility Policy

Semantic versioning is in effect. Public classes are public API, including public constructors, methods, constants, and properties. Public signatures must remain backward-compatible unless an API-breaking change is specifically requested for a major release.

All code in this package must remain syntactically valid on the PHP version declared by `PHP_VERSION` in `.env` and behaviorally compatible with every PHP version covered by CI.

Bug fixes are allowed in every area of the package, including legacy APIs. Legacy APIs should not be used for new code, but they are still expected to keep working for existing consumers when practical.

Adding dependencies is acceptable when the dependency is justified by the change and remains compatible with this package's supported PHP versions.

## Current / Supported Areas

These parts are suitable for use in new or maintained Unity automation code:

- `Slothsoft\Unity\UnityHub`
  - Process-wide Unity Hub facade for locating Unity Hub, listing installed editors, installing editors and modules, resolving Unity changesets, preparing license files, and finding Unity projects or packages.
  - Uses `HubLocatorInterface` implementations for platform-specific Unity Hub command discovery.
- `Slothsoft\Unity\UnityCLI`
  - Wraps the CLI bundled with Unity Hub. `UnityHub::getCLI()` discovers the executable. `getVersion()` probes on demand and caches the result per executable for the PHP process. Each operation checks its own version requirements.
- `Slothsoft\Unity\UnityEditor`
  - Wrapper around one Unity Editor installation.
  - Executes editor batchmode commands, installs editor modules, creates empty projects, and handles license activation retries.
- `Slothsoft\Unity\UnityProject` and `UnityProjectInfo`
  - Unity project model loaded from `ProjectSettings/ProjectVersion.txt`, `ProjectSettings/ProjectSettings.asset`, `Packages/manifest.json`, and `Packages/packages-lock.json`.
  - Supports project version reads/writes, PlayerSettings lookup, asset iteration, editor-method execution, Unity Test Runner execution, player builds, editor/module installation, and licensing checks.
- `Slothsoft\Unity\UnityPackage` and `UnityPackageInfo`
  - Unity package model loaded from `package.json`.
  - Creates temporary empty Unity projects with a local package installed under `Packages/`.
- `Slothsoft\Unity\UnityBuildTarget`
  - Maps package build targets (`windows`, `linux`, `mac`) and scripting backends to Unity module IDs, build output names, and batchmode build arguments.
- `Slothsoft\Unity\UnityEnvironment`
  - Reads Unity-related environment variables for no-graphics mode, Accelerator configuration, and log routing.
  - Provides colored formatting for command, stdout, stderr, license, and cache logs.
- `Slothsoft\Unity\UnityLicensor`
  - Browser-style workflow for signing Unity manual activation files when Unity credentials are available in the environment.
- `Slothsoft\Unity\ExecutionError`, `JUnit`, `JsonUtils`, and `MailboxAccess`
  - Shared support utilities for process failures, JUnit date formatting, JSON reads/writes, and mailbox lookup for external verification codes.
- `Slothsoft\Unity\LocateHubFromCommand`, `LocateHubFromWindowsRegistry`, and `LocateHubNull`
  - Unity Hub locator strategies used by `UnityHub`.
- `Slothsoft\Unity\Steam`
  - `AppBuild` generates Steam VDF app build files.
  - `SteamCMD` signs in through `steamcmd`, optionally retrieving Steam Guard codes through `MailboxAccess`.
- `Slothsoft\Unity\DocFX`
  - `Settings` creates DocFX configuration and table-of-contents files for Unity projects and supported documentation templates.
- `Slothsoft\Unity\DotNet`
  - `FormatLog` converts `dotnet format` JSON reports into DOM documents that can be transformed to JUnit XML.
- `Slothsoft\Unity\Git`
  - `GitProject` is a small git process wrapper used by older automation flows. It is live code, but be careful when using its mutating operations.
- `Slothsoft\Unity\Assets`
  - Farah executable builders and parameter filters that back the command-line tools and `farah://slothsoft@unity/...` asset URLs.
  - Project assets cover method execution, builds, tests, module installation, project version reads/writes, and project setting lookup.
  - Package assets cover temporary project creation with a local package installed.
  - Hub assets expose Unity Hub help output.
- `assets/`
  - Farah manifest, XSLT transformation assets, and DocFX templates used by the Composer binaries and Farah URLs.
- `scripts/`
  - Composer binaries for Unity, Steam, DocFX, version, and report-conversion workflows.

## Legacy Areas

These components are included for historical reasons. Do not use them for new code unless you are maintaining an existing workflow.

- `Slothsoft\Unity\MLAgents`
  - Legacy helpers for Python virtualenv setup and Unity ML-Agents training runs.
  - New ML-Agents workflows should use maintained Python and Unity tooling directly.

## Farah Assets

The package registers a Farah module with executable assets for Unity automation. Those assets are the implementation layer behind most Composer binaries.

Example asset groups:

```text
farah://slothsoft@unity/hub/help
farah://slothsoft@unity/project/method
farah://slothsoft@unity/project/method-junit
farah://slothsoft@unity/project/empty-project
farah://slothsoft@unity/project/build
farah://slothsoft@unity/project/build-junit
farah://slothsoft@unity/project/tests
farah://slothsoft@unity/project/tests-junit
farah://slothsoft@unity/project/module
farah://slothsoft@unity/project/module-junit
farah://slothsoft@unity/project/version
farah://slothsoft@unity/project/setting
farah://slothsoft@unity/package/install
farah://slothsoft@unity/package/install-junit
farah://slothsoft@unity/package/install-workspace
```

See `assets/manifest.xml` for the canonical asset definitions and parameter filters.

## Command-Line Usage

Set `UNITY_LEGACY_BEE_COMPAT=1` to prepare Linux Unity 2021.3 editors immediately
before execution to work around a Bee stdin-canary deadlock. Preparation
covers installed and newly downloaded editors, removes only `--stdin-canary`, and
preserves the original executable as `Editor/Data/bee_backend.unity-original`.
Other Unity release lines and Windows editors are unchanged. Preparation requires
a writable editor cache once; an already prepared cache can be mounted read-only.
Concurrent preparations are serialized and unrecognized replacements are rejected.
The workaround persists in the cache and bypasses Bee's editor progress-bar
cancellation mechanism. Batch hosts must terminate all invocation descendants on
cancellation. To remove the workaround, unset the option and reinstall the editor
or restore the saved original and remove its `.unity-marker` and `.unity-lock`
companion files when no editor commands are active.

Install dependencies first:

```bash
composer install
```

All commands are executed through Composer:

```bash
composer exec <command> -- <arguments>
```

### `unity-command` (preferred Unity CI API)

Use `unity-command` for new Unity automation. It is a Symfony Console application, so `list` and each command's `--help` output are the canonical command reference.

```bash
composer exec unity-command -- list
composer exec unity-command -- build --help
```

Available operations are:

```text
unity-command build [--junit PATH] WORKSPACE [BUILD_PATH] [PLATFORM]
unity-command empty-project [--junit PATH] WORKSPACE [VERSION]
unity-command method [--junit PATH] WORKSPACE METHOD [--] [ARG...]
unity-command start [--junit PATH] WORKSPACE METHOD [--] [ARG...]
unity-command module-install [--junit PATH] WORKSPACE MODULE...
unity-command package-install [--junit PATH] WORKSPACE PACKAGE
unity-command tests [--junit PATH] WORKSPACE MODE...
```

Without `--junit`, Unity process output is streamed immediately with its stdout/stderr distinction intact. The command prints each shell-escaped Unity invocation before it runs, prints a process summary afterward, and uses its exit code for the final result; internal Farah result XML is never printed.

Use `--junit PATH` to write a UTF-8 JUnit report. Relative paths use the process working directory, missing parent directories are created, and an existing report is atomically replaced. Normal live output remains unchanged. Use `--junit -` when the report itself must be written to stdout; in that mode stdout contains only the complete XML document and all normal output is redirected to stderr.

Successful commands return `0`. Invalid command-line input returns `2`, and application or semantic failures return `1`. Unless an operation verifies a more specific postcondition as described below, a non-zero Unity process exit code is returned unchanged. Failure to create or validate a requested report returns `1`.

`tests` evaluates each requested mode independently. A fresh, valid Unity `test-run` report is authoritative even if Unity exits non-zero; the exit is retained as warning metadata while the report determines the command result. A mode that produces no usable report contributes one synthetic infrastructure error without hiding valid results from other modes.

`module-install` forwards the requested modules to the bundled CLI's `editors module add`, which returns success when the modules are already installed. Older Hub installations use the legacy `install-modules` command, which can return a nonzero exit status for repeat requests. The installer supplies the output and exit status.

Arguments after `--` are forwarded unchanged by `method` and `start`, including option-like values:

```bash
composer exec unity-command -- method ./Project Namespace.Type.Method -- --method-option value
```

Package-authored command-line diagnostics mask the values of `UNITY_CREDENTIALS_PSW`, `STEAM_CREDENTIALS_PSW`, and `EMAIL_CREDENTIALS_PSW` with `[REDACTED]`. This does not change the arguments passed to Unity or SteamCMD, or filter output from those programs.

`package-install` accepts a missing path, an empty directory, or an exact Unity project root as `WORKSPACE`. Missing and empty workspaces are initialized; an existing project is reused without changing its Unity version or project settings. A non-empty directory that is not itself a Unity project is rejected. Existing manifest data is preserved where it does not conflict with installation data, dependencies are merged by package name, lists are de-duplicated, and scoped registries are merged by URL. The embedded package directory is fully replaced.

### Compatibility and utility binaries

The original Unity binaries remain supported with their 2.20 argument order, defaults, output, and behavior. They are intentionally independent from `unity-command`; notably, legacy `unity-package-install` remains `PACKAGE WORKSPACE` and the legacy report-producing commands continue writing JUnit XML to stdout. They emit no runtime deprecation warnings.

Composer also accepts the historical form without `--`; the examples below keep that shorter form because these bundled scripts document it.

### `autoversion`

Determine the version of a repository based on its tags and commits.

```bash
composer exec autoversion plastic|git "path/to/repository"
```

### `steam-buildfile`

Create a Steam app build VDF file.

```bash
composer exec steam-buildfile "path/to/root" "path/to/logs" AppID [DepotID=path/to/depot]+ [SetLive]
```

### `steam-login`

Sign in to Steam through `steamcmd`.

Uses `STEAM_CREDENTIALS_USR` and `STEAM_CREDENTIALS_PSW`. If mailbox credentials are configured, `EMAIL_CREDENTIALS_USR` and `EMAIL_CREDENTIALS_PSW` may be used to retrieve a Steam Guard code.

```bash
composer exec steam-login
```

Steam login timeouts report the duration and exit with a nonzero status. Package-generated login diagnostics mask the Steam password and Steam Guard code. PHP callers of `SteamCMD::login()` receive a sanitized `RuntimeException` on timeout.

### `transform-dotnet-format`

Transform a `dotnet format` JSON report to JUnit XML and write the XML to stdout.

```bash
composer exec transform-dotnet-format "path/to/format-report.json"
```

### `unity-build`

Build a Unity project.

```bash
composer exec unity-build "path/to/project" ["path/to/build"] [Platform]
```

### `unity-documentation`

Create a DocFX documentation template in `.Documentation` below the project root. The generated template can be built from there with `dotnet tool run docfx`; generated HTML is written to `.Documentation/html`.

```bash
composer exec unity-documentation "path/to/project" [template=default+mermaid]
```

Supported templates:

- `default`
- `default+mermaid`
- `unity`
- `singulinkfx+mermaid`

### `unity-help`

Show help from the Unity CLI bundled with Unity Hub. Older installations use the Hub's headless help.

```bash
composer exec unity-help
```

### `unity-empty-project`

Create a new empty Unity project with the latest final editor version matching the requested version prefix.

```bash
composer exec unity-empty-project "path/to/new-project" [6000.0]
```

### `unity-method`

Run a specific editor method inside a Unity project and quit Unity afterward.

```bash
composer exec unity-method "path/to/project" "Method.To.Execute" ["additional params", ...]
```

### `unity-start`

Start a specific editor method inside a Unity project without forcing `-quit`.

The method must call `EditorApplication.Quit()` or otherwise arrange for Unity to exit.

```bash
composer exec unity-start "path/to/project" "Method.To.Execute" ["additional params", ...]
```

### `unity-module-install`

Install Unity modules for the editor used by a Unity project. Run the bundled CLI's `modules list <editor-version>` command to inspect available module IDs. On older Hub installations, see `unity-help`.

```bash
composer exec unity-module-install "path/to/project" [module-id]+
```

### `unity-package-install`

Create a new Unity project and install a local package into it.

```bash
composer exec unity-package-install "path/to/project/Packages/path-to-package" "path/to/new-project"
```

### `unity-project-setting`

Read one PlayerSettings value from a Unity project.

```bash
composer exec unity-project-setting "path/to/project" "setting-name"
```

### `unity-project-version`

Read or write the `bundleVersion` of a Unity project.

```bash
composer exec unity-project-version "path/to/project" get|set ["new-version"]
```

### `unity-tests`

Run Unity Test Runner tests inside a Unity project.

```bash
composer exec unity-tests "path/to/project" [EditMode|PlayMode|Platform]+
```

## Environment

Useful environment variables:

- `UNITY_NO_GRAPHICS`
  - Set to `1` to pass `-nographics` to Unity Editor commands.
- `UNITY_ACCELERATOR_ENDPOINT`
  - Unity Accelerator endpoint in `ip:port` form.
- `UNITY_ACCELERATOR_PARAMS`
  - Additional Unity Accelerator command-line parameters.
- `UNITY_LOGGING`
  - Whitespace-separated log channels. Supported values are `all`, `none`, `stdin`, `stdout`, `stderr`, `licensor`, and `cache`.
- `UNITY_EMPTY_MANIFEST`
  - Path to the empty package manifest copied into temporary package-install projects.
- `UNITY_CREDENTIALS_USR` and `UNITY_CREDENTIALS_PSW`
  - Unity account credentials for CLI sign-in and manual activation signing.
- `STEAM_CREDENTIALS_USR` and `STEAM_CREDENTIALS_PSW`
  - Steam credentials for `steam-login`.
- `EMAIL_CREDENTIALS_USR` and `EMAIL_CREDENTIALS_PSW`
  - Mailbox credentials used to retrieve Unity and Steam email verification codes.

Personal activation uses bundled CLI 0.1.0-beta.7 or newer. With CLI 1.0.0-beta.13
or newer and Unity account credentials configured, the package checks for an
active license before the first Editor run. If needed, it signs in through
Unity's account flow and activates Personal with `--non-interactive` and
`--accept-eula`. It reads an emailed verification code from the configured mailbox
if Unity requests one. On Linux, the beta.13 sign-in needs a working credential
store such as an unlocked Secret Service keyring. The package uses manual
activation and web signing if the CLI path is unavailable or fails.

`MailboxAccess` uses a PHP IMAP client for Unity and Steam verification mail.
The native `ext-imap` extension is no longer required. The default connection
uses TLS on port 993 with certificate verification and requires PHP OpenSSL
support. The custom server argument accepts paths such as
`{mail.example.com:993/imap/ssl}Verification` with `/tls` for required STARTTLS,
`/notls` for plain IMAP, and `/novalidate-cert` for an explicit certificate
verification override. Omitting the encryption option uses STARTTLS when the
server advertises it.

## Development Notes

Some APIs use global or static process state, especially `UnityHub`, `UnityEnvironment`, `UnityPackage`, the Hub locator configuration, and license/cache folders. Tests that exercise stateful behavior should isolate side effects with `@runInSeparateProcess`.

Tests may create temporary files through `temp_file`, `temp_dir`, or `Slothsoft\Core\IO\FileInfoFactory::createTempFile`; those helpers do not require manual cleanup. Files in `test-files/` are canonical fixtures.

The local development environment should provide the Composer development extensions. If an optional extension or platform feature is unavailable, affected tests may be skipped or impossible to run locally. Skipped tests should be treated as intentionally skipped unless the task is specifically about test skipping.

Use `.editorconfig` for coding style. Run PHPUnit and PHPStan at the configured
level in the DDEV runtime.

```bash
ddev exec php vendor/bin/phpunit --colors=never
ddev exec php vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --no-progress --error-format=json
```

Generate API documentation with:

```bash
vendor/bin/phpdoc
```

## Installation

```bash
composer require slothsoft/unity
```

## Requirements

See `composer.json` for required PHP extensions and optional development extensions.
