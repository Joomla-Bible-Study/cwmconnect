CWM Connect 2.2.2 makes the enquiry form's limit hold for each account, and removes two unused page parts. Nothing needs an administrator to act.

**Requirements:** Joomla 6 and PHP 8.4 or later, as for 2.2.1.

## Fixes

- **The enquiry form's limit holds for the account.** A member may still send five enquiries an hour from profiles, but the count is now kept by the site instead of in the browser session, so signing in again or using a second browser no longer starts it over. Enquiries sent at the same moment can't get past it either.
  - The update adds a small table for the count. Rows older than a day are removed as new ones are added.

## Changes

- **Two unused layouts are removed:** `pageheader` and `sectioncard`. No page ever showed them, so nothing changes on the site; the update deletes them. The five layouts the directory uses (member card, household card, household photo, photo and the "nothing found" message) are unchanged, and template overrides of them keep working.
