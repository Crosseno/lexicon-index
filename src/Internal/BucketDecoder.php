<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Internal;

use Crosseno\Core\Answer\AnswerKey;
use Crosseno\Core\Answer\SenseKey;
use Crosseno\Core\Grid\CellSymbol;
use Crosseno\Lexicon\Candidate\AnswerClass;
use Crosseno\Lexicon\Candidate\Theme;
use Crosseno\Lexicon\Candidate\TriStateFlag;
use Crosseno\Lexicon\Identity\LexemeKey;
use Crosseno\Lexicon\Identity\StableAnswerKey;
use Crosseno\Lexicon\Identity\StableKeyAlgorithmVersion;
use Crosseno\Lexicon\Identity\StableSenseKey;
use Crosseno\Lexicon\Language\LanguageCode;
use Crosseno\LexiconIndex\Exception\InvalidIndex;
use Crosseno\LexiconIndex\IndexMetadata;
use Crosseno\LexiconIndex\ReaderLimits;

/** @internal */
final readonly class BucketDecoder
{
    public function __construct(private ReaderLimits $limits) {}

    /** @param array<string, array{id: int, cellCount: int, ordinal: int}> $globalByKey */
    public function decode(string $bytes, DirectoryEntry $entry, IndexMetadata $metadata, array $globalByKey): LoadedBucket
    {
        $offset = 0;
        if (Binary::take($bytes, $offset, 4) !== Format::BUCKET_MAGIC) {
            throw new InvalidIndex('Bucket magic is invalid.');
        }
        $cellCount = Binary::readU16($bytes, $offset);
        $sectionCount = Binary::readU16($bytes, $offset);
        $recordCount = Binary::readU32($bytes, $offset);
        $symbolCount = Binary::readU32($bytes, $offset);
        if ($cellCount !== $entry->cellCount || $recordCount !== $entry->recordCount
            || $sectionCount !== Format::BUCKET_SECTION_COUNT || $symbolCount > $this->limits->maximumSymbolsPerBucket) {
            throw new InvalidIndex('Bucket header disagrees with the directory or configured limits.');
        }

        /** @var array<int, string> $sections */
        $sections = [];
        $expectedOffset = Format::BUCKET_HEADER_SIZE;
        for ($expectedId = 1; $expectedId <= Format::BUCKET_SECTION_COUNT; ++$expectedId) {
            $id = Binary::readU16($bytes, $offset);
            $reserved = Binary::readU16($bytes, $offset);
            $sectionOffset = Binary::readU32($bytes, $offset);
            $length = Binary::readU32($bytes, $offset);
            $aligned = $expectedOffset + ((4 - ($expectedOffset % 4)) % 4);
            if ($id !== $expectedId || $reserved !== 0 || $sectionOffset !== $aligned
                || $sectionOffset > \strlen($bytes) - $length) {
                throw new InvalidIndex('Bucket sections are duplicated, overlapping, unaligned, or out of range.');
            }
            if (substr($bytes, $expectedOffset, $aligned - $expectedOffset) !== str_repeat("\0", $aligned - $expectedOffset)) {
                throw new InvalidIndex('Bucket alignment padding must be zero.');
            }
            $sections[$id] = substr($bytes, $sectionOffset, $length);
            $expectedOffset = $sectionOffset + $length;
        }
        if ($offset !== Format::BUCKET_HEADER_SIZE || $expectedOffset !== \strlen($bytes)) {
            throw new InvalidIndex('Bucket has a malformed directory or trailing data.');
        }

        $pool = $this->decodePool($sections[Format::SECTION_TEXT_POOL]);
        $symbols = $this->decodeSymbols($sections[Format::SECTION_SYMBOLS], $symbolCount, $pool);
        $rawRecords = $this->decodeRecords(
            $sections[Format::SECTION_RECORDS],
            $entry,
            $symbols,
            $pool,
            $metadata,
            $globalByKey,
        );
        $positionMasks = $this->decodePositionMasks(
            $sections[Format::SECTION_POSITION_MASKS],
            $cellCount,
            $symbols,
            $recordCount,
        );
        $commonMasks = $this->decodeCommonMasks($sections[Format::SECTION_COMMON_MASKS], $recordCount);
        $postings = $this->decodePostings($sections[Format::SECTION_POSTINGS], $recordCount, $pool);
        $records = $this->completeRecords($rawRecords, $postings);
        $bucket = new LoadedBucket($cellCount, $symbols, $records, $positionMasks, $commonMasks, $postings);
        $this->verifyDerivedMasks($bucket);

        return $bucket;
    }

    /** @return array<int, string> */
    private function decodePool(string $bytes): array
    {
        $offset = 0;
        $pool = [];
        $previous = null;
        while ($offset < \strlen($bytes)) {
            $entryOffset = $offset;
            $length = Binary::readU32($bytes, $offset);
            if ($length > $this->limits->maximumStringBytes) {
                throw new InvalidIndex('Text-pool string exceeds the configured byte limit.');
            }
            $value = Binary::take($bytes, $offset, $length);
            if (preg_match('//u', $value) !== 1 || ($previous !== null && strcmp($previous, $value) >= 0)) {
                throw new InvalidIndex('Text pool is not strictly sorted valid UTF-8.');
            }
            $pool[$entryOffset] = $value;
            $previous = $value;
        }

        return $pool;
    }

    /**
     * @param array<int, string> $pool
     * @return list<string>
     */
    private function decodeSymbols(string $bytes, int $count, array $pool): array
    {
        if (\strlen($bytes) !== $count * 4) {
            throw new InvalidIndex('Symbol table length is invalid.');
        }
        $offset = 0;
        $symbols = [];
        foreach (range(0, $count - 1) as $_) {
            $symbols[] = $this->poolValue($pool, Binary::readU32($bytes, $offset));
        }
        $sorted = $symbols;
        sort($sorted, SORT_STRING);
        if ($symbols !== array_values(array_unique($sorted))) {
            throw new InvalidIndex('Symbol table must be sorted and duplicate-free.');
        }

        return $symbols;
    }

    /**
     * @param list<string> $symbols
     * @param array<int, string> $pool
     * @param array<string, array{id: int, cellCount: int, ordinal: int}> $globalByKey
     * @return list<array{globalId: int, key: string, display: string, lexeme: string, difficulty: null|int, proper: TriStateFlag, abbreviation: TriStateFlag, algorithm: int, rank: int, cells: non-empty-list<string>, senses: list<string>}>
     */
    private function decodeRecords(
        string $bytes,
        DirectoryEntry $entry,
        array $symbols,
        array $pool,
        IndexMetadata $metadata,
        array $globalByKey,
    ): array {
        $offset = 0;
        $records = [];
        $previousKey = null;
        for ($ordinal = 0; $ordinal < $entry->recordCount; ++$ordinal) {
            $globalId = Binary::readU32($bytes, $offset);
            $key = $this->poolValue($pool, Binary::readU32($bytes, $offset));
            $display = $this->poolValue($pool, Binary::readU32($bytes, $offset));
            $lexeme = $this->poolValue($pool, Binary::readU32($bytes, $offset));
            $difficultyByte = Binary::readU8($bytes, $offset);
            $proper = self::flag(Binary::readU8($bytes, $offset));
            $abbreviation = self::flag(Binary::readU8($bytes, $offset));
            $algorithm = Binary::readU8($bytes, $offset);
            $rank = Binary::readI32($bytes, $offset);
            $senseCount = Binary::readU16($bytes, $offset);
            if (Binary::readU16($bytes, $offset) !== 0 || ($difficultyByte > 100 && $difficultyByte !== 255)
                || $algorithm !== $metadata->stableKeyAlgorithmMajor || ($previousKey !== null && strcmp($previousKey, $key) >= 0)) {
                throw new InvalidIndex('Record array contains invalid flags, ordering, difficulty, or version data.');
            }
            $firstSymbolId = Binary::readU16($bytes, $offset);
            if (!isset($symbols[$firstSymbolId])) {
                throw new InvalidIndex('Record references an unknown symbol-table ordinal.');
            }
            $cells = [$symbols[$firstSymbolId]];
            for ($position = 1; $position < $entry->cellCount; ++$position) {
                $symbolId = Binary::readU16($bytes, $offset);
                if (!isset($symbols[$symbolId])) {
                    throw new InvalidIndex('Record references an unknown symbol-table ordinal.');
                }
                $cells[] = $symbols[$symbolId];
            }
            $senses = [];
            for ($index = 0; $index < $senseCount; ++$index) {
                $senses[] = $this->poolValue($pool, Binary::readU32($bytes, $offset));
            }
            $location = $globalByKey[$key] ?? null;
            if ($location === null || $location['id'] !== $globalId || $location['cellCount'] !== $entry->cellCount
                || $location['ordinal'] !== $ordinal) {
                throw new InvalidIndex('Record global-ID mapping disagrees with the global directory.');
            }
            $records[] = [
                'globalId' => $globalId, 'key' => $key, 'display' => $display, 'lexeme' => $lexeme,
                'difficulty' => $difficultyByte === 255 ? null : $difficultyByte,
                'proper' => $proper, 'abbreviation' => $abbreviation, 'algorithm' => $algorithm,
                'rank' => $rank, 'cells' => $cells, 'senses' => $senses,
            ];
            $previousKey = $key;
        }
        if ($offset !== \strlen($bytes)) {
            throw new InvalidIndex('Record array contains trailing data.');
        }

        return $records;
    }

    /**
     * @param list<string> $symbols
     * @return array<int, array<string, BitSet>>
     */
    private function decodePositionMasks(string $bytes, int $cellCount, array $symbols, int $recordCount): array
    {
        $maskBytes = BitSet::byteLength($recordCount);
        if (\strlen($bytes) !== $cellCount * \count($symbols) * $maskBytes) {
            throw new InvalidIndex('Position-mask array length is invalid.');
        }
        $offset = 0;
        $masks = [];
        for ($position = 0; $position < $cellCount; ++$position) {
            foreach ($symbols as $symbol) {
                $masks[$position][$symbol] = BitSet::fromBytes($recordCount, Binary::take($bytes, $offset, $maskBytes));
            }
        }

        return $masks;
    }

    /** @return list<BitSet> */
    private function decodeCommonMasks(string $bytes, int $recordCount): array
    {
        $maskBytes = BitSet::byteLength($recordCount);
        if (\strlen($bytes) !== 7 * $maskBytes) {
            throw new InvalidIndex('Common-mask array length is invalid.');
        }
        $offset = 0;
        $masks = [];
        for ($index = 0; $index < 7; ++$index) {
            $masks[] = BitSet::fromBytes($recordCount, Binary::take($bytes, $offset, $maskBytes));
        }

        return $masks;
    }

    /**
     * @param array<int, string> $pool
     * @return array<int, array<string, BitSet>>
     */
    private function decodePostings(string $bytes, int $recordCount, array $pool): array
    {
        $offset = 0;
        $count = Binary::readU32($bytes, $offset);
        $maskBytes = BitSet::byteLength($recordCount);
        $entryBytes = 8 + $maskBytes;
        if ($count > intdiv(\strlen($bytes) - 4, max(1, $entryBytes)) || 4 + ($count * $entryBytes) !== \strlen($bytes)) {
            throw new InvalidIndex('Posting-list count or section length is invalid.');
        }
        $postings = [];
        $previous = null;
        for ($index = 0; $index < $count; ++$index) {
            $type = Binary::readU8($bytes, $offset);
            if (Binary::take($bytes, $offset, 3) !== "\0\0\0" || $type < 1 || $type > 4) {
                throw new InvalidIndex('Posting-list type or reserved bytes are invalid.');
            }
            $value = $this->poolValue($pool, Binary::readU32($bytes, $offset));
            $order = \sprintf('%02d:%s', $type, $value);
            if ($previous !== null && strcmp($previous, $order) >= 0) {
                throw new InvalidIndex('Posting lists are duplicated or not deterministic.');
            }
            $postings[$type][$value] = BitSet::fromBytes($recordCount, Binary::take($bytes, $offset, $maskBytes));
            $previous = $order;
        }

        return $postings;
    }

    /**
     * @param list<array{globalId: int, key: string, display: string, lexeme: string, difficulty: null|int, proper: TriStateFlag, abbreviation: TriStateFlag, algorithm: int, rank: int, cells: non-empty-list<string>, senses: list<string>}> $raw
     * @param array<int, array<string, BitSet>> $postings
     * @return list<BucketRecord>
     */
    private function completeRecords(array $raw, array $postings): array
    {
        $records = [];
        foreach ($raw as $ordinal => $record) {
            $values = [1 => [], 2 => [], 3 => [], 4 => []];
            foreach ($postings as $type => $typedPostings) {
                foreach ($typedPostings as $value => $mask) {
                    if ($mask->contains($ordinal)) {
                        $values[$type][] = $value;
                    }
                }
            }
            if ($values[1] === []) {
                throw new InvalidIndex('Every record must have at least one answer-class posting.');
            }
            $this->validateRecordValues($record, $values);
            $records[] = new BucketRecord(
                $record['globalId'],
                $record['key'],
                $record['display'],
                $record['lexeme'],
                $record['difficulty'],
                $record['proper'],
                $record['abbreviation'],
                $record['algorithm'],
                $record['rank'],
                $record['cells'],
                $record['senses'],
                $values[1],
                $values[2],
                $values[3],
                $values[4],
            );
        }

        return $records;
    }

    private function verifyDerivedMasks(LoadedBucket $bucket): void
    {
        foreach ($bucket->positionMasks as $position => $masks) {
            foreach ($masks as $symbol => $mask) {
                foreach ($bucket->records as $ordinal => $record) {
                    if ($mask->contains($ordinal) !== ($record->cells[$position] === $symbol)) {
                        throw new InvalidIndex('Position masks disagree with record cell arrays.');
                    }
                }
            }
        }
        foreach ($bucket->records as $ordinal => $record) {
            $expected = [$record->difficulty !== null, $record->properName, $record->abbreviation];
            if ($bucket->commonMasks[0]->contains($ordinal) !== $expected[0]
                || $bucket->commonMasks[1 + self::flagIndex($record->properName)]->contains($ordinal) !== true
                || $bucket->commonMasks[4 + self::flagIndex($record->abbreviation)]->contains($ordinal) !== true) {
                throw new InvalidIndex('Common masks disagree with record score or flag arrays.');
            }
        }
        foreach ([1, 4] as $start) {
            $union = $bucket->commonMasks[$start]->union($bucket->commonMasks[$start + 1])->union($bucket->commonMasks[$start + 2]);
            if ($union->bytes() !== $bucket->all()->bytes()
                || $bucket->commonMasks[$start]->intersect($bucket->commonMasks[$start + 1])->ordinals() !== []
                || $bucket->commonMasks[$start]->intersect($bucket->commonMasks[$start + 2])->ordinals() !== []
                || $bucket->commonMasks[$start + 1]->intersect($bucket->commonMasks[$start + 2])->ordinals() !== []) {
                throw new InvalidIndex('Tri-state common masks must form a disjoint complete partition.');
            }
        }
    }

    /**
     * @param array{globalId: int, key: string, display: string, lexeme: string, difficulty: null|int, proper: TriStateFlag, abbreviation: TriStateFlag, algorithm: int, rank: int, cells: non-empty-list<string>, senses: list<string>} $record
     * @param array<int, list<string>> $values
     */
    private function validateRecordValues(array $record, array $values): void
    {
        try {
            $version = new StableKeyAlgorithmVersion($record['algorithm']);
            new StableAnswerKey(new AnswerKey($record['key']), $version);
            new LexemeKey($record['lexeme'], $version);
            foreach ($record['senses'] as $sense) {
                new StableSenseKey(new SenseKey($sense), $version);
            }
            foreach ($record['cells'] as $cell) {
                new CellSymbol($cell);
            }
            if ($record['display'] === '' || preg_match('//u', $record['display']) !== 1) {
                throw new \ValueError('Display text is invalid.');
            }
            foreach ($values[1] as $value) {
                new AnswerClass($value);
            }
            foreach (array_merge($values[2], $values[3]) as $value) {
                new LanguageCode($value);
            }
            foreach ($values[4] as $value) {
                new Theme($value);
            }
        } catch (\Throwable $exception) {
            throw new InvalidIndex('Bucket record contains an invalid domain value.', previous: $exception);
        }
    }

    /** @param array<int, string> $pool */
    private function poolValue(array $pool, int $offset): string
    {
        return $pool[$offset] ?? throw new InvalidIndex('Section references an unknown text-pool offset.');
    }

    private static function flag(int $value): TriStateFlag
    {
        return match ($value) {
            0 => TriStateFlag::Yes,
            1 => TriStateFlag::No,
            2 => TriStateFlag::Unknown,
            default => throw new InvalidIndex('Tri-state flag value is invalid.'),
        };
    }

    private static function flagIndex(TriStateFlag $flag): int
    {
        return match ($flag) {
            TriStateFlag::Yes => 0,
            TriStateFlag::No => 1,
            TriStateFlag::Unknown => 2,
        };
    }
}
