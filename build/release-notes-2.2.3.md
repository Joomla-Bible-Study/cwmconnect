CWM Connect 2.2.3 fixes how the member photo folder is protected on IIS (Windows) servers. Sites on Apache or nginx see no change. Nothing needs an administrator to act.

**Requirements:** Joomla 6 and PHP 8.4 or later, as for 2.2.2.

## Fixes

- **Member photos are blocked properly on IIS.** The photo folder's `web.config` used a setting IIS doesn't recognise there, so it didn't block the folder as intended (at best IIS answered with a configuration error). It now uses IIS's built-in Request Filtering, which refuses every file in the folder with "not found", and turns off folder listings.
  - Photos still show on member pages and in the printed directory, which read them through the site rather than by direct address.
  - On an IIS site you can check it: opening any file under `/media/com_cwmconnect/photos/` directly should give "not found".
