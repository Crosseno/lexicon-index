# Architecture and solver-index V1 format

## Responsibilities

`BinarySolverIndex` is the runtime adapter for `Crosseno\Lexicon\Contract\SolverIndexInterface`. It validates the file envelope and global stable-ID map on construction, but reads and decodes a bucket only when a query requests that cell length. Loaded buckets are cached per reader instance. Candidate patterns are evaluated by intersecting positional symbol masks, per-cell eligibility masks, common score/flag masks, and metadata posting lists before records are materialized and ordered.

`Compilation\IndexWriter` is deterministic for the same record set and metadata regardless of input order. It assigns global IDs in stable-answer-key byte order and assigns dense local ordinals in the same order within each cell-length bucket. `Compilation\CompilerIndexArtifactWriter` is the optional `crosseno/compiler` adapter. Runtime code has no dependency on compiler or PDO APIs.

## File envelope

All integers are unsigned little-endian unless marked signed. Offsets are absolute from the start of the file. V1 uses 32-bit offsets and therefore rejects artifacts larger than 4 GiB. No compression is supported in V1.

The 64-byte header is:

| Offset | Width | Field |
|---:|---:|---|
| 0 | 8 | magic `CRXIDX\0\0` |
| 8 | 2 | major version (`1`) |
| 10 | 2 | minor version (`0`) |
| 12 | 1 | byte order (`1` = little-endian) |
| 13 | 1 | checksum algorithm (`1` = SHA-256) |
| 14 | 1 | compression (`0` = none) |
| 15 | 1 | reserved, zero |
| 16 | 4 | header byte length (`64`) |
| 20 | 4 | bucket count |
| 24 | 4 | global answer count |
| 28 | 4 | bucket-directory offset (`64`) |
| 32 | 4 | bucket-directory byte length |
| 36 | 4 | global-section offset |
| 40 | 4 | global-section byte length |
| 44 | 4 | payload end offset |
| 48 | 4 | maximum cell count |
| 52 | 4 | flags, zero |
| 56 | 8 | reserved, zero |

The payload is followed by exactly 32 bytes containing SHA-256 over every byte from offset zero through `payload end - 1`. No trailing bytes are allowed.

## Bucket directory and global map

Each 48-byte directory entry contains: cell count `u16`, zero `u16`, answer count `u32`, bucket offset `u32`, bucket length `u32`, and a 32-byte SHA-256 of that bucket. Entries are strictly ascending by cell count. Buckets are contiguous; duplicate lengths, gaps, overlaps, zero-sized buckets and out-of-range sections are rejected.

The global section starts with magic `GBL1`, canonical metadata JSON length `u32`, canonical UTF-8 JSON, and answer count `u32`. It then contains one entry per global ID: stable key byte length `u16`, stable key bytes, bucket cell count `u16`, and local ordinal `u32`. Entries are strictly sorted by stable key, and `(bucket, ordinal)` pairs are unique and complete. Metadata records pack ID, data version, tokenization profile ID, stable-key algorithm major, answer count, stable-key digest, and ordinal-space ID.

## Bucket payload

The fixed 88-byte bucket header contains magic `BKT1`, cell count `u16`, section count `u16` (`6`), record count `u32`, symbol count `u32`, then six 12-byte section descriptors. A descriptor contains section ID `u16`, zero `u16`, relative offset `u32`, and length `u32`. Sections occur once in ID order, start on four-byte boundaries, use zero alignment padding, are contiguous apart from that padding, and consume the bucket exactly.

Sections are:

1. Text pool: strictly byte-sorted unique UTF-8 strings, each encoded as byte length `u32` followed by bytes. All string references are offsets to an entry boundary.
2. Symbol table: sorted cell symbols represented by text-pool offsets `u32`.
3. Record arrays: global ID `u32`, answer-key/display-text/lexeme-key offsets (`u32` each), difficulty `u8` (`0..100`, `255` unknown), proper-name and abbreviation tri-state flags (`u8`; yes/no/unknown = `0/1/2`), stable-key major `u8`, signed rank `i32`, sense count `u16`, zero `u16`, one symbol ordinal `u16` per cell, and one text-pool offset `u32` per sense.
4. Positional masks: for each position, then each symbol-table ordinal, a string-backed dense bitset over local ordinals.
5. Common masks: difficulty-known, proper-name yes/no/unknown, then abbreviation yes/no/unknown.
6. Posting lists: count `u32`, then type `u8`, three zero bytes, value text-pool offset `u32`, and a dense ordinal bitset. Types are answer class, dialect, clue coverage, and theme (`1..4`).

Bitsets use `ceil(recordCount / 8)` bytes. Bit zero of byte zero is local ordinal zero; unused high bits in the final byte must be zero. Binary operations remain internal to the package.

## Validation and limits

Reader limits are explicit and configurable. Defaults cap file bytes at 4,000,000,000; answers at 10,000,000; buckets at 65,535; cell count at 1,024; symbols per bucket at 65,535; one bucket at 1,000,000,000 bytes; and one string at 1 MiB. V1 integer widths additionally cap a cell count and symbol ordinal at 65,535, per-section and absolute offsets at `2^32 - 1`, and rank at signed 32-bit range.

Before slicing or allocating, the reader validates count multiplication, addition, section bounds, ordering, alignment and configured limits. It rejects unknown major/newer minor versions, algorithms and compression; duplicate directory or posting entries; overlaps, gaps, truncation and trailing data; invalid UTF-8/domain values; non-zero reserved or padding bytes; inconsistent global IDs/ordinals; inconsistent masks; and checksum failures.

V1 compatibility is exact for major version 1 and minor versions no newer than the reader. SHA-256 is a corruption signal only and is not publisher authenticity.
