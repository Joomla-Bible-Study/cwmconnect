# Live tests

These scripts check the installed package on a real Joomla site the way members, leaders and administrators use it. They drive the site over HTTP, read its database, read mail in its Mailpit and run PHP inside its container. The unit tests under `tests/unit/` can't see any of that.

## Test sites only

The scripts create and delete users, members, settings and schema rows. Each one refuses a site that isn't a DDEV test site made with `cwm-site-create --role test`, which records `builder.<site-id>.role = test` in `build.properties`. Never point them at a site holding real members' data.

## Running them

Make the test sites first, as "Test-installing the built package" in `CLAUDE.md` describes. Then, from the repository root:

```bash
build/e2e/build_install.sh cwmconnect-j6                 # build the package, install it on the site
build/e2e/regress.sh cwmconnect-j6                       # the regression set, then the install checks
python3 build/e2e/visibility_e2e.py cwmconnect-j6        # one script
```

- Each script prints a PASS or FAIL line per check and ends with `N passed, M failed`.
- They read each site's URL, folder and administrator login from `build.properties`: `builder.<site-id>.url`, `.path`, `.admin_user` and `.admin_pass`.
- They test what is installed on the site, not the working tree. Run `build_install.sh` after changing the code.
- They need the sites running. Start a stopped site with `ddev start cwmconnect-j6`. When you're done, stop the sites you used with `ddev stop cwmconnect-j6`, which keeps its database. Don't leave them running while you wait on CI or a review.
- Some take options, listed in the usage line at the top of each script. For example, `pdf_download_e2e.py --install` installs the built package itself, `privacy_e2e.py --finder` adds the Smart Search checks, and `photo_thumb_e2e.py --exif-on` runs on a site that has exif.

## A made-up directory to look at

`seed_directory.py <site-id>` fills a test site with an invented church directory and leaves it there: 28 households of one to five people, children included, and 16 people in no household, with drawn placeholder portraits and family pictures. Some households have a family photo, some only their adults' photos, some none, so the directory PDF and the household cards can be judged on real-looking data. Their aliases start with `seed-dir-`. Running it again replaces them; `--remove` takes them away. The regression set passes with them in place.

## The scripts

`regress.sh` runs these:

| Script | Checks that |
|---|---|
| `visibility_e2e.py` | members choose what the general membership sees, and leaders still see everything |
| `portal_e2e.py` | a My Profile save goes through the form's filters and rules |
| `privacy_e2e.py` | a privacy removal erases a member's personal details everywhere they are kept |
| `smart_search_e2e.py` | Smart Search follows every way a member is written |
| `pdf_download_e2e.py` | the administrator's directory PDFs are never stored where anyone could download them |
| `member_access_e2e.py` | hand-entered members get the member view level: on update, when added, and when Options change |
| `deleted_account_e2e.py` | a deleted Joomla account lets go of its member |
| `requests_e2e.py` | requests to hide an entry or link an account wait for an administrator |
| `access_code_e2e.py` | five wrong access codes lock an account in any session and another account isn't locked, twenty from one address lock that address, wrong codes and lockouts reach the action log without the code, Options refuses a code under eight characters, and a short code already stored can't be redeemed |
| `privacy_export_e2e.py` | a privacy export finds an entry by email only when the address can't mean anyone else's, and the privacy request form points members to My Profile |
| `invitations_e2e.py` | invitations go only to members with an address of their own, and their link makes or links an account once, checked again at every step |
| `enquiry_e2e.py` | the enquiry form on a member's profile emails the member, with replies going to the enquirer, and sends the enquirer the copy they ask for; through the site, a signed-in member's typed address is ignored (the copy goes to their account address, nothing to a stranger), banned entries block, five enquiries an hour at most, and a vCard gains no property from a line break in an address |
| `tables_e2e.py` | every admin table checks a record, and the schema check runs, without a PHP warning or notice |
| `directory_groups_e2e.py` | the directory lists each household under its own heading, households in name order and their members by name, then everyone in no household, in the grid and the table |
| `household_page_e2e.py` | a household's page lists its head first, then the other adults, then the children, oldest first; other members see only the adults and a count, without an address any member hid; leadership sees everyone; a household with no adult others may see is not found |
| `directory_cards_e2e.py` | with nothing searched, the directory grid shows a card per household (opening its page by number, naming its adults head first, never a child or a hidden adult to others, no photo when a member hid theirs), then a card per person in no household; a search lists people again |
| `map_e2e.py` | the member map opens only with its permission, shows one pin per address, leaves out hidden addresses and hidden members except for leadership, ignores a directory search, hands its script pin photo and profile addresses unescaped, and serves Leaflet's files |
| `geocode_accuracy_e2e.py` | with a stand-in geocoder (no real provider is called): the ZIP code reaches the geocoder, a street gets a street pin and a PO box a rough town pin, neighbours at the same address and household members with no address get the pin, a pin set by hand stays; an admin save keeps an unchanged address's pin without a lookup, keeps typed coordinates as set by hand, and drops the pin when the address changes; a Planning Center sync drops the pin and the failed lookup only when the address changes |
| `map_locations_e2e.py` | the Map Locations page (view=geostatus): one member per status shows under that status only, the default view shows the three that need attention, the site-wide totals match the database, a lookup message is escaped, Remove pin and Look up again work (Look up again refuses more than ten), the re-check run (stand-in geocoder) looks up only old pins of unknown source, and the dashboard lists pins to re-check |
| `row_access_e2e.py` | a member whose own access level a viewer lacks is left out of the members list, search, households page, household and profile pages, map, KML feed and PDF, still shown to Super Users; a search with quotes or wildcards still works |
| `admin_permissions_e2e.py` | a backend user who may only manage the component can't revoke a feed or run the geocoder (the geocoder answers 403 as JSON) and sees no geocode button, "Edit state" lets them revoke, "Edit" lets them geocode and shows the button, and a Super User does both |
| `member_pdf_cover_e2e.py` | the members' directory PDF shows the cover image as the media field stores it, builds without one that climbs out of `images/`, isn't an image or is a web address, and never fetches an address named in the welcome text in any form (absolute, protocol-relative, root-relative, relative, CSS url() and @import, a base tag), while its images from `images/` still show |
| `pdf_index_e2e.py` | on the seeded directory, at eight, four and two families a page with the contents page on, everyone is in the index of names, each index number is the footer number of the page the family is on, the contents page numbers the index as its footer does, and the back cover closes the book without a footer; A4 pages; phone numbers in the chosen format; a booklet padded to a multiple of four with Notes pages before its back cover; and the same booklet on landscape sheets, two pages a side in fold order |
| `pdf_cache_e2e.py` | a member's "Preparing" page builds the members copy of the PDF once and serves it after, a guest never reaches it and a request without the form token is refused; the members copy leaves children out and the staff copy has them; a changed row makes the copy stale and its old file is deleted; the administrator's "Build now" makes both copies and members are served them; an admin save deletes every copy; the files sit in the site's tmp folder under random names, never in media/ |
| `pc_sharing_e2e.py` | with "Follow Church Center sharing", the sync's sharing pass sets members' choices from what they share in Church Center (name only without a listing), keeps their own aside and gives it back when the church stops, a second pass keeps what was kept aside; another member sees only what is shared, in profiles and the email search; My Profile shows the choice as managed and ignores a posted change; hand-added members and those Planning Center didn't send keep their own |
| `dashboard_e2e.py` | the dashboard's figures match the database, a waiting directory request shows under "Needs attention" and goes once dealt with, the Setup card links the pages moved off the menu, the footer gives the version and licence, the admin menu holds the seven everyday pages in order, and the Info page is gone |
| `admin_ownership_e2e.py` | a user with "Edit own" but not "Edit" cannot edit another user's household, directory header, KML or position by posting their own id as the owner, and keeps ownership of their own; Reconcile delete needs "Delete" and merge needs "Delete" and "Edit"; a feed token for another user needs "Configure" |
| `admin_list_filters_e2e.py` | every admin list's search finds a name with an apostrophe, a percent sign or an underscore as typed (a percent or underscore matches only itself), the "author:" and "zip:" prefixes work, and the language and section filters answer 200 and keep or drop rows by value |
| `admin_list_paging_e2e.py` | every admin list moves to the page clicked: a page link posts the list form with a new start row, and the list starts at that row (Households, KML and Directory Header used to go back to page one) |
| `feed_access_e2e.py` | a live map feed and the KML download need the map permission (feed tokens, the session KML, the feed forms and tasks), a feed stops when its owner is blocked and is revoked when an administrator blocks the account, the KML never carries the free-text children column, and feed replies are never cached |
| `profile_urls_e2e.py` | a profile URL never names its member: with Strict Routing on, a guest who asks for a profile by number is redirected to an address with only the number, then to the login page, and an older link that ends in the member's name still opens the profile |
| `dispatcher_wall_e2e.py` | the login wall's public views (access-code form, invitation, KML feed) open for a guest only when no `controller` parameter comes with them, and a Smart Search result's `highlight` link is base64 of a JSON list, which Joomla's highlight plugin reads |
| `pc_fields_e2e.py` | the Planning Center field picker lists the fields that hold member data, picks the Joomla field with the same name, makes text, text area and yes/no fields and maps them, and refuses a bad choice whole; Planning Center is faked by a file the site serves to itself |
| `pc_options_e2e.py` | the Options page never prints the Planning Center token or the geocoding key, keeps a stored one when the field is saved empty, replaces it when a new one is typed, and removes it through the "remove" box; nothing is sent to Planning Center |
| `profile_fields_e2e.py` | a profile shows the member's custom fields to viewers their access level reaches; a member's "Other details" choice hides them from the membership but not from leadership |
| `reports_export_e2e.py` | the administrator's CSV and KML exports carry member columns only (no Planning Center token, access code or geocoder key), write a name starting with = as text, parse as XML with a CDATA end marker in an address, sort only on known columns, and honour "Include hidden" (and log it) only for a user who may see the full directory |
| `photo_access_e2e.py` | a household photo goes to other members only while an adult in it is listed in the directory (its own members and leadership always see it), a member row's own access level holds its photo back from viewers without that level, a feed token's owner needs the map permission, and every streamed photo carries `nosniff` |

The others:

| Script | Checks that | Before running it |
|---|---|---|
| `e2e_pairing.py` | an account is paired to its member only with proof of the email: registration, activation, profile edits, password reset, admin saves and privacy requests | |
| `member_group_e2e.py` | every way of pairing grants the member group, and every way of ending one takes it away | |
| `custom_fields_e2e.py` | the sync writes mapped custom fields with no one signed in, as a scheduled sync runs | |
| `fresh_access_e2e.py` | a fresh install creates the Church Members and Directory Guests groups and the Church Directory level, points Options at them, and keeps registered non-members out | Run it on a site freshly made with `cwm-site-create --package`: an updated site keeps its own access settings. |
| `lock_e2e.py` | the admin member form keeps a synced member's Planning Center fields | |
| `probe_member_save.py` | every admin member and household save, and My Profile, saves as a browser sends it | |
| `photo_thumb_e2e.py` | member photos work on a host without ext-exif | Disable the exif functions in a `.ddev/php` ini and `ddev restart`, or pass `--exif-on`. |
| `pdf_buffer_e2e.py` | a directory PDF that fails part-way leaves nothing of itself in the reply | Disable `imagecreatetruecolor()` in a `.ddev/php` ini and `ddev restart`. |
| `tz_roundtrip.py` | birthdays and anniversaries survive every save on a site that isn't on UTC | Set the site's time zone, for example to America/Chicago. |
| `feed_update_e2e.py` | a site takes the published release through Joomla's own updater: the update server offers it, the download matches the feed's checksum, every part of the package updates, and nothing newer is offered afterwards | Publish a release first, and run it on a site still running an older version. It changes the site, after a database snapshot whose restore command it prints. |

## Things to know

- **Shared helpers.** Most scripts run the top of `smart_search_e2e.py`, which runs the top of `e2e_pairing.py`. A change there reaches every script.
- **Schema rollbacks.** `member_access_e2e.py` and `deleted_account_e2e.py` set the component's schema version back and reinstall the package, so an update file runs again. First they drop the columns that later update files add (`for column in (...)`).
  - When an update file adds a column, add it to that tuple in both scripts.
  - Otherwise the reinstall fails on a duplicate column and leaves the site's schema behind. `build_install.sh` won't repair that; restore a database export instead.
- **Leftovers.** Most scripts remove their test users and members when they end, even after a failure, but a script stopped part-way can leave rows behind.
  - Before a long run, export the database to somewhere outside the site's folder, because that folder is the web root: `ddev export-db --file=$HOME/<site-id>-before.sql.gz`.
  - `ddev import-db --file=$HOME/<site-id>-before.sql.gz` puts the site back.
- **Files that never reach the container.** A check failing with "Could not open input file", or on a photo that isn't there, usually means DDEV's file sync stopped. Look at `ddev mutagen status`. Docker Desktop can lose its access to an external drive: macOS → Privacy & Security → Files & Folders → Docker → Removable Volumes.
