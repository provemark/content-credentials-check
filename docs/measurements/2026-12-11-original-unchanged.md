# Leaving one file of a collection as it is

SPEC-025 step 1. Measured on 2026-12-11 with
`tests/measurements/collection-copy.sh`: ResourceSpace 11.0 r30336, its own
`process_collection_download()` in a PHP process of its own, not through the
web site. Two signed JPEG files, one of them to be left as it is and with an
alternative file. ResourceSpace was set to remove and write metadata.

Two ways for the plugin's hook to leave one file as it is:

- **option**: `$exiftool_write_option` to false for that file, and back to
  what it first was for the next;
- **extension**: that file's extension added to `$exiftool_no_process`, and
  taken out again after it.

| | No hook | option | extension |
|---|---|---|---|
| The file to be left as it is | changed | unchanged | unchanged |
| The other file, before and after it | changed | changed | changed |
| A later collection in the same process, no writing asked | unchanged | **changed** | unchanged |
| Without the zip extension: the alternative file | **gone from the filestore** | there | there |
| The two originals in the filestore (SHA-256) | the same | the same | the same |

1. **The extension way is the one to build.** The option way remembers the
   first collection's choice and writes metadata into a later one for which
   nobody asked it.
2. **ResourceSpace itself loses the alternative file**, without any plugin:
   no zip extension, an archiver program, metadata written into the
   resource's own file, alternative files included.
   `collection_download_use_original_filenames_when_downloading()` then
   renames the alternative file into the temporary folder, where it is
   deleted. Neither way makes this happen; for the file that is left as it
   is, both prevent it. For every other file it stays as it is in
   ResourceSpace.

Not measured: offline jobs through ResourceSpace's job queue (several
collections were handled in one process instead), other archiver programs, a
collection whose last file is skipped, and the archive that the archiver
made: `tar` did not read ResourceSpace's list of files, which has Windows
line ends. What went into the archive was read from the file that
ResourceSpace was about to add.
