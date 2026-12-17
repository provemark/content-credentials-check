# Content Credentials check

A plugin, `c2pa_check`, for [ResourceSpace](https://www.resourcespace.com/) that
verifies the Content Credentials (C2PA) of uploaded files and tells
administrators, and those they choose, where files and their credentials hold
personal data.

The plugin never changes a resource file, a field, a map position or a
setting of ResourceSpace. It stores its findings, and which resources have
been reviewed, in five tables of its own, and four settings of its own:
the profile, unchanged downloads, what happens to downloads of files that
have not been reviewed, and the link to the original. When an administrator chooses so, a user
downloads a cleaned copy of a file instead of the original, if so chosen
signed with the organisation's own certificate; the original in the
filestore stays as it is.

**Manual** for administrators and reviewers, without the technical side:
[English](docs/manual.en.md), [Nederlands](docs/manual.nl.md).

**Status:** version 0.1, for trying out. It has been tested with ResourceSpace
11.0 (SVN r30336) on Linux, by its maker only: no institution uses it yet. Try
it on a test installation first. What you find is welcome: see
[Questions and problems](#questions-and-problems).

This is an independent project. It is not made or endorsed by Montala, the
makers of ResourceSpace, or by the C2PA.

## What it does

- **On upload**, the original file is verified with
  [provemark/c2pa-verifier](https://github.com/provemark/c2pa-verifier)
  (pure PHP) and read with ExifTool. Uploads are never held up: every
  failure is caught, and ExifTool is stopped after 30 seconds.
- **On the resource page**, a panel shows the verdict: trusted (the signer is
  on one of your [trust lists](#trust-lists)), intact,
  certificate expired (unchanged since signing, with whether a time-stamp
  shows when it was signed), does not verify (with the reasons), no
  Content Credentials, format not checked, or could not be checked. Everyone who can see the resource sees the
  verdict; nobody sees it through an external share link.
- **For administrators and those with permission** (see
  [Who may do what](#who-may-do-what)) the panel also shows:
  - which kinds of personal data were found (GPS location, a place by
    name, address or coordinates, camera or lens serial number, name of a
    person, name of a person in the picture, contact details, rights or credit
    holder, the camera maker's own data (maker notes), an embedded image
    such as a thumbnail, also of an earlier version in the Content
    Credentials, data after the end of a JPEG, PNG or WebP image, such as
    the video of a motion photo, the name of an earlier file, identity
    assertion, the name of an earlier signer, the text of a recorded
    action) and where: in the file metadata, in the
    Content Credentials (also in the metadata assertions that replace
    `stds.exif`), or in those of an ingredient. Only the kind and the place are stored and
    shown here, never the value;
  - a level for each of those (high, medium or low) with a sentence of
    advice, and a line when removing the data would break the file's Content
    Credentials. The level says what to look at first; it is this plugin's
    own choice, not a legal assessment;
  - a warning when the file's GPS location became the resource's map
    position, which every viewer can see;
  - who signed the file according to the certificate (organisation and
    name), with the note that this has not been confirmed, or that an
    authority on your trust list vouches for it;
  - a line when the installation's download settings can break the
    Content Credentials of the downloaded original.
  - a button to mark the resource as reviewed, with who did it and when. The
    mark no longer counts when the file changes or something new is found
    in it, and can be taken away;
  - for who may review and has full access to the resource, a button to see the
    values themselves: which place, which name. They are read from the file
    at that moment, shown on a page of their own, and not kept anywhere.
- **Existing resources** are checked in the background by ResourceSpace's
  cron job (`batch/cron.php`), at most 300 seconds per run, lowest
  resource number first. Resources stored as "does not verify" with an
  expired signer certificate among the reasons are checked once more, so
  those that are otherwise intact get the verdict "certificate expired".
  Resources scanned for personal data with an older version of the
  plugin's rules are checked once more as well.
- **The setup page** (opened from the plugin's entry on the Plugins page) shows
  whether the plugin can work here, whether downloads can break Content
  Credentials and why, how many resources are not yet checked, and how
  many are checked or read again after a verifier or ExifTool update. An
  administrator chooses the profile there: "General", or "Source protection",
  which gives a higher level to what can lead to the maker of a photo. The
  choice takes effect at once; nothing has to be checked again. The
  [trust lists](#trust-lists) are added and removed there too.
- **The report** (linked from the setup page) counts resources per verdict
  per kind of personal data and per level, lists the resources that need
  attention, and offers the list as CSV. It begins with the resources that
  are still to be reviewed; one can also choose the reviewed ones or all, and
  one level. The CSV has the same resources, with the level and the date of
  the review as its last columns. The report of one collection is in the
  menu with that collection's actions. It contains resource numbers, fixed words and
  dates only.
- **Reviewing together**: linked from the report, for the whole library or
  one collection. The resources to review are grouped by what was found in
  them: the same kinds of data, the same verdict. A group opens as a page of
  at most 100, each with its picture, title and where the data is; the
  reviewer ticks the ones that are fine and marks them in one go, which
  can be undone directly after it. Nothing is ticked beforehand, and one that
  changed since the page was shown is not marked. A marked file is
  downloaded as it is, with the data in it, so each needs a look; whether
  it got one is not something the plugin can tell. It does record that a mark
  was made together with others, and how many.
- **Searching**: who may read the reports can type `!c2pahigh`, `!c2pamedium`,
  `!c2palow`, `!c2pakind:<kind>` (for example `!c2pakind:location`),
  `!c2painvalid` or `!c2paexpired` in ResourceSpace's search box, and work
  on the results as on any search: edit them together or put them in a
  collection. ResourceSpace's own access rules apply.
- **Downloads**, three settings on the setup page:
  - *Download files with Content Credentials unchanged* (off unless chosen):
    the original of a file whose Content Credentials are intact is sent as
    it is stored, without ResourceSpace writing or removing metadata in it,
    so its Content Credentials stay valid; also in a collection's download.
  - *Downloads of files with personal data of level High that have not been
    reviewed*: off (the default), warn, block, clean, or clean and sign.
    Warn puts a line
    above the download options of the resource page. Block refuses the
    original to users and share links, and leaves such files out of a
    collection's download; administrators still get them. Clean sends
    users and share links a copy instead: without metadata and without
    Content Credentials, the pixels, colour profile and orientation kept.
    The copy is made in ResourceSpace's temporary folder, checked again by
    the plugin (no tag outside a fixed list, no unknown part, nothing after
    the image, no Content Credentials, the same size), and removed after
    the download; when it does not pass, the file is blocked. JPEG, PNG,
    WebP and TIFF of one page can be cleaned; other files are blocked.
    The page of a collection's download says how many files are copies and
    how many are left out. Clean and sign does the same and then signs the
    copy with the organisation's certificate, as a new manifest that holds
    only the plugin as its maker, the title `image.<ext>`, an action
    "opened" and the hard binding; the plugin checks the signed copy again
    (valid, signed by that certificate, nothing else in the manifest,
    nothing found, the same parts and pixels) before it is sent, and
    blocks the file when signing fails. It can be chosen only while
    signing works; the setup page shows whether it does, and the
    certificate's organisation, name and end date.
  - *Link to the original* (off by default; only with clean and sign):
    the signed copy takes the original as its parent ingredient, so that
    the original's Content Credentials go along and stay verifiable, with
    everything removed that the C2PA specification lets be removed
    ("redacted", each with a recorded action). What cannot be removed
    stays readable: the organisation and name of each earlier signer, each
    earlier title, and the text of earlier actions. Only an original whose
    Content Credentials are valid, also for someone without your trust
    lists, is linked, and only when the plugin finds
    nothing in what stays beyond earlier signers and titles; any other file
    gets the unlinked signed copy. The plugin checks the linked copy as
    above, and blocks the file when signing fails. The resource's panel
    tells who may read the panel whether its downloads would be linked, and if
    not, why.
- **Files that can be tied to one camera or one signer**: when a file is
  checked, the plugin keeps a keyed fingerprint (HMAC-SHA-256) of each
  serial number of camera or lens in the file or its Content Credentials,
  and of each signer certificate, also of earlier signers; never the number
  or the certificate. Two files with the same number or certificate get the
  same fingerprint. For who may read the reports:
  - the resource's panel says how many other resources share a serial
    number, and how many a signer certificate, with the organisation in that
    certificate, and links to them;
  - the search `!c2pasame:<resource number>` finds those resources, under
    ResourceSpace's own access rules;
  - the report says, per kind, how many resources share one with another
    resource in the same collection or library, and the largest group; the
    CSV has a column `shares` with the kinds of each resource.

  The key is derived from ResourceSpace's `$scramble_key` in its
  configuration file, as ResourceSpace derives its own keys. Without one of
  its own (empty, or still the default `abcdef123`) nothing is compared and
  the setup page says so. When the key changes, the cron job makes the
  fingerprints anew; until then, those made under the old key are not
  compared. A number written differently (spaces, small letters) counts as
  the same; a placeholder such as `0000000000` is not kept.
- **A report for the privacy officer**: a page for who may read the reports, for the
  whole library or one collection, linked from the report and the setup
  page, and made to be printed or saved as PDF. It brings together, on its
  date:
  - how many files are checked, and how many are not yet;
  - how many resources hold each kind of personal data, with its level, and
    how many have each level as their highest;
  - how many resources are reviewed, and by whom: the full name, the number,
    how many of those together with others, and the first and last day;
  - the download setting, and what a user's download would give today for
    the files it acts on: the original, a copy, or nothing;
  - how many resources share a serial number or a signer certificate;
  - what the report does not say.

  It shows numbers and kinds, never a value, a fingerprint or a file name,
  and changes nothing. A part whose data cannot be read says so; the others
  are still shown. It is not a record of what was downloaded: the plugin
  keeps none.
- When a resource is deleted, its rows are deleted too.

## Requirements

- ResourceSpace 11.0.
- PHP 8.3 or newer, with the `openssl` and `mbstring` extensions.
- ExifTool, configured in ResourceSpace (`$exiftool_path`).
- For *clean* and *clean and sign*: ImageMagick's `identify`, as
  ResourceSpace already uses it.
- For *clean and sign* only: c2patool 0.29.0 or newer, a certificate chain
  for signing Content Credentials and its private key, outside
  ResourceSpace's folder and not readable by every user of the server.
  Their paths are set in `include/config.php`, never on a web page:

  ```php
  $c2pa_check_c2patool = '/usr/local/bin/c2patool';
  $c2pa_check_sign_chain = '/etc/c2pa/organisation-chain.pem';
  $c2pa_check_sign_key = '/etc/c2pa/organisation.key';
  ```

  The plugin passes the key's path to c2patool and never reads the key.
- ResourceSpace's cron job running, for resources that were there before
  the plugin.
- Linux or another POSIX system. On Windows the plugin has not been tested,
  and ExifTool runs without a time limit.
- Composer, to install the verifier.

## Installation from a release archive

Download it from the [releases](https://github.com/provemark/content-credentials-check/releases).
A release is a file `c2pa_check-<version>.zip` with a checksum file
`c2pa_check-<version>.zip.sha256`. The archive holds the directory
`c2pa_check/`, the verifier included; no Composer is needed.

```sh
shasum -a 256 -c c2pa_check-<version>.zip.sha256   # or: sha256sum -c
unzip c2pa_check-<version>.zip -d <resourcespace>/plugins/
```

The plugin must be in ResourceSpace's `plugins/` directory, not in the
filestore. Make sure the web server can read the files, then activate
**Content Credentials check** on the Plugins page and open its setup page:
it says whether the plugin is operational. ResourceSpace 11.0 has no upload
of plugins on the Plugins page and does not read `.rsp` files.

To build an archive from a tag of this repository:
`tools/build-release.sh v<version> [output-directory]`. The same tag always
gives the same bytes.

## Installation from source

```sh
git clone https://github.com/provemark/content-credentials-check.git
cd content-credentials-check/plugin/c2pa_check
composer install --no-dev
```

Composer installs the verifier into `plugin/c2pa_check/vendor/` and then
removes everything of it except `src/`, `LICENSE` and `composer.json`
(`tools/prune-vendor.php`, run from the repository, so run Composer in the
checkout and not after copying).

Then copy the directory `plugin/c2pa_check/`, including `vendor/`, into
ResourceSpace's `plugins/` directory, activate **Content Credentials check**
on the Plugins page, and open its setup page: it says whether the plugin is
operational. The plugin is active for all user groups or none.

## Who may do what

An administrator (permission `a`) can do everything. Two permissions of the
plugin's own make that unnecessary for the people who work with it. They are
given to a user group in ResourceSpace: *Admin → System → User groups*, edit the
group, *Launch permissions manager*, under the heading *Content Credentials
and personal data*. After installation nobody has them.

| | `c2pa_report` | `c2pa_review` | `a` |
|---|---|---|---|
| Kinds of personal data on the resource's page, the reports, the CSV, the searches | yes | yes | yes |
| Mark as reviewed, and take a mark away, alone or together | no | yes | yes |
| See the values in files to which they have full access | no | yes | yes |
| Always download the original, whatever the download setting | no | no | yes |
| Change the plugin's settings and its trust lists | no | no | yes |

- `c2pa_report` is meant for a privacy officer: reading, without being able to
  change what is read. `c2pa_review` is meant for whoever knows the photos.
- Both find the report in the menu under their own name.
- The reports also list resources that the reader may not open, by number and
  kind, so that everyone reads the same totals. They cannot open those
  resources, and do not find them by searching.
- Who may review can mark a file and then download it as it is, like every
  other user. The mark has their name and the time.
- A share link gives its visitor none of this, whoever made it.

## Trust lists

Without a trust list, the plugin says whether a file has changed since it was
signed, and not whether the signer is who they say they are: anyone can make a
certificate with any name. A trust list names the certificate authorities that
you accept. With one, the verdict can be "trusted": one of them vouches for the
signer. It does not mean that the picture is true. "Not on a trust list" does
not mean that something is wrong either.

The plugin brings no list and fetches none. The C2PA publishes those of its
conformance programme. To use them:

1. Open
   [`trust-list/` of `c2pa-org/conformance-public`](https://github.com/c2pa-org/conformance-public/tree/main/trust-list)
   and download two files: `C2PA-TRUST-LIST.json`, for signers, and
   `C2PA-TSA-TRUST-LIST.json`, for time-stamps. Take the JSON, not the PEM: only
   the JSON says from when each authority counts.
2. On the plugin's setup page, under *Trust lists*, add each file and choose
   what it is for. A list counts for that use only. The page then shows its
   date, its number, how many authorities it holds and its SHA-256.
3. ResourceSpace's cron job checks the files with Content Credentials again, as
   the page says. Until a file has had its turn, its old verdict stays visible.

The lists change often, about thirty times in 2026. The setup page reminds you
when one was added more than 90 days ago. To renew it, add the new version
first and then remove the old one.

The list for time-stamps matters as much as the one for signers. Many signing
certificates are short-lived; only a time-stamp from an authority on a list
shows that a file was signed before its certificate expired. Without it, the
verdict is "certificate expired".

You can also add a list of your own, as PEM: the certificates of authorities
that your organisation has decided to accept, for example the one behind its
own signing certificate.

What the lists of 25 and 26 November 2026 did on a few real files is in
[`docs/measurements/2026-12-15-trust-lists.md`](docs/measurements/2026-12-15-trust-lists.md).
In short: a photo from a Google Pixel 10 and a picture from OpenAI become
"trusted", one from Adobe Lightroom Classic of April 2026 does not.

## Limitations

- **"Trusted" is as good as your [trust lists](#trust-lists).** The plugin has
  none until you add one, and does not notice by itself that a list has a
  newer version. Whether a certificate was revoked is not looked up: the
  plugin makes no connection to anywhere.
- **A file that is valid only by your list for time-stamps is not linked to**
  in a signed copy: c2patool and the recipient do not have your list, and
  would see an expired original.
- **DNG** is read as TIFF but has not been tested (see
  [`docs/measurements/2026-12-08-verifier-0.13.0.md`](docs/measurements/2026-12-08-verifier-0.13.0.md)).
- **A file made of several parts**, such as a phone photo with a gain map,
  can be valid or trusted although an optional part was removed after
  signing. The resource page says so; the report and search do not.
- Only the original file is checked; alternative files and previews are
  not.
- After a verifier update, ResourceSpace's cron job checks every resource
  again once, after the resources that were never checked; after an
  ExifTool update it reads every file's metadata again once, last.
- **Downloads are not stopped everywhere.** Warn, block, clean, and clean
  and sign do not
  reach: the file's address in the filestore, the API when
  `$hide_real_filepath` is off, alternative files in a collection, IIIF,
  and other plugins. Only the web server can close the first. Previews and
  other sizes are not cleaned; in a collection's download they are left
  out with block, clean, and clean and sign.
- **A cleaned copy keeps what is in the picture itself** (a face, a number
  plate, a name on a sign), and loses its Content Credentials: whoever
  receives it cannot see where it came from. A signed copy has the
  organisation's Content Credentials instead of the original's, and does
  not refer to the original unless *link to the original* is on. With a
  test or self-made certificate, everyone who checks it sees an unknown
  signer.
- Strings are in English and Dutch.

## Privacy

Findings store a category and a place (for example "GPS location, in the
file metadata"), never the value itself, and are shown to administrators and
to user groups that they give permission. There is one exception: the organisation and name of the signer are
copied from the certificate into the database, for as long as the resource
exists, and shown to the same people. That can be a person's name.
Everyone who receives a copy signed with *clean and sign* sees the
organisation and name in the organisation's certificate. With *link to the
original*, everyone who receives a linked copy can also read the
organisation and name of each earlier signer (which can be a person) and
each earlier title, and can tie the copy to the original and to other
copies made from it.
The plugin also stores which ResourceSpace user added a trust list, and when,
and shows that on the setup page.
It stores which ResourceSpace user marked a resource as
reviewed, and when, and how many were marked in the same go; the
same people see that on the resource's page. The
report for the privacy officer lists each reviewer by full name, with how
many resources they reviewed, how many of those together with others, and the
first and last day; someone whose
account is gone is "a removed user". It shows no username or e-mail address.
Whoever prints or saves that page has those names in it.
To tell which files come from the same camera or signer, it stores keyed
fingerprints of serial numbers and signer certificates, never the values.
These fingerprints are still personal data: pseudonymous, not anonymous,
because they let files be tied to one device or one signer, and so perhaps
to one person. They are kept for as long as the resource exists, shown to
nobody, and never put in an address, the CSV or a log; who may read the reports sees
only how many resources share one. The key is not in the database: whoever
has only a copy of the database cannot test a guessed number, but whoever
has ResourceSpace's configuration file can, and can then also read the files
themselves.
Deactivating the plugin leaves its tables in place. Nothing is written to
logs. The plugin reads files as they are stored
and sends nothing anywhere.

## Questions and problems

Open an [issue](https://github.com/provemark/content-credentials-check/issues). Say which versions of
ResourceSpace, PHP and the plugin you use, and what the setup page says.

**Do not attach a photo with personal data**, or a screenshot of *Show the
values*: an issue is public. A description, or a photo you made for the purpose,
is enough.

Found a way to get at data that should stay hidden? Please do not open an issue,
but use [a private report](https://github.com/provemark/content-credentials-check/security/advisories/new).

## Development

- Every feature starts as a specification in [`specs/`](specs/), approved
  before any code is written; each lists its acceptance criteria and the
  tests and code that implement them.
- `tools/check.sh` runs coding standards (PHP_CodeSniffer), static analysis
  (PHPStan at max level), the unit tests (PHPUnit) and ShellCheck;
  `tools/check.sh --integration` adds the tests against a real
  ResourceSpace in Docker ([`docker/README.md`](docker/README.md));
  `tools/check.sh --release` builds the release archive and installs it in
  a fresh ResourceSpace.
- Specifications, measurements and the log refer to `PROPOSAL.md`, the first
  plan. It is not part of the published repository.
- Test files are synthetic and signed with throw-away test certificates
  ([`tests/fixtures/`](tests/fixtures/)); measurements are in
  [`docs/measurements/`](docs/measurements/).

## How this was made

This plugin is being written with Claude Code, an AI coding assistant, under
the direction of the maintainer, who decides on every specification and
step. [`AI-LOG.md`](AI-LOG.md) records each step: what was asked, what was
produced, what was measured and what was decided.

## Licence

MIT, see [`LICENSE`](LICENSE); the plugin directory carries the same text
in `plugin/c2pa_check/LICENSE`. The bundled verifier is MIT-licensed as
well; its licence ships in `vendor/provemark/c2pa-verifier/LICENSE`. The
development environment in `docker/` is based on ResourceSpace's official
image and keeps its BSD 3-Clause licence (`docker/LICENSE`).
