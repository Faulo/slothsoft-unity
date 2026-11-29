# Unity CLI migration

Keep the legacy Hub commands available when the bundled CLI is missing or its version lacks the operation. Preserve the existing PHP and Farah contracts when migrating each operation.

- [x] Use the CLI's JSON for installed Editor discovery and the Editor install path.
- [ ] Expose CLI help through the existing Hub help asset when available.
- [ ] Read installed module status from `editors module list`. Preserve the existing module checks for older Editors and Hub installations.
- [ ] Migrate Editor and module installs to `install` and `install-modules`. Test real installs on Windows and Linux, verify child module selection, and check whether built-in download resume and retries cover our Windows Hub installer patches. The bundled beta.13 writes Android dependency messages ahead of its JSON, even with `--quiet`.
- [ ] Use `releases` where structured version and release-stream data suffice. Keep exact changeset lookup for consumers that require it when the CLI returns a null `revisionHash`.
- [ ] Make headless OAuth sign-in and Personal pre-activation part of the fresh-agent startup path. Verify a complete Editor run and the legacy fallback. In the Windows probe, the Editor accepted a pre-activated Personal license, then timed out after logging that it was rebuilding the asset database.
- [ ] Evaluate `license activate --generate-request` and `license activate --file` as replacements for the Editor's offline activation commands. The offline signing flow still needs to obtain the signed license.
- [ ] Evaluate `projects new`, `run`, `build`, and `test` against the current project, build, and test helpers. Preserve license-free scaffolding, build artifact validation, and combined test reports. Track UPM package installation separately from the CLI's `.unitypackage` commands.
