# Data after the end of the image: time and memory

SPEC-021 AC8. Measured on 2026-12-11 with
`tests/measurements/after-image.sh`: synthetic images, read by
`c2pa_check_file_after_image()` in PHP 8.3 in the ResourceSpace image. The
time is the median of five runs, with the file in the system's cache.

| File | Size | Data after the image found | Time | Peak memory above the start |
|---|---|---|---|---|
| JPEG, 100 megapixel | 43.3 MB | no, there are none | 0.017 s | 0.14 MiB |
| the same, progressive | 41.8 MB | no, there are none | 0.017 s | 0.14 MiB |
| the same, one byte after it | 43.3 MB | yes | 0.019 s | 0.14 MiB |
| the same, 500 MB of zeros after it | 543.3 MB | no, only zeros | 0.532 s | 0.14 MiB |
| PNG, 24 megapixel | 131.3 MB | no, there are none | 0.099 s | 0.02 MiB |
| the same, one byte after it | 131.3 MB | yes | 0.101 s | 0.02 MiB |
| WebP, 24 megapixel | 0.6 MB | no, there are none | 0.000 s | 0.02 MiB |
| the same, one byte after it | 0.6 MB | yes | 0.000 s | 0.02 MiB |
| JPEG with nearly as many parts as are walked | 409.5 MB | yes | 0.174 s | 0.14 MiB |
| PNG with as many chunks as are walked | 1.2 MB | yes | 0.013 s | 0.02 MiB |

AC8 asks for less than one second and at most 2 MiB: met.

The two camera files that SPEC-021 measured (Pixel 10 and Nikon, in the
verifier's repository; nothing of them kept) give no finding with the
images that ExifTool finds announced in them, and do without those.

Not measured: a file that is not in the system's cache, where the disk
decides; on upload the plugin has just read the whole file for its SHA-256.
