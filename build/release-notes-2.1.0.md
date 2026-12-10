CWM Connect 2.1.0 adds a map of where members live, keeps members' names out of profile addresses, and limits a new site's directory to church members. It runs on Joomla 6 only.

**Requirements:** Joomla 6 and PHP 8.4 or later.
- Joomla 5 sites can't install 2.1.0 and aren't offered it as an update. They stay on 2.0.1, the last release for Joomla 5.
- The installer checks the Joomla version before anything installs, and refuses Joomla 5 with a message saying why.

## Security

- **Profile addresses no longer contain members' names.**
  - Until now, a member's profile address ended in their name and Planning Center id.
  - On sites with Joomla's Strict Routing switched on (in the System - SEF plugin), a visitor who wasn't logged in could ask for a profile by number. Joomla redirected them to that address before the directory asked them to log in.
  - Counting through the numbers revealed every member's name, children's included.
  - Addresses now carry only the number. Older links that end in a name still open the right profile.

## New

- **A member map.** A Map layout on the directory shows where members live: one pin per address, listing everyone there, with nearby pins grouped together.
  - It follows the directory's privacy rules. An address a household hides gets no pin, and leadership with "See all member details" sees what it sees in the directory.
  - Only groups given the new "View the member map" permission can open it. Grant it in Options → Permissions.
  - The map has its own "Member Map" menu item type, and the directory shows a Map button to anyone allowed to see it.
  - Pins need members' addresses to be geocoded.
- **A new site's directory is limited to church members.** A fresh install creates:
  - a **Church Members** group, filled as accounts are linked to members;
  - a **Directory Guests** group, for the shared access code;
  - a **Church Directory** view level for both groups.

  It points the component's Options at them, and lets Church Members open the map. Updates change nothing: existing sites keep Registered as the member level, and Options explains how to switch.

## For administrators

- **Joomla 5 is no longer supported.** Joomla 5 sites stay on 2.0.1.
