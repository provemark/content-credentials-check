<?php

declare(strict_types=1);

namespace Provemark\C2paVerifier\Container;

use Provemark\C2paVerifier\Support\Bytes;
use Provemark\C2paVerifier\Support\MemoryBudget;

/**
 * PNG `caBX` → manifest store bytes (SPEC-002; C2PA 2.4 §A.3).
 *
 * Walks the chunks from the eight-byte signature to IEND. Every chunk that
 * is not `caBX` is skipped unread, CRC included. The one `caBX` chunk
 * is checked before its data is read (limit, minimum length), then its LBox
 * against the chunk length, then its CRC-32 against the stored one. The
 * walk continues past it so that a second `caBX` is seen and refused, as
 * c2patool does. The chunk data is the JUMBF box, whole; nothing is
 * interpreted.
 *
 * @internal SPEC-025: not part of the public API. It may change, move or be
 * removed in any release; the contract is the nine classes named in the README.
 */
final readonly class PngManifestStoreExtractor
{
    // SPEC-024: 16 MiB, not 64. Measured in step 66 over 212 corpus stores: median
    // 45 kB, p90 241 kB, largest ever met 3.36 MB. A store at this bound peaks at
    // 38 MB (step 67b), which a 64 MB host survives; the old 64 MiB needed 132 MB and
    // ended a 128 MB host with a fatal error. Same figure in SPEC-001 and SPEC-003.
    public const DEFAULT_MAX_CHUNK_LENGTH = 16 * 1024 * 1024;

    /** Every chunk, IEND included: 8 KiB IDATs would need a 512 MiB file to reach it; real files have a few dozen (SPEC-002 amendment 4). */
    public const DEFAULT_MAX_CHUNKS = 65536;

    private const SIGNATURE = "\x89PNG\r\n\x1a\n";

    private const TYPE_CABX = 'caBX';

    private const TYPE_IEND = 'IEND';

    /** LBox (4) + TBox (4): the least a JUMBF box can be. */
    private const BOX_HEADER_LENGTH = 8;

    public function __construct(
        public int $maxChunkLength = self::DEFAULT_MAX_CHUNK_LENGTH,
        public int $maxChunks = self::DEFAULT_MAX_CHUNKS,
        private MemoryBudget $budget = new MemoryBudget,
    ) {}

    /**
     * @param  resource  $stream  a readable, seekable stream positioned at 0
     * @return ManifestStoreBytes|null null when the PNG has no caBX chunk (AC2)
     *
     * @throws ContainerException on every malformed case
     */
    public function extract($stream): ?ManifestStoreBytes
    {
        // whether the store had been reached when a fault was thrown (SPEC-002 amendment 3, AC15): a fault before
        // it is not a fault in a manifest (SPEC-013 amendment 18)
        $reached = false;
        try {
            return $this->walk($stream, $reached);
        } catch (ContainerException $e) {
            throw $e->withStoreReached($reached);
        }
    }

    /**
     * @param  resource  $stream
     */
    private function walk($stream, bool &$reached): ?ManifestStoreBytes
    {
        $reader = new StreamReader($stream, 'chunk');
        $signature = $reader->readExactly(8, 0, 'the signature');
        if ($signature !== self::SIGNATURE) {
            throw new ContainerException(sprintf(
                'not a PNG: expected %s at offset 0, found %s',
                Bytes::hex(self::SIGNATURE),
                Bytes::hex($signature),
            ));
        }

        $store = null;
        $storeOffset = null;
        $chunks = 0;

        while (true) {
            $offset = $reader->tell();
            $header = $reader->readUpTo(8);
            if (strlen($header) !== 8) {
                throw new ContainerException(sprintf(
                    'unexpected end of file: a chunk header was expected at offset %d, got %d byte(s)',
                    $offset,
                    strlen($header),
                ));
            }
            // each chunk costs a read and a skip, so their number is bounded (amendment 4)
            if (++$chunks > $this->maxChunks) {
                throw new ContainerException(sprintf('chunk %d at offset %d exceeds the limit of %d chunks', $chunks, $offset, $this->maxChunks));
            }
            /** @var array{length: int, type: string} $chunk */
            $chunk = unpack('Nlength/a4type', $header);

            if ($chunk['type'] === self::TYPE_IEND) {
                break;
            }
            if ($chunk['type'] !== self::TYPE_CABX) {
                // Data and CRC of a chunk we do not need: never read (AC8, AC9 —
                // where the chunk sits is not this layer's concern).
                $reader->skip($chunk['length'] + 4, $offset);

                continue;
            }
            $reached = true;   // a caBX chunk header: the store is reached (amendment 3)

            if ($storeOffset !== null) {
                throw new ContainerException(sprintf(
                    'two caBX chunks at offsets %d and %d; a PNG carries at most one manifest store',
                    $storeOffset,
                    $offset,
                ));
            }
            if ($chunk['length'] > $this->maxChunkLength) {
                throw new ContainerException(sprintf(
                    'caBX chunk length %d exceeds the limit of %d bytes (offset %d)',
                    $chunk['length'],
                    $this->maxChunkLength,
                    $offset,
                ));
            }
            if (! $this->budget->allows($chunk['length'])) {
                throw new ContainerException(sprintf(
                    'caBX chunk length %d does not fit this host: %d bytes of memory remain. '
                    .'The file was not examined, so this is not a judgement about it (offset %d)',
                    $chunk['length'],
                    $this->budget->remainingBytes() ?? 0,
                    $offset,
                ));
            }
            if ($chunk['length'] < self::BOX_HEADER_LENGTH) {
                throw new ContainerException(sprintf(
                    'caBX chunk length %d is shorter than the %d-byte box header (offset %d)',
                    $chunk['length'],
                    self::BOX_HEADER_LENGTH,
                    $offset,
                ));
            }

            // LBox first, on its own: it is the first four bytes of the data and
            // must equal the chunk length before the rest is worth reading (AC7,
            // AC10) — and before the CRC, which a wrong length field also breaks.
            $lBoxBytes = $reader->readExactly(4, $offset, 'LBox');
            /** @var array{1: int} $lBox */
            $lBox = unpack('N', $lBoxBytes);
            if ($lBox[1] !== $chunk['length']) {
                throw new ContainerException(sprintf(
                    'LBox %d differs from the chunk length %d (caBX chunk at offset %d)',
                    $lBox[1],
                    $chunk['length'],
                    $offset,
                ));
            }

            $data = $lBoxBytes.$reader->readExactly($chunk['length'] - 4, $offset, 'the data');
            /** @var array{1: int} $stored */
            $stored = unpack('N', $reader->readExactly(4, $offset, 'the CRC'));
            $computed = crc32(self::TYPE_CABX.$data);
            if ($stored[1] !== $computed) {
                throw new ContainerException(sprintf(
                    'caBX chunk at offset %d: stored CRC %08X, computed %08X',
                    $offset,
                    $stored[1],
                    $computed,
                ));
            }

            $store = $data;
            $storeOffset = $offset;
        }

        if ($store === null) {
            return null;
        }

        return new ManifestStoreBytes($store, [['start' => $storeOffset, 'length' => 12 + strlen($store)]]);   // length, type, data, CRC
    }
}
