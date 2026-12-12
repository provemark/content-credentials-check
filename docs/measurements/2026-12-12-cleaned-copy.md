# A cleaned copy: the check, the time, and who removes it

Step 1 of SPEC-027. Measured on 2026-12-12 in the development ResourceSpace
(11.0 r30336, ExifTool 12.76, ImageMagick 6.9.12). Nothing of the plugin
was changed.

## 1. Does the check of SPEC-027 AC3 catch every leftover?

`tests/measurements/copy-check.py`: the 41 test files of
`tests/measurements/clean-copy.py` (JPEG, PNG, WebP, TIFF; marked fictitious
values in every place it could give one; signed with a throw-away test
certificate; with data after the image; cut off). A copy of each was
cleaned with the `fullest` command of that script, in the container, with
a limit of 30 seconds, and then checked:

1. ExifTool ended without an error;
2. `exiftool -j -G1 -a -u -s` lists no tag outside a fixed list;
3. the parts, read by the script itself, are of kinds on a fixed list per
   format (JPEG markers; PNG chunks; WebP chunks, with the RIFF size
   matching the file), with nothing after the end; a TIFF has one page;
4. the verifier finds no Content Credentials, and the plugin's own checks
   find nothing;
5. ImageMagick reads the copy as one image of the width and height that
   ExifTool reads in the original, and the original has one page.

The verdict was compared with what is really in the copy: the marked
values and the Content Credentials, searched in its bytes, in what ExifTool
reads, and in what is compressed in it.

| Outcome | Copies |
|---|---|
| Something left over, and not sent | 20 |
| Clean, and sent | 17 |
| Clean, but not sent: a TIFF of several pages (blocked by design) | 4 |
| **Something left over, and sent** | **0** |

Which checks stopped the 20 copies with a leftover:

| Checks that failed | Copies | What was left |
|---|---|---|
| 3 only | 8 | an unknown kind of part in a PNG or WebP |
| 1, 2, 3, 4 (and 5) | 11 | everything: ExifTool failed on a cut-off file or a WebP with data after it, and changed nothing |
| 1, 2, 4, 5 | 1 | everything: a cut-off TIFF |

What follows from it:

- **Check 3 is needed.** Eight copies were stopped by it alone: their
  unknown part is not listed by ExifTool and not found by the plugin's
  checks.
- **Check 1 is needed**: a file ExifTool cannot handle stays as it was.
- Checks 2, 4 and 5 stopped no copy on their own here. They guard against
  what this set does not hold (reasoned, not measured).
- **The lists**, as settled by this run (`TAGS`, `JPEG_MARKERS`,
  `PNG_CHUNKS`, `WEBP_CHUNKS` in the script). Besides the image's own
  structure, the colour profile, the colour space and the orientation,
  the copies held a few tags that ExifTool writes back together with the
  orientation or the colour space: `ExifIFD:ExifVersion`,
  `ComponentsConfiguration`, `FlashpixVersion`, `InteropIFD:InteropVersion`;
  in a TIFF `IFD0:PrimaryChromaticities`, `WhitePoint`, `PageNumber`; in a
  PNG its background colour (`bKGD`). They hold versions and colours, no
  values of a person; they were added to the lists.
- **ImageMagick 6 crashed** (`free(): invalid next size`) on the original
  of the TIFF test file before any cleaning, as on 2026-12-11; it read the
  cleaned copy. So check 5 takes the original's width and height from
  ExifTool, not from ImageMagick.

## 2. How long does it take?

`tests/measurements/copy-check.py --time`: one file of 8000 × 6000 pixels
per format (a noise pattern, so that it hardly compresses), with a few
marked values; in the container.

| File | Size | Cleaning | Listing | ImageMagick | Plugin's checks | Parts (Python) |
|---|---|---|---|---|---|---|
| JPEG | 12 MB | 0.24 s | 0.04 s | 0.29 s | 0.09 s | 0.34 s |
| WebP | 6 MB | 0.18 s | 0.04 s | 0.50 s | 0.07 s | 0.00 s |
| TIFF | 288 MB | 1.96 s | 0.05 s | 0.19 s | 0.08 s | 0.06 s |
| PNG | 237 MB | **15.7 s** | 0.30 s | 1.39 s | 0.76 s | 0.06 s |

- Ordinary files take well under a second; the uncompressed TIFF about 2.3
  seconds.
- A PNG of 237 MB took about 18 seconds in all, within SPEC-007's limit of
  30 seconds for ExifTool. A PNG twice as large would pass that limit and
  be blocked (SPEC-027 open question 5).
- Reading a JPEG's parts took 0.34 s in Python, which walks the compressed
  image byte by byte; the plugin should search for the next marker
  instead (reasoned).

## 3. Is the copy sent under the original's name, and removed?

`tests/measurements/copy-download.sh`: a temporary plugin handed
ResourceSpace a copy in its temporary folder (the original, 5 MB of zeros
and a marker) for the original of one test resource, through
`modifydownloadpath` and `replacedownloadfile`. In a second round the
plugin also removed the copy itself when PHP ended
(`register_shutdown_function`). Run twice, with the same results. The
temporary plugin and everything it made were removed.

| Way | Sent | Name | Left, ResourceSpace only | Left, plugin removes it |
|---|---|---|---|---|
| One original, user | the copy | the original's (`RS<ref>_<name>.jpg`) | **1** | 0 |
| One original, share link | the copy | the original's | **1** | 0 |
| One original, broken off after 2 seconds | (part) | — | **1** | 0 |
| Collection, user | the copy, in the zip | — | 0 | 0 |
| Shared collection | the copy, in the zip | — | 0 | 0 |
| Collection, offline job | (in the job's zip) | — | 0 | 0 |

- **For one original, ResourceSpace does not remove the copy.** It removes
  only its own temporary file of ExifTool (`pages/download.php`, after
  sending). The plugin must remove its copy itself; a shutdown function did
  so, also when the download was broken off.
- **In a collection, ResourceSpace removes it**: a file returned by
  `replacedownloadfile` goes on the list of files to delete
  (`process_collection_download()`, `$dl_data['deletion_array']`), and is
  deleted if it is in ResourceSpace's temporary folder. The offline job
  called the hook too, and removed the copy.
- The name of a single download does not depend on the file sent
  (`get_download_filename()`).

This corrects a line of SPEC-027 that was reasoned, not run: "ResourceSpace
deletes a replacement file in its temporary folder after sending it" holds
for a collection, not for one original.

## Not measured

Real files of cameras and editors; ExifTool versions other than 12.76 for
this check; unknown tags in a TIFF, compressed or tiled TIFF, PNG of 16
bits, animated WebP and PNG; very many downloads at once.
