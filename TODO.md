# Unity CLI migration

Keep the legacy Hub commands available when the bundled CLI is missing or its version lacks the operation. Preserve the existing PHP and Farah contracts when migrating each operation.

- [x] Use the CLI's JSON for installed Editor discovery and the Editor install path.
- [x] Expose CLI help through the existing Hub help asset when available.
- [x] Forward module installs to `editors module add` and use the installer's result.
- [x] Use `install` for fresh Editor and module installations and refresh installed Editor discovery. Verified Editor plus WebGL installs and Android child-module selection with beta.13 on Windows and Linux.
- [x] Verify Windows download retries. Beta.13 retried a dropped CDN connection and kept the partial Editor installer. Keep the retry patch for the legacy Hub path. A force-stopped CLI install can still report an active install on `--resume`.
- [x] Use `releases` to select the latest matching Editor where the catalog suffices. Use the public Release API for LTS selection because beta.13 includes extended-support builds in the same stream. Keep targeted lookup for missing candidates and changesets.
- [x] Sign in and pre-activate Personal before the first Editor run. Verified complete beta.13 Editor runs on Windows and on Linux with a session keyring. The stock Linux image used the legacy fallback and completed its Editor run.
- [ ] Evaluate `license activate --generate-request` and `license activate --file` as replacements for the Editor's offline activation commands. The offline signing flow still needs to obtain the signed license.
- [ ] Evaluate `projects new`, `run`, `build`, and `test` against the current project, build, and test helpers. Preserve license-free scaffolding, build artifact validation, and combined test reports. Track UPM package installation separately from the CLI's `.unitypackage` commands.
