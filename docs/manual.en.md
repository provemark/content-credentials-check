# Administrator's manual

For whoever manages ResourceSpace at an archive, museum or other institution,
and for whoever reviews the photos there. You do not need to know how Content
Credentials work technically. That is in the [README](../README.md).

Names of buttons and verdicts are in bold, as they are on the screen. The screen
calls a photo or other file a *resource*.

**In this manual**

1. [What the plugin does](#1-what-the-plugin-does)
2. [Installing](#2-installing)
3. [The first day](#3-the-first-day)
4. [What the verdict means](#4-what-the-verdict-means)
5. [Reviewing photos](#5-reviewing-photos)
6. [Downloads](#6-downloads)
7. [The report for the privacy officer](#7-the-report-for-the-privacy-officer)
8. [What the plugin cannot do](#8-what-the-plugin-cannot-do)
9. [When something does not work](#9-when-something-does-not-work)

## 1. What the plugin does

The plugin looks at two things in every file.

- **Has the file changed since it was signed?** More and more cameras and
  programs put a digital signature in a photo, called Content Credentials. The
  plugin checks that signature.
- **Does it hold personal data?** A photo can hold data that you do not see, such
  as the place where it was taken, the camera's serial number or a name. The
  plugin says which kinds of data are in it, and where.

The plugin never changes an original, and sends nothing anywhere.

## 2. Installing

This is for whoever manages the server. The requirements and steps are in the
[README](../README.md#requirements). Then check two things:

1. Go to **Admin** → **System** → **Plugins**, find *Content Credentials check* and
   click **Options**. This is the setup page. At the top it should say: **The plugin
   is operational.**
2. Look under **Existing resources**. Photos that were there already are checked in
   the background by a regular task of ResourceSpace, the cron job. The number
   should go down. New photos are checked at once, on upload.

## 3. The first day

Do this on the setup page, in this order.

### Choose a profile

The profile decides which data gets attention first.

| Profile | For whom |
|---|---|
| **General** | Most archives and museums. |
| **Source protection** | When the maker of a photo can be in danger, as in journalism or human rights work. Data that leads to the maker then gets a higher level. |

You can change it later; nothing has to be checked again.

### Add trust lists

Anyone can make a certificate with any name on it. A trust list says which
issuers of certificates you accept. The organisation behind Content Credentials,
the C2PA, publishes two.

1. Open
   [the directory `trust-list`](https://github.com/c2pa-org/conformance-public/tree/main/trust-list)
   and download `C2PA-TRUST-LIST.json` and `C2PA-TSA-TRUST-LIST.json`.
2. Under **Trust lists**, add the first file with the use **For signers**, and the
   second with **For time-stamps**.
3. Photos with Content Credentials are then checked again by themselves.

Add both. Without the second, many good photos get the verdict "certificate
expired". After 90 days the page reminds you that there may be a new version. Then
add the new one first, and remove the old one after that.

### Give colleagues access

Only administrators now see which personal data was found. You give others access
per user group: **Admin** → **System** → **User groups**, open the group, launch the
permissions manager, and look for the heading **Content Credentials and personal
data**.

| Who | Which box |
|---|---|
| The privacy officer: reading only | Can read the reports on personal data |
| Whoever knows the photos and reviews them | Can also review resources and see the values |

They find the report in the menu under their own name.

## 4. What the verdict means

The verdict is on the page of each photo, under **Content Credentials**. Everyone
who can see the photo in ResourceSpace sees it. It is a full sentence there; the
report has the short word from this table.

| Verdict | What it means | What you do |
|---|---|---|
| **Verified**, on a trust list | Not changed since it was signed, and a recognised issuer vouches for the signer. | Nothing. |
| **Intact** | Not changed since it was signed. Who signed it is not confirmed. | Nothing. Nothing is wrong. |
| **Certificate expired** | Not changed since it was signed, but the certificate has expired since. This is common. | Usually nothing. Add the list for time-stamps if you have not yet. |
| **Do not verify** | The file or the signature was changed or damaged. That can be on purpose, but also an ordinary edit in a program that does not update the signature. | Ask where the file came from, and whether there is an earlier version. |
| **None** | There is no signature in it. This is so for most photos. | Nothing. |
| **Format not checked** | The plugin cannot check this kind of file. | Nothing. |
| **Could not be checked** | The file could not be read. | Open the file yourself; it may be damaged. |

Some files consist of several parts, such as a phone photo with extra image data.
If an optional part was removed after signing, the first three verdicts are still
possible. The page of the photo then says that the file as a whole is not as it was
signed, but that each part in it is. The report does not say so.

**No verdict says whether a photo shows the truth.** A real, signed photo can be
staged, or made by a computer.

## 5. Reviewing photos

Under the verdict, at **Personal data**, is what was found, with a level: **High**,
**Medium** or **Low**. The level says what to look at first. It is not a legal
assessment: whether something may be public is for you to decide.

### One photo

1. Read which data was found, and the advice with it.
2. Click **Show the values** to see exactly what is there, such as the place or the
   name. That page is not kept anywhere.
3. May the file be used as it is? Click **Mark as reviewed**. Your name and the time
   are kept.

May it not? Then do not mark it. What happens on a download is in
[chapter 6](#6-downloads).

A mark no longer counts when the file changes or something new is found in it.
With **Take the mark away** you undo a mistake.

### Many photos

1. Open the **Content Credentials report**, from the setup page or the menu under your
   name. For one collection, open the report from that collection's actions.
2. Choose **Review together**. Photos with the same kinds of data are together, at
   most 100 per page.
3. Look at each photo and tick what is fine. Nothing is ticked beforehand.
4. Click **Mark the ticked resources as reviewed**. With **Take these marks away** you can
   undo that right after.

Begin with level **High**. One collection at a time works best.

### Searching

Type in ResourceSpace's search box:

| Search | Finds |
|---|---|
| `!c2pahigh`, `!c2pamedium`, `!c2palow` | photos with this level |
| `!c2pakind:location` | photos with a GPS location |
| `!c2painvalid` | photos whose Content Credentials do not verify |
| `!c2paexpired` | photos with an expired certificate |

## 6. Downloads

The plugin does nothing to downloads until you set it to. The setting **Downloads of
files with personal data of level High that have not been reviewed** applies to users
and to share links. Administrators always get the original. A photo that has been
reviewed is downloaded as it is.

| Choice | What a user gets | Suits |
|---|---|---|
| **Off** | The original. | The first weeks, while you look at what was found. |
| **Warn** | The original, with a warning above it. | Your own staff, who can judge for themselves. |
| **Block** | Nothing, until someone has reviewed the photo. | Sensitive collections, when someone has the time to review. |
| **Clean** | A copy without these data and without Content Credentials. | A collection that many outsiders use. |
| **Clean and sign** | Such a copy, signed with your own organisation's certificate. | Organisations with a certificate of their own. The server administrator sets this up. |

Note:

- **Wait with block or clean until the existing photos have been checked.** A photo
  that has not been checked is treated as one that may hold something.
- **Clean works for JPEG, PNG, WebP and TIFF of one page.** Other files are blocked.
- **What can be seen in the photo itself stays**: a face, a number plate, a name on a
  sign.

Two other settings:

- **Download files with Content Credentials unchanged.** Turn this on if you want to
  keep Content Credentials: otherwise ResourceSpace can break them on download.
  Under **Downloads and Content Credentials** you can read whether it does so with
  your settings. The personal data in those files then stays in them too.
- **Link to the original.** Only with clean and sign. The copy then refers to the
  original. Everyone can still read the names of earlier signers.

## 7. The report for the privacy officer

The setup page and the report link to the **Report for the privacy officer**. You can
print it or save it as PDF, for the whole library or for one collection. It shows:

- how many photos have been checked;
- how many photos hold each kind of personal data;
- how many have been reviewed, and by whom;
- what a download would give today.

It holds numbers and kinds, never an address or any other value from a photo. The
names of the reviewers are in it. Keep that in mind when you share the report.

The plugin also keeps personal data of its own: the name of the signer, and who
reviewed what. The [README](../README.md#privacy) says exactly what, and who can see
it. You can use that for your record of processing activities.

## 8. What the plugin cannot do

- **Say whether a photo is real.** The plugin only sees whether the file has changed
  since it was signed.
- **Find everything.** The plugin looks in fixed places. "No personal data was found"
  is no guarantee. It does not see faces or text in the picture.
- **Close every way to a file.** Whoever knows a file's direct address on the server
  can sometimes open it outside ResourceSpace. Ask your server administrator to close
  that. The [README](../README.md#limitations) names the other ways.
- **Check alternative files and previews.** Only the original file is looked at.
- **Keep a record of who downloaded what.**

## 9. When something does not work

| What you see | What you do |
|---|---|
| The setup page says that the plugin is not operational | The table below it says which requirement is missing. Pass that on to the server administrator. |
| The number of resources not yet checked does not go down | The cron job is not running. Ask the server administrator to run `batch/cron.php` daily or more often. |
| A photo is still not trusted after you added a list | It has not had its turn yet; the setup page says how many are left. Or its issuer is not on the list. That happens with well-known brands too. |
| **The trust lists cannot be used** | Remove the lists and add them again. |
| **Signing does not work** | The reason is behind it. Often the certificate has expired. Until that is solved, these downloads are blocked. |
| A user cannot download a photo | Review the photo, or choose another download setting. |
| A colleague sees no personal data | Their user group does not have the permission. See [Give colleagues access](#give-colleagues-access). |

When you turn the plugin off (ResourceSpace calls that **Uninstall**), the results
are kept. The photos themselves were never
changed.
