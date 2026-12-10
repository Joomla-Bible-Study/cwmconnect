# CWM Connect — Church Photo Directory for Joomla 6

[![CI](https://github.com/Joomla-Bible-Study/cwmconnect/actions/workflows/ci.yml/badge.svg)](https://github.com/Joomla-Bible-Study/cwmconnect/actions/workflows/ci.yml)

`pkg_cwmconnect` is a church photo directory component for Joomla 6, on PHP 8.4. It ships with a bundled birthday/anniversary site module and a Smart Search adapter for directory entries. The package element is `com_cwmconnect`; the PSR-4 namespace root is `CWM\Component\Cwmconnect`.

## Status

**2.0.0 is the first release of the rewrite** for Joomla 5 and 6 on PHP 8.4. Releases after 2.0.1 support Joomla 6 only; Joomla 5 sites stay on 2.0.1. The port from the Joomla 3 component (phases 0–9) and the v2 feature build (phases A–M of [`docs/v2-design.md`](docs/v2-design.md)) are complete.

It gives a church a members-only photo directory: optional one-way sync from Planning Center People, member self-service through My Profile, invitations, visibility each member controls, signed map feeds, directory PDFs, and Joomla privacy export and removal. What each release changed is in [`build/cwmconnect-changelog.xml`](build/cwmconnect-changelog.xml).

## Where to look first

| Document | Why |
|---|---|
| [`CLAUDE.md`](CLAUDE.md) | Project layout, target shape, command reference, dev-environment setup. Migration phase table. |
| [`docs/v2-design.md`](docs/v2-design.md) | v2 design spec — decisions, data model, sync architecture, UI surfaces, phase plan. |

## Quick start for contributors

```bash
composer install        # PSR-4 autoload + dev tooling (php-cs-fixer, phpunit, cwm/build-tools)
composer check          # lint:syntax + lint + test — runs in CI on every push
composer build          # build build/dist/pkg_cwmconnect-<version>.zip
```

Local dev against a real Joomla 6 install:

```bash
cp build.dist.properties build.properties   # one-time per clone; gitignored
composer setup                                # interactive wizard for install paths + DB creds
composer link                                 # symlink the component, module, finder plugin, media into each install
composer verify                               # confirm Joomla registered the extensions; --fix to reconcile
```

Full dev-environment reference: see the "Dev environment" section in [`CLAUDE.md`](CLAUDE.md).

## Sibling repositories

Referenced during the port and the modernization:

- [Proclaim](https://github.com/Joomla-Bible-Study/Proclaim) — gold-standard Joomla 5/6 namespaced layout.
- [CWMScriptureLinks](https://github.com/Joomla-Bible-Study/CWMScriptureLinks) — first cwm-build-tools consumer; mirror its `composer.json` script aliases and CI workflow.
- [CWMLivingWord](https://github.com/Joomla-Bible-Study/CWMLivingWord) — closest structural analog (component + bundled module + bundled task plugin packaged as `pkg_*`).
- [cwm-build-tools](https://github.com/Joomla-Bible-Study/cwm-build-tools) — shared toolchain (release, package, ARS publish, changelog, language sync).

## License

GNU General Public License version 2 or later. See [LICENSE.txt](LICENSE.txt).
