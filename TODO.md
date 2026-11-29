# Unity CLI migration

Keep the legacy Hub commands available when the bundled CLI is missing or its version lacks the operation. Preserve the existing PHP and Farah contracts when migrating each operation.

- [x] Use the CLI's JSON for installed Editor discovery and the Editor install path.
- [x] Expose CLI help through the existing Hub help asset when available.
- [x] Forward module installs to `editors module add` and use the installer's result.
- [ ] Migrate Editor installs to `install`. Verify fresh Editor and module installs with child modules on Windows and Linux, and check whether built-in download resume and retries cover our Windows Hub installer patches.
- [ ] Use `releases` where structured version and release-stream data suffice. Keep exact changeset lookup for consumers that require it when the CLI returns a null `revisionHash`.
- [ ] Make headless OAuth sign-in and Personal pre-activation part of the fresh-agent startup path. Verify a complete Editor run and the legacy fallback. In the Windows probe, the Editor accepted a pre-activated Personal license, then timed out after logging that it was rebuilding the asset database.
- [ ] Evaluate `license activate --generate-request` and `license activate --file` as replacements for the Editor's offline activation commands. The offline signing flow still needs to obtain the signed license.
- [ ] Evaluate `projects new`, `run`, `build`, and `test` against the current project, build, and test helpers. Preserve license-free scaffolding, build artifact validation, and combined test reports. Track UPM package installation separately from the CLI's `.unitypackage` commands.
