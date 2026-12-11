# Cleaning a copy, and the ways to download

Before SPEC-025 to SPEC-027. Measured on 2026-12-11. Nothing of the plugin
was changed.

## 1. Does cleaning remove everything?

`tests/measurements/clean-copy.py`: 41 synthetic JPEG, PNG, WebP and TIFF
files with marked fictitious values in every place it could be given one,
signed and unsigned, with data after the image, and cut off. Cleaned with
ExifTool 12.76 (the container) and 13.55 (the host), which gave the same
results for every file, and with ImageMagick 6.9.12 (the container).

"Fullest" is `-all=` with the first and second directory of a TIFF named
separately, keeping the colour profile, the colour space and the
orientation.

| | ResourceSpace's own cleaning | ExifTool, fullest | ImageMagick, profile kept |
|---|---|---|---|
| Content Credentials, JPEG, PNG, WebP | **stay, and become invalid** | removed | removed |
| Content Credentials, TIFF | damaged: "invalid" | removed | fails (exit 134) |
| JPEG: comments, thumbnails, unknown segments, data after the image | **stay** | removed | removed |
| PNG: text parts | **stay** | removed | some stay |
| PNG, WebP: a part of an unknown kind | **stays** | **stays** | removed |
| PNG: data after the image | **stays** | removed | removed |
| TIFF: author, copyright, description | **stay** | removed | fails |
| TIFF of several pages | the second page's stay | removed, **with the second page** | removed |
| Pixels | same | same | JPEG changes; PNG and WebP are not the same |
| Orientation | **lost**, except in a TIFF | kept | lost in a WebP |
| Colour profile | kept | kept | kept |
| Colour space named in the EXIF only | **lost** | kept | lost |

What matters most:

1. **When ExifTool fails, the file is as it was.** A WebP with data after
   the image, and every cut-off file: exit status 1, nothing removed.
   ResourceSpace's `stripMetadata()` does not look at that status and
   returns success, so the download holds everything. Read in the source.
2. **The plugin's own checks are not enough to approve a copy.** They found
   nothing in the copies in which an unknown part of a PNG or WebP, or a
   TIFF's document name and computer name, were left.
3. **Plain `-all=` is not enough**: it loses the colour profile and the
   orientation, and leaves most of a TIFF's values.

Also seen: c2patool 0.29.0 wrote a TIFF of several pages whose second page
ImageMagick could not read, before any cleaning.

Not measured: other formats, animated WebP and PNG, HDR images, a TIFF's
unknown tags, and real files of cameras and editors. Pixels were compared
after decoding to 8 bits.

## 2. Which ways to download do the hooks reach?

`tests/measurements/download-routes.sh`: a temporary plugin in the
development ResourceSpace (11.0 r30336) blocked or replaced one signed test
file. It was removed afterwards.

| Way | Hook | Blocked | Replaced |
|---|---|---|---|
| Download from the resource page | `modifydownloadpath` | yes | yes |
| The original shown in the page | `modifydownloadpath` | yes | yes |
| An alternative file | `modifydownloadpath` | yes | yes |
| A share link | `modifydownloadpath` | yes | yes |
| The API, with `$hide_real_filepath` on | `modifydownloadpath` | yes | yes |
| A collection, as zip or tar | `replacedownloadfile` | yes | yes |
| An alternative file in a collection | none | **no** | **no** |
| The API, with `$hide_real_filepath` off | none | **no** | **no** |
| The file's own address in `filestore/` | none | **no** | **no** |

- The address in `filestore/` gives the original **without logging in**, in
  this installation, also with `$hide_real_filepath` on. The address holds a
  secret part that cannot be guessed. Only the web server can close it.
- `modifydownloadpath` is called for previews too. A hook that blocks must
  look which size is asked for.
- A blocked file is left out of a collection's archive without a word.
- Another way to block was looked for and not found: ResourceSpace's own
  question whether a download is allowed (`resource_download_allowed()`)
  has no hook.

### Leaving the original as it is (SPEC-025)

| ResourceSpace is set to | Without the plugin | With the plugin's hooks |
|---|---|---|
| remove metadata | single download changed | unchanged |
| write metadata, remove first | single download and collection changed | unchanged |

- Switching off only the writing is not enough: the single download was
  changed all the same, because ResourceSpace then removes metadata.
- In a collection the other files were still handled as set, because the
  hook puts the setting back for each file.
- The originals in `filestore/` were the same before and after every
  download (SHA-256).

A replacement file must be made in ResourceSpace's own temporary folder:
elsewhere ResourceSpace does not delete it (`delete_exif_tmpfile()`); three
such files were left behind here, and removed.

Not measured: a collection download through an archiver program instead of
PHP's zip, offline jobs, a share link of a collection, IIIF, other plugins
(format chooser, YouTube, Vimeo).
