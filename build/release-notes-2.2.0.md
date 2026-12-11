CWM Connect 2.2.0 organizes the directory by household, adds a page for each household, and shows members' custom fields on their profiles. It also fixes front-end photos that didn't load, and stops the sync from listing adults who aren't members.

**Requirements:** Joomla 6 and PHP 8.4 or later, as for 2.1.0.

## New

- **The directory shows households first.** With nothing searched, the directory's grid shows a card for each household, then the people in no household.
  - **Each household card** shows the family photo, the household's name, and its adults with the head of the household first. It opens the household's page.
  - **Paging counts cards,** so a household is never split across two pages.
  - **Searching, the filters, the table, the PDF, the map and the KML feed** still list people one by one.
- **A page for each household.** It shows the household's shared address and phone, then everyone in it, each as they allow.
  - The head of the household comes first (Planning Center's primary contact), then the other adults, then the children.
  - Children show only to their own household and to leadership.
  - The update adds a column for the head of household, which the next sync fills.
- **Family photos are shown whole.** They were cropped to a tall portrait like a headshot, which cut off the people at the edges of most family photos. Photos already cached are redone the first time they're shown.
- **Adults' photos stand in for a missing family photo.** A household card with no family photo shows up to four of its adults' own photos. This also happens when the family photo is held back because a member hid their own photo.
  - A child's photo, or one an adult hid, is never shown.
- **Members' custom fields on their profiles.** Each field's access level decides who sees it.
  - Members can hide all of theirs at once with a new "Other details" choice on My Profile.
- **Pick Planning Center fields to map.** The field-mapping screen lists the Planning Center fields that hold member data. It picks or creates the matching Joomla field (text, text area or yes/no) and maps the two.

## Fixes

- **The sync no longer brings in adults who aren't members.** It used to bring in a member's whole Planning Center household, so non-member adults were listed in the directory. It now brings in only the members' children.
  - The next sync after updating removes the non-member adults it brought in before.
- **Front-end photos load.** Photo addresses on directory cards, the households page and the map's pop-ups were escaped twice, so the photo never arrived.
- **Members of an unpublished household count as having none,** instead of linking to a household page that doesn't open.
- **Small photos aren't enlarged** in the sizes the web pages use. The browser scales the one copy instead. The printed directory is unchanged.
