CWM Connect 2.0.0 is the first release of the rewrite of Church Directory for Joomla 5 and 6. It gives a church a members-only photo directory that can stay up to date from Planning Center People.

**Requirements:** Joomla 5 or 6 (tested on 5.4 and 6.2) and PHP 8.4 or later. It runs on Joomla 6 without the Backward Compatibility plugin.

## The directory

- **Members only.** A directory of members and households, with profiles, search and in-page photo viewing. Guests are turned away, and so are signed-in users who aren't members. A shared access code lets members unlock the directory themselves.
- **Visibility.** Members choose what the rest of the membership sees, and leaders see everything, by permission. Children are shown only to their own household, and are kept out of search, birthdays and other households' PDFs.
- **Contact.** Each profile has an enquiry form and a vCard download.
- **Directory PDFs.** They're laid out by family, with an optional cover, a welcome letter and Staff, Officers and Church Board sections. Members can download one, and staff can print a copy that includes hidden members.
- **Map feeds.** Live feeds for Google Earth and Google Maps. Each member manages their own, and each opens through a signed link.
- **Also included:** a birthday and anniversary module, and Smart Search results that respect who may see each member.

## Members' own entries

- **My Profile.** Members link their account to their directory entry and edit their own details. Fields that come from Planning Center are read-only there.
- **Invitations.** Administrators can invite members to create an account linked to their entry.
- **Requests.** Anyone can ask for an entry to be hidden or linked to their account. An administrator reviews each request, and a group you choose is told about it.

## Planning Center People

- **One-way sync** of people, households, photos, social profiles and the custom fields you map. It runs from the Control Panel or as a scheduled task.
- **Removals stick.** People removed for privacy stay removed when the sync runs again.

## For administrators

- **Printed directory** for staff, with footers marking member and staff copies.
- **Geocoding** of addresses through Nominatim or Google, with a Geo Status page.
- **Action logs** for directory changes.

## Privacy

- **Joomla's privacy tools** export and remove a member's directory data.
- **Private photos.** Member photos are served only through a gated proxy. Their cached files have names that can't be guessed, so they stay private even on servers that ignore `.htaccess`, such as nginx.
