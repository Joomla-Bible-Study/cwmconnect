CWM Connect 2.0.1 fixes the enquiry form on member profiles, and corrects which Joomla versions it supports.

**Requirements:** Joomla 5.4 or later, or Joomla 6, and PHP 8.4 or later. 2.0.0 said it ran on all of Joomla 5, but saving members and households needs 5.4. The installer now checks before anything installs, and refuses an older Joomla with a message saying why.

## Fixes

- **The enquiry form on a member's profile sends its email.** In 2.0.0, every enquiry failed with an invalid-address error, so neither the member nor the enquirer received anything. The form stays off unless the component's Options switch it on.
- **The install and update messages name the version being installed.** In 2.0.0 they always said 2.0.0.

## For administrators

- **Updates remove files the package no longer uses.** Joomla's updater copies a release's files over the old ones, but leaves behind any file the release no longer includes. From this version, the update deletes those.
- **Fewer calls that Joomla 7 will remove.** The session, mailer and core-table calls Joomla 7 drops have been replaced. Nothing changes in how the directory works.
