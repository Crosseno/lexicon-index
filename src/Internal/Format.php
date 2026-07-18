<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Internal;

/** @internal */
final class Format
{
    public const MAGIC = "CRXIDX\0\0";
    public const BUCKET_MAGIC = 'BKT1';
    public const GLOBAL_MAGIC = 'GBL1';
    public const MAJOR = 1;
    public const MINOR = 0;
    public const ENDIAN_LITTLE = 1;
    public const CHECKSUM_SHA256 = 1;
    public const COMPRESSION_NONE = 0;
    public const HEADER_SIZE = 64;
    public const DIRECTORY_ENTRY_SIZE = 48;
    public const FILE_CHECKSUM_SIZE = 32;
    public const BUCKET_HEADER_SIZE = 88;
    public const BUCKET_SECTION_COUNT = 6;
    public const SECTION_TEXT_POOL = 1;
    public const SECTION_SYMBOLS = 2;
    public const SECTION_RECORDS = 3;
    public const SECTION_POSITION_MASKS = 4;
    public const SECTION_COMMON_MASKS = 5;
    public const SECTION_POSTINGS = 6;
    public const POSTING_ANSWER_CLASS = 1;
    public const POSTING_DIALECT = 2;
    public const POSTING_CLUE_COVERAGE = 3;
    public const POSTING_THEME = 4;
}
