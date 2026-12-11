#!/usr/bin/env bash
# SPEC-021 AC8: how long the plugin looks for data after the end of an image
# and how much memory that takes. Large synthetic images are made with
# ImageMagick, and read in the ResourceSpace image's PHP.
#
# Usage: tests/measurements/after-image.sh [<more files> ...]
# Needs ImageMagick 7 (magick) on the host. Leaves nothing behind.

set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
tmp="$(mktemp -d "$HOME/.c2pa-measure.XXXXXX")" # under the home directory, which Docker can read
trap 'rm -rf "$tmp"' EXIT

magick -size 1200x800 -seed 7 plasma:fractal "$tmp/base.png"
big=(-resize '12248x8165!' -attenuate 0.4 +noise Gaussian -strip)
magick "$tmp/base.png" "${big[@]}" -quality 90 "$tmp/jpeg-100mp.jpg"
magick "$tmp/base.png" "${big[@]}" -quality 90 -interlace JPEG "$tmp/jpeg-100mp-progressive.jpg"
magick "$tmp/base.png" -resize '6000x4000!' -attenuate 0.4 +noise Gaussian -strip "$tmp/png-24mp.png"
magick "$tmp/base.png" -resize '6000x4000!' -strip "$tmp/webp-24mp.webp"
for name in jpeg-100mp.jpg png-24mp.png webp-24mp.webp; do
    { cat "$tmp/$name"; printf 'x'; } > "$tmp/x-after-$name"
done
{ cat "$tmp/jpeg-100mp.jpg"; head -c 500000000 /dev/zero; } > "$tmp/zeros-after-jpeg-100mp.jpg"
# made to take long: as many parts as are walked
python3 -I -c '
import sys
with open(sys.argv[1], "wb") as f:
    f.write(b"\xff\xd8" + (b"\xff\xda\x00\x02" + b"a" * 100000) * 4095 + b"\xff\xd9x")' "$tmp/many-parts.jpg"
python3 -I -c '
import sys
with open(sys.argv[1], "wb") as f:
    f.write(b"\x89PNG\r\n\x1a\n" + b"\0\0\0\0IDATcrc!" * 99999 + b"\0\0\0\0IENDcrc!x")' "$tmp/many-parts.png"
for file in "$@"; do cp "$file" "$tmp/more-$(basename "$file")"; done
rm "$tmp/base.png"

# shellcheck disable=SC2016 # PHP code
docker run --rm -v "$root/plugin/c2pa_check/include:/include:ro" -v "$tmp:/files:ro" \
    --entrypoint sh docker-resourcespace -c '
    for file in /files/*; do php -r "
        require \"/include/after_image.php\";
        \$file = \$argv[1];
        memory_reset_peak_usage();
        \$base = memory_get_usage();
        \$times = [];
        for (\$i = 0; \$i < 5; \$i++) {
            \$start = hrtime(true);
            \$after = c2pa_check_file_after_image(\$file, [[]]);
            \$times[] = (hrtime(true) - \$start) / 1e9;
        }
        \$peak = (memory_get_peak_usage() - \$base) / 1048576;
        sort(\$times);
        \$stream = fopen(\$file, \"rb\");
        printf(\"%s: %.1f MB, after: %s, end found: %s, %.3f s (median of 5), peak +%.2f MiB\n\", basename(\$file),
            filesize(\$file) / 1e6, \$after ? \"yes\" : \"no\", c2pa_check_image_end(\$stream) === null ? \"no\" : \"yes\", \$times[2], \$peak);
    " "$file"; done'
