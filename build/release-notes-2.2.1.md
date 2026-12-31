CWM Connect 2.2.1 is a security release. It fixes the problems a full security review of the extension found, and adds a page-size choice and a tidier tool row to the directory. **Read "Before you update" first:** two changes need an administrator to act.

**Requirements:** Joomla 6 and PHP 8.4 or later, as for 2.2.0.

## Before you update

- **Grant the map permission to keep live map feeds.** Live map feeds and KML downloads now need the "View the member map" permission, as the map does. Give it (Options → Permissions) to every group whose members use feeds, or their feeds stop working. A new install gives it to Church Members.
- **Access codes need at least 8 letters or digits.** A shorter code already stored stops working, and Options says why. Set a longer one.
- **Change your secrets if you exported a CSV report.** Before this release the admin CSV export carried the component's settings, including the Planning Center token, the access code and the geocoder key. If a CSV report was ever downloaded, create a new Planning Center token and geocoder key, and set a new access code.

## Security

- **Admin exports no longer carry settings or run formulas.** The CSV export lists only member columns, and a cell that starts like a spreadsheet formula is made plain text. "Include hidden" works only for users who may see the whole directory, and is logged.
- **Synced custom fields are cleaned for their field type.** A Planning Center paragraph could put a script on a member's profile, and a link field could hold a `javascript:` link. The next sync rewrites values that don't pass.
- **My Profile and feed actions need the form's security token,** so another site can't make them for a signed-in member.
- **Live map feeds stop for blocked accounts.** Blocking an account revokes its feeds.
- **Each member's access level is honoured** everywhere the site lists members: the directory, search, households, profiles, the PDF, the map and the KML.
- **The login wall holds for every address,** including ones that name a controller.
- **Wrong access codes are limited** to 5 per account and 20 per address in 15 minutes, and are logged without the code.
- **The Planning Center token goes only to Planning Center.** Its address can no longer be changed in Options, and the token and geocoder key are no longer shown back in Options once saved.
- **Member photos are downloaded only from Planning Center and only when they are images.** A household photo is shown only while someone in the household is listed.
- **The enquiry form's copy goes only to the sender's own account,** so it can't be used to send mail to other addresses. Banned-word and banned-address lists now work.
- **Administrators' permissions are checked properly.** Revoking a feed needs Edit State, running the geocoder needs Edit, editing your own records checks the stored owner, reconciling needs Delete, and creating a feed for someone else needs Configure.
- **Smaller fixes:** the photo caption in the lightbox is shown as text; vCard downloads and mail templates escape their values; the member PDF fetches nothing from the web; two upstream scripts no longer ship in lib_mpdf.

## Other changes you may notice

- **The member PDF's welcome text loses inline styles,** and its images must be under `images/`. This stops the PDF fetching anything from the web.
- **Member photos are served only from `images/` and the photo cache.** A photo path stored anywhere else in the site is no longer shown.
- **Enquiries need a signed-in sender** and are limited to five an hour.
- **The KML feed no longer carries the free-text children column.**

## New

- **Choose how many people the directory shows on a page:** 12, 24, 48, 96 or all. Options sets the starting size, 24 by default.
- **One search bar and one tool row in the directory.** The live map feed moves into a More menu.

## Fixes

- **The Geostatus screen's geocode button appears again,** for users with Edit. It opens a panel above the list.
- **My Profile's name fields say what they hold:** Full name, Last name and Family name. The live map feeds card spans the page.
- **Map pop-ups show each name once.** They repeated the surname.
