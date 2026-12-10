# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project status

cwmconnect is in **active modernization**: a Joomla 3.x / PHP 7.x component is being rewritten as a Joomla 6 / PHP 8.4 package (`pkg_cwmconnect`; 2.0.0 and 2.0.1 also ran on Joomla 5.4) following the [Proclaim](../Proclaim) layout and the [cwm-build-tools](../cwm-build-tools) toolchain (with [CWMScriptureLinks](../CWMScriptureLinks) and [CWMLivingWord](../CWMLivingWord) as the wire-in references).

The legacy Joomla 3 source tree has been deleted in phases 4a–4d. Every component / module / plugin runtime path now lives under `admin/src/`, `site/src/`, `modules/site/mod_birthdayanniversary/src/`, and `plugins/finder/cwmconnect/src/`.

## Implementation phases

### Port (phases 0–9): Joomla 3 → Joomla 5/6 / PHP 8.4

| # | Phase | State |
|---|---|---|
| 0 | Decisions: package layout, naming, drop legacy search plugin | done |
| 1 | Toolchain swap (composer / cwm-build-tools / CI / package wrapper) | done |
| 2 | Manifests: `<namespace>` + `<compatibility>` + `<scriptfile>script.php</scriptfile>` for component, module, finder plugin | done |
| 3a | Dispatch infra: `admin/services/provider.php` + admin/site Dispatcher + Extension class | done |
| 3b | Admin PSR-4 entities + singletons + helpers + HTML services + custom fields (all under `admin/src/`) | done |
| 4a | Drop legacy admin entry stubs (`admin/api.php`, `admin/cwmconnect.php`, `admin/controller.php`) | done |
| 4b | Port `site/` to PSR-4 under `site/src/` (Controller, Model, View, Helper, Router, Service) | done |
| 4c | Rewrite `mod_birthdayanniversary` with the J5 Dispatcher pattern | done |
| 4d | Rewrite `plugins/finder/cwmconnect` as event subscriber (`SubscriberInterface`) | done |
| 5a | PHP 8.4 minimum: composer.json + manifest `<php minimum>` + CI workflow | done |
| 5b | `admin/src/` idioms: `declare(strict_types=1)`, tight type declarations, property promotion, `readonly`, PHP 8.4 features where they fit | done |
| 5c | `site/src/` idioms | done |
| 5d | Module + finder plugin idioms | done |
| 6 | Frontend: drop LESS pipeline, register WebAssets via `joomla.asset.json` | done |
| 7 | SQL: utf8mb4 + J5/J6 update files | done |
| 8 | Tests + CI parity (`tests/unit/`, J5×J6 × PHP 8.4 matrix) | done |
| 9 | Release plumbing: changelog + `<changelogurl>` + ARS category and update stream | done |

### Feature build (phases A–M): v2 design spec implementation

| # | Phase | PRs | State |
|---|---|---|---|
| A | Data model — new columns + `feed_tokens` table, migration SQL | #115 | done |
| B | PC client + config screen — token storage, API helpers | #116 | done |
| C | Sync core — People + filter, first end-to-end sync | #117 | done |
| D | Custom fields — mapping screen + field-data writes | #120–#121 | done |
| E | Photos — avatar download + cache | #121 | done |
| F | Admin form lock — read-only rendering of PC-mapped fields | #122 | done |
| G | Front-end member views — browse, profile, search, login wall | #123 | done |
| H | Member self-service portal — myprofile view, 4 pairing triggers, admin pair UI, J6 audit | #124–#128 | done |
| I | Self-service PDF — mpdf as `lib_mpdf` Joomla library, `format=pdf` view | #129 | done |
| J | KML feed — signed token auth, admin token CRUD, `format=kml` view | #130 | done |
| K | Admin print directory — PDF via mpdf, hidden-member override | #131 | done |
| L | Privacy plugin — GDPR export + pseudonymisation (`plg_privacy_cwmconnect`) | #132 | done |
| M | Polish — finder hidden-row fix, `createQuery()` sweep (62→0), action logs | #133 | done |

**All spec phases complete**, live testing is done, and **2.0.0 is the first release** of the rewrite (ARS category 2, update stream 3; see "ARS IDs" below).

## Target shape (Proclaim-mirrored, unprefixed Joomla-standard naming)

```
cwmconnect.xml                          # type=component, J6, php 8.4
cwmconnect.script.php                   # rewritten for namespaced base
admin/
  services/provider.php                      # registers MVCFactory + ComponentDispatcherFactory
                                             # + RouterFactory + CategoryFactory, and nothing else:
                                             # the component's container is unreachable from its code
  src/
    Controller/{Member,Members,Familyunit,Familyunits,Dirheader,Dirheaders,
                Position,Positions,Kml,Kmls,Cpanel,Geoupdate,Geostatus,
                Database,Reports,Info}Controller.php
    Model/{Member,Members,…}Model.php
    Table/{Member,Familyunit,Dirheader,Position,Kml}Table.php
    View/{Member,Members,…}/HtmlView.php
    Field/
    Helper/
    Dispatcher/Dispatcher.php
    Extension/CwmconnectComponent.php
  forms/                                     # XML form definitions
  language/
  sql/{install.mysql.utf8.sql, updates/mysql/}
  tmpl/                                      # ← admin view templates land here
site/
  src/{Controller,Model,View,Helper,Dispatcher,Service}/
  forms/  layouts/  tmpl/  language/
modules/site/mod_birthdayanniversary/        # rewritten with Dispatcher pattern
plugins/finder/cwmconnect/              # rewritten as event subscriber
media/com_cwmconnect/{css,js,images}    # legacy LESS dropped; joomla.asset.json
build/
  pkg_cwmconnect.xml                         # package wrapper manifest          ✅ phase 1
  cwmconnect-changelog.xml                   # ← phase 9
cwm-build.config.json                        # build-tools config                 ✅ phase 1
composer.json                                # PHP 8.4 / PSR-4 / cwm/build-tools  ✅ phase 1
.github/workflows/ci.yml                     # GH Actions                         ✅ phase 1
```

PSR-4 roots: `CWM\Component\Cwmconnect\Administrator\` → `admin/src/`, `CWM\Component\Cwmconnect\Site\` → `site/src/`.

**Naming convention:** unprefixed, Joomla-standard. The component manifest's `<namespace path="src">CWM\Component\Cwmconnect</namespace>` plus PSR-4 in [composer.json](composer.json) provide full isolation — no need for the `Cwm` class-name prefix that Proclaim uses (we're skipping that historical workaround). Cross-reference `com_content` in [joomla-cms](../joomla-cms) for the canonical pattern.

## Sibling repos referenced during migration

- [../Proclaim](../Proclaim) — gold-standard Joomla 5/6 namespaced layout. Mirror its `admin/services/provider.php`, dispatcher, extension class, and admin/site `src/` tree shape (but not its `Cwm`-prefixed class names).
- [../CWMScriptureLinks](../CWMScriptureLinks) — first cwm-build-tools consumer. Mirror its `composer.json` script aliases, `cwm-build.config.json`, and `.github/workflows/ci.yml`.
- [../CWMLivingWord](../CWMLivingWord) — closest *structural* analog (component + bundled module + bundled task plugin packaged as `pkg_*`). Mirror its `cwm-build.config.json` `manifests.extensions[]` shape and its `build/pkg_*.xml` wrapper manifest.
- [../cwm-build-tools](../cwm-build-tools) — the toolchain itself (CHANGELOG documents what's actually shipped). `PackageBuilder` / `Packager` / the `cwm-package` binary are implemented; cwmconnect drives them from the `build:` + `package:` blocks in [cwm-build.config.json](cwm-build.config.json) and no longer owns a `build/build-package.php`.

## Common commands

```bash
composer install                 # PSR-4 autoload + dev tooling (cwm/build-tools, php-cs-fixer, phpunit)
composer lint:syntax             # parallel php -l across admin/src + site/src + modules + plugins
composer lint                    # php-cs-fixer dry-run
composer lint:fix                # php-cs-fixer write
composer lint-queries            # $db->createQuery() over $db->getQuery(true)
composer lint-deprecations       # Joomla 6/7 upgrade blockers (bootstrap.modal, jQuery, Joomla.Modal)
composer lint-comments           # issue numbers don't belong in comments — git blame already links them
composer lint-workflows          # CI path filters that match no tracked file (fails closed: job silently skipped)
composer test                    # phpunit (tests/unit/)
composer check                   # lint:syntax + the four lint-* checks + lint + test
composer build                   # pkg_cwmconnect-{version}.zip via cwm-package (8 inner zips)
composer release -- <version>    # 9-step pipeline via cwm-release, through pull requests (release.viaPullRequest)
composer bump-version            # cwm-bump: write a version into every manifest
composer ars-list                # discover ARS categoryId/updateStreamId for cwm-build.config.json
```

Frontend assets pipeline (npm — required after clone before `composer link` so `media/com_cwmconnect/js/` exists):

```bash
npm install                      # installs eslint + rollup + plugins
npm run build                    # bundles build/media_source/**/*.es6.js → media/**/*.js (+ .min.js + .gz)
npm run watch                    # rebuilds on save during dev
npm run lint                     # eslint . (uses eslint.config.mjs which extends the cwm-build-tools base)
npm run lint:fix                 # eslint . --fix
```

JS source lives at `build/media_source/com_cwmconnect/js/*.es6.js` and gets bundled (rollup + terser + gzip) into `media/com_cwmconnect/js/`. `media/com_cwmconnect/{css,js}/` are gitignored — they are build outputs, regenerated by `npm run build`. Legacy CSS / JS files committed before this convention landed are "soft tracked" (still in git, but new files in those dirs won't be auto-added). Migrate legacy files into `build/media_source/` as you touch them.

The legacy `composer phpcs` script and the Phing build under `build/build.xml` were removed in phase 1; PHPCS / Joomla coding standards have been replaced by `php-cs-fixer`, and Phing has been replaced by `cwm-build-tools` (`cwm-package`, driven by `cwm-build.config.json`).

## Dev environment

The full dev-environment surface is driven by [cwm-build-tools](../cwm-build-tools) v0.4+:

```bash
cp build.dist.properties build.properties     # one-time per clone
composer setup                                  # interactive: install paths, DB creds
composer joomla-install                         # optional: download Joomla into each path
composer link                                   # symlink everything into each install
composer verify                                 # confirm extensions registered, --fix to reconcile
composer link-check                             # day-to-day: are the symlinks still healthy?
composer clean                                  # remove all dev symlinks
```

`composer link` reads [cwm-build.config.json](cwm-build.config.json) and creates **relative** symlinks for the component (`admin/`, `site/`, `media/`), the bundled module (`mod_birthdayanniversary`), the bundled finder plugin, and the internal `admin/cwmconnect.xml` mirror (the [cwmconnect.xml](cwmconnect.xml) source-of-truth lives at the root; Joomla expects it under `admin/` when the component is installed, so the linker mirrors it). `build.properties` is gitignored — secrets stay on your machine.

### Test-installing the built package

The linked dev installs can't show whether the package *installs*: they see every file whether or not a manifest lists it. Run Joomla's real installer on a throwaway DDEV site instead (cwm-build-tools 1.38+; `--path <dir>` puts the site elsewhere than beside the repo):

```bash
composer build
libraries/vendor/bin/cwm-site-create cwmconnect-j6 --role test --php 8.4 --joomla 6.2.0 \
    --db-port 33065 --package build/dist/pkg_cwmconnect-<version>.zip
build/install-check/db-check.sh cwmconnect-j6     # extension rows, admin menu, schema, installed files
(cd <site> && ddev exec php cli/joomla.php config:set error_reporting=maximum)   # so warnings reach the page
build/install-check/smoke.sh cwmconnect-j6        # every admin view, Options, the guest wall, the member views
libraries/vendor/bin/cwm-site-remove cwmconnect-j6 --yes
```

- **Add `builder.installs = j6dev` to `build.properties` before the first `cwm-site-create`.** The tool appends each new site to that line but never creates it, and the `builder.<id>.path` key it writes flips install discovery to path-only, silently dropping j6dev from `composer link`. cwmconnect isn't linked into j5-dev, which stays on PHP 8.3 for other projects.
- **Pass `--db-port`.** The tool's free-port check misses ports DDEV reserves for stopped projects; on this machine 33061–33063 belong to the Proclaim test sites.

**Live tests** are in [build/e2e/](build/e2e/README.md). These Python scripts use a test site the way members, leaders and administrators do, through HTTP, its database and its Mailpit.
- `build/e2e/build_install.sh <site>...` builds the package and installs it on each site as an update.
- `build/e2e/regress.sh <site>` runs the regression set, then both install checks.
- `python3 build/e2e/feed_update_e2e.py <site>` updates a test site from the published update feed through Joomla's own updater, to check that sites can take a release. It snapshots the site's database first.
- Every script refuses a site whose `builder.<site>.role` isn't `test`.

Keep scripts there, not in the session scratchpad: macOS clears `/private/tmp`, and that wiped the scripts once.

**Stop the test sites when you're done with them.** Do it at the end of the task, before reporting back or waiting on CI or a merge, unless the very next step needs them. Stop only the sites you used, because another project's sites may be in use:

```bash
ddev stop cwmconnect-j6                   # removes its containers; the database stays
ddev list                                # nothing else running? `ddev poweroff` also stops the router and SSH agent
docker ps -a --format '{{.Names}}' | grep '^ddev-cwmconnect'   # must print nothing
```

`ddev pause` doesn't count as stopped. Nor do the exited containers a Docker Desktop restart leaves behind. `ddev stop` removes both. `ddev start <site>` brings a site back.

## Things to watch out for

- **Joomla 6 only.** Decided 2026-12-10. 2.0.0 and 2.0.1 also ran on Joomla 5.4, and Joomla 5 sites stay on 2.0.1. The dev box j5-dev has to stay on PHP 8.3 for other projects' Joomla 5 support, while cwmconnect needs PHP 8.4, which Joomla 6 doesn't change.
  - The package's install script refuses an older Joomla before any part installs. The component's script checks again, and the manifests claim only Joomla 6.
  - [SupportedVersionsTest](tests/unit/Package/SupportedVersionsTest.php) keeps them in step. The release environments in `cwm-build.config.json` leave out ARS's Joomla 5 environment (45).
- **A file a change removes stays on updated sites.** Joomla's update copies each folder over the installed one, but never deletes what has gone from it.
  - When a change deletes or renames a shipped file, add its installed path to `ObsoleteFiles::FILES` (or `FOLDERS`) in [ObsoleteFiles](admin/src/Service/Install/ObsoleteFiles.php). The component's install script deletes them on update.
  - [ObsoleteFilesListTest](tests/unit/Package/ObsoleteFilesListTest.php) refuses a path the package still ships, and anything in the photo cache.
- **PHP: develop on 8.5, ship for 8.4.** Composer's platform pin and CI use 8.5. The package floor (`MIN_PHP_VERSION`, `script.php`, `<php minimum>`, the update feed) is 8.4, so don't use 8.5-only syntax or functions such as the pipe operator (`|>`), `clone()` with properties, or `array_first()` / `array_last()`.
- **Always invoke the Joomla skill (`/joomla`) before writing or modifying extension code.** The skill contains Joomla 5/6/7 patterns, the J6 migration checklist, form-field references, plugin constructor signatures, and coding-standards rules (including `@since` on every class/property/method). Phases H.1–H.3 were coded without it and required a standards audit (H.5) to fix `getQuery(true)`, legacy plugin constructors, and missing `@since` tags. Don't repeat that — load the skill at the start of every session that touches PHP. Additionally, [cwm-build-tools](../cwm-build-tools) enforces project-level coding standards via `php-cs-fixer` — always run `composer lint` before committing and respect the rules in [.php-cs-fixer.dist.php](.php-cs-fixer.dist.php).
- **Joomla 6 native, no compat plugin.** All code must run natively on Joomla 6 WITHOUT the "Behaviour - Backward Compatibility 6" plugin. Key rules: `$db->createQuery()` (not `getQuery(true)`), `$this->getCurrentUser()` (not `Factory::getUser()`), `$this->getDatabase()` (not `getDbo()` / `$this->_db`), `\Joomla\Input\Input` (not `\Joomla\CMS\Input`), direct property access on `getItem()` results (not `CMSObject->get()`), `WebAssetManager::addInlineScript()` (not `addScriptDeclaration()`), single-arg `CMSPlugin::__construct($config)` (not legacy 2-arg with dispatcher).
- **Build filesets: excludes are source-relative.** `composer build` runs `cwm-package`, which builds `com_cwmconnect.zip` from the `build:` block and bundles it with seven sub-extension zips per the `package:` block. `excludes` / `excludePaths` match the path **relative to each `sources[].from` root**, not the path inside the zip — so the member-photo rules are `photos/*.jpg`, not `media/com_cwmconnect/photos/*.jpg`. Getting this wrong silently shipped 5183 live member photos (53 MB of PII) into the first real build. Always `unzip -l build/dist/com_cwmconnect-*.zip` after changing a fileset.
- **Joomla installs only what the manifests list.** The zip can carry a file the installer never copies, and the symlinked dev installs hide it. The first real install found `joomla.asset.json`, `vendor/`, `photos/` and the site `forms/` and `layouts/` missing, which 500s every page that loads a cwmconnect asset, and the privacy plugin installed with no element because its manifest had no `plugin="cwmconnect"`. [tests/unit/Package/ManifestFilesTest.php](tests/unit/Package/ManifestFilesTest.php) now holds every manifest in the package against the tracked tree; still run the install check above before a release.
- **The `composer link` symlinks aren't packaged.** The untracked `admin/script.php` and `admin/cwmconnect.xml` dev links point above the `admin/` source root. Since cwm-build-tools 1.49.1, PackageBuilder skips every symlink and prints `SKIP symlink:` for each. Before that, it named them after their targets, cut at the root's length, so they shipped as the corrupt entries `admin/.php` and `admin/nect.xml`, which two `excludePaths` globs hid. Both files ship from the repository root, as the build's `manifest` and `scriptFile`.
- **The mPDF lock is committed.** The build and CI install lib_mpdf with `composer install --working-dir=libraries/mpdf`, which takes exactly what `libraries/mpdf/composer.lock` names, so every build ships the same mPDF. While the lock was gitignored, each build took the newest release: 2.0.0 shipped mPDF 8.3.1 and 2.0.1 shipped 8.3.2. To move to a newer mPDF, run `composer update --working-dir=libraries/mpdf`, then `composer test` (the PDF render tests use it), and commit the lock.
- **ARS IDs.** [cwm-build.config.json](cwm-build.config.json) publishes to category 2 (Connect) and update stream 3. That stream once served the Joomla 3 `com_churchdirectory` component; in ARS its element must be `pkg_cwmconnect` and its type package, or installed sites never match its updates. The package manifest's update server URL carries the same stream id, which `tests/unit/Package/UpdateServerTest.php` holds to the config. `composer ars-list -- streams` shows what ARS has.
- **Versions and release notes.** 2.0.0 is the first release of the rewrite; the Joomla 3 line ended at 1.8.3. `composer release -- <version>` bumps every manifest. Write the version's notes in `build/release-notes-<version>.md` (`release.notesFile`) and its entry in [build/cwmconnect-changelog.xml](build/cwmconnect-changelog.xml) before releasing. GitHub's generated list of merged pull requests since the last stable tag is added under the notes, on GitHub and on the ARS download page.
- **Cached photos are never named by Planning Center id.** `media/com_cwmconnect/photos` sits in the web root. Apache and IIS honour its `.htaccess` and `web.config`; nginx ignores both. [PhotoFileNames](admin/src/Service/Pc/PhotoFileNames.php) names each file by a keyed hash of the id, pages reach photos only through the gated `photo.serve` proxy, and the update renames older caches (`LegacyPhotoNames`).
- **Profile URLs carry only the member's id.** A member's alias holds their name and Planning Center id. With the SEF plugin's Strict Routing on, Joomla redirects a guest's `?view=profile&id=N` to its SEF form before the component's login wall runs, so the [site Router](site/src/Service/Router.php) never puts the alias in a segment. Older links that end in the alias still resolve. [RouterTest](tests/unit/Site/Service/RouterTest.php) and `build/e2e/profile_urls_e2e.py` hold it there; keep names out of any view the router registers later.
- **A new install limits the directory to church members; an update never changes access.** On `install` only, `script.php` creates the "Church Members" group (filled by pairing), the "Directory Guests" group (for the access code), and the "Church Directory" view level that both hold with the Super Users. It points the Options at them, gives Church Members the map permission, and gives the hidden menu items that level. Groups and the level are reused when they exist, and an Option already set is left alone. Updates skip all of this, because switching an existing site's view level would lock out every member not yet paired. `build/e2e/fresh_access_e2e.py` checks it on a fresh site.
- **`<namespace>` is mandatory.** Joomla 5/6's MVCFactory class-name resolver only finds your unprefixed `MemberController` / `MemberModel` / `MemberTable` if the component manifest declares `<namespace path="src">CWM\Component\Cwmconnect</namespace>` and `services/provider.php` registers an `MVCFactory` provider. Both land in phase 2/3 — without them the legacy `Cwm`-prefix workaround would creep back in.
