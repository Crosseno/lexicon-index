<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex;

use Crosseno\Core\Answer\Answer;
use Crosseno\Core\Answer\AnswerKey;
use Crosseno\Core\Answer\SenseKey;
use Crosseno\Core\Grid\CellSymbol;
use Crosseno\Core\ResourceLimits;
use Crosseno\Lexicon\Candidate\AnswerClass;
use Crosseno\Lexicon\Candidate\CandidateConstraints;
use Crosseno\Lexicon\Candidate\CandidateOrdering;
use Crosseno\Lexicon\Candidate\CandidateQuery;
use Crosseno\Lexicon\Candidate\CandidateSet;
use Crosseno\Lexicon\Candidate\Difficulty;
use Crosseno\Lexicon\Candidate\EmptyFilterSemantics;
use Crosseno\Lexicon\Candidate\FlagConstraint;
use Crosseno\Lexicon\Candidate\LanguageFilter;
use Crosseno\Lexicon\Candidate\Theme;
use Crosseno\Lexicon\Candidate\TriStateFlag;
use Crosseno\Lexicon\Candidate\UnknownValuePolicy;
use Crosseno\Lexicon\Contract\SolverIndexInterface;
use Crosseno\Lexicon\Identity\LexemeKey;
use Crosseno\Lexicon\Identity\StableAnswerKey;
use Crosseno\Lexicon\Identity\StableKeyAlgorithmVersion;
use Crosseno\Lexicon\Identity\StableSenseKey;
use Crosseno\Lexicon\Language\LanguageCode;
use Crosseno\Lexicon\Language\LanguageMatcherInterface;
use Crosseno\Lexicon\Language\Rfc4647LanguageMatcher;
use Crosseno\Lexicon\Pattern\PatternCell;
use Crosseno\Lexicon\Record\AnswerProfile;
use Crosseno\Lexicon\Record\AnswerRecord;
use Crosseno\Lexicon\Serialization\DuplicateJsonKeyGuard;
use Crosseno\LexiconIndex\Exception\InvalidIndex;
use Crosseno\LexiconIndex\Exception\UnsupportedIndexVersion;
use Crosseno\LexiconIndex\Internal\Binary;
use Crosseno\LexiconIndex\Internal\BitSet;
use Crosseno\LexiconIndex\Internal\BucketDecoder;
use Crosseno\LexiconIndex\Internal\BucketRecord;
use Crosseno\LexiconIndex\Internal\DirectoryEntry;
use Crosseno\LexiconIndex\Internal\Format;
use Crosseno\LexiconIndex\Internal\LoadedBucket;

final class BinarySolverIndex implements SolverIndexInterface
{
    /** @var resource */
    private $handle;

    /** @var array<int, DirectoryEntry> */
    private array $directory = [];

    /** @var array<int, LoadedBucket> */
    private array $loadedBuckets = [];

    /** @var array<string, array{id: int, cellCount: int, ordinal: int}> */
    private array $globalByKey = [];

    /** @var list<string> */
    private array $keysByGlobalId = [];

    private readonly ResourceLimits $domainLimits;
    private readonly LanguageMatcherInterface $languageMatcher;
    public readonly IndexMetadata $metadata;

    public function __construct(
        string $path,
        private readonly ReaderLimits $limits = new ReaderLimits(),
        ?LanguageMatcherInterface $languageMatcher = null,
    ) {
        if (is_link($path) || !is_file($path)) {
            throw new InvalidIndex('Index path must identify a regular non-symlink file.');
        }
        $size = filesize($path);
        if (!\is_int($size) || $size < Format::HEADER_SIZE + Format::FILE_CHECKSUM_SIZE || $size > $limits->maximumFileBytes) {
            throw new InvalidIndex('Index file size is invalid or exceeds the configured limit.');
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new InvalidIndex('Index file could not be opened.');
        }
        $this->handle = $handle;
        $this->languageMatcher = $languageMatcher ?? new Rfc4647LanguageMatcher();
        try {
            [$answerCount, $directoryOffset, $directoryLength, $globalOffset, $globalLength, $payloadEnd] = $this->parseHeader($size);
            $this->verifyFileChecksum($payloadEnd);
            $this->parseDirectory($directoryOffset, $directoryLength, $globalOffset, $answerCount);
            $this->metadata = $this->parseGlobal($globalOffset, $globalLength, $answerCount);
            $this->domainLimits = new ResourceLimits(1, 1, 1, max(1, $limits->maximumCellCount), max(1, $limits->maximumCellCount), max(1, $limits->maximumStringBytes));
        } catch (\Throwable $exception) {
            fclose($this->handle);
            if ($exception instanceof InvalidIndex || $exception instanceof UnsupportedIndexVersion) {
                throw $exception;
            }
            throw new InvalidIndex('Index validation failed.', previous: $exception);
        }
    }

    public function __destruct()
    {
        if (\is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    public function loadedBucketCount(): int
    {
        return \count($this->loadedBuckets);
    }

    public function globalId(StableAnswerKey $key): ?int
    {
        return $this->globalByKey[$key->coreKey->value]['id'] ?? null;
    }

    /** @return list<StableAnswerKey> Exact global ordinal-space order. */
    public function answerKeysByOrdinal(): array
    {
        $version = new StableKeyAlgorithmVersion($this->metadata->stableKeyAlgorithmMajor);

        return array_map(
            static fn(string $key): StableAnswerKey => new StableAnswerKey(new AnswerKey($key), $version),
            $this->keysByGlobalId,
        );
    }

    public function locationForGlobalId(int $globalId): ?BucketLocation
    {
        $key = $this->keysByGlobalId[$globalId] ?? null;
        if ($key === null) {
            return null;
        }
        $location = $this->globalByKey[$key];

        return new BucketLocation($location['cellCount'], $location['ordinal']);
    }

    public function candidates(CandidateQuery $query): CandidateSet
    {
        $entry = $this->directory[$query->pattern->cellCount()] ?? null;
        if ($entry === null) {
            return new CandidateSet([], 0);
        }
        $bucket = $this->bucket($entry);
        $matches = $bucket->all();
        foreach ($query->pattern->cells() as $position => $cell) {
            $matches = $matches->intersect($this->cellMask($bucket, $position, $cell));
        }
        $matches = $matches->intersect($this->constraintMask($bucket, $query->constraints));

        $matchingOrdinals = $matches->ordinals();
        $total = \count($matchingOrdinals);
        if ($total === 0 || $query->maximumResults === 0) {
            return new CandidateSet([], $total);
        }

        $selectedOrdinals = $this->selectTopOrdinals($bucket, $matchingOrdinals, $query->ordering, $query->maximumResults);
        $records = [];
        foreach ($selectedOrdinals as $ordinal) {
            $records[] = $this->materialize($bucket->records[$ordinal]);
        }

        return new CandidateSet($records, $total);
    }

    /** @return array{int, int, int, int, int, int} */
    private function parseHeader(int $fileSize): array
    {
        $header = $this->readAt(0, Format::HEADER_SIZE);
        $offset = 0;
        if (Binary::take($header, $offset, 8) !== Format::MAGIC) {
            throw new InvalidIndex('Index magic is invalid.');
        }
        $major = Binary::readU16($header, $offset);
        $minor = Binary::readU16($header, $offset);
        if ($major !== Format::MAJOR || $minor > Format::MINOR) {
            throw new UnsupportedIndexVersion(\sprintf('Unsupported solver-index format %d.%d.', $major, $minor));
        }
        $endian = Binary::readU8($header, $offset);
        $checksum = Binary::readU8($header, $offset);
        $compression = Binary::readU8($header, $offset);
        $reservedByte = Binary::readU8($header, $offset);
        $headerSize = Binary::readU32($header, $offset);
        $bucketCount = Binary::readU32($header, $offset);
        $answerCount = Binary::readU32($header, $offset);
        $directoryOffset = Binary::readU32($header, $offset);
        $directoryLength = Binary::readU32($header, $offset);
        $globalOffset = Binary::readU32($header, $offset);
        $globalLength = Binary::readU32($header, $offset);
        $payloadEnd = Binary::readU32($header, $offset);
        $maximumCellCount = Binary::readU32($header, $offset);
        $flags = Binary::readU32($header, $offset);
        $reserved1 = Binary::readU32($header, $offset);
        $reserved2 = Binary::readU32($header, $offset);
        if ($endian !== Format::ENDIAN_LITTLE || $checksum !== Format::CHECKSUM_SHA256
            || $compression !== Format::COMPRESSION_NONE || $reservedByte !== 0 || $headerSize !== Format::HEADER_SIZE
            || $bucketCount > $this->limits->maximumBuckets || $answerCount > $this->limits->maximumAnswers
            || $maximumCellCount > $this->limits->maximumCellCount || $flags !== 0 || $reserved1 !== 0 || $reserved2 !== 0
            || $directoryOffset !== Format::HEADER_SIZE
            || $directoryLength !== $bucketCount * Format::DIRECTORY_ENTRY_SIZE
            || $globalOffset < $directoryOffset + $directoryLength || $globalLength < 12
            || $globalOffset > $payloadEnd - $globalLength || $globalOffset + $globalLength !== $payloadEnd
            || $payloadEnd + Format::FILE_CHECKSUM_SIZE !== $fileSize) {
            throw new InvalidIndex('Index header contains unsupported algorithms, limits, offsets, or reserved values.');
        }

        return [$answerCount, $directoryOffset, $directoryLength, $globalOffset, $globalLength, $payloadEnd];
    }

    private function verifyFileChecksum(int $payloadEnd): void
    {
        if (fseek($this->handle, 0) !== 0) {
            throw new InvalidIndex('Index stream could not seek for checksum validation.');
        }
        $context = hash_init('sha256');
        $remaining = $payloadEnd;
        while ($remaining > 0) {
            $chunk = fread($this->handle, min(1_048_576, $remaining));
            if ($chunk === false || $chunk === '') {
                throw new InvalidIndex('Index is truncated while validating its checksum.');
            }
            hash_update($context, $chunk);
            $remaining -= \strlen($chunk);
        }
        $expected = fread($this->handle, Format::FILE_CHECKSUM_SIZE);
        if (!\is_string($expected) || \strlen($expected) !== Format::FILE_CHECKSUM_SIZE
            || !hash_equals($expected, hash_final($context, true))) {
            throw new InvalidIndex('Index SHA-256 checksum does not match its contents.');
        }
    }

    private function parseDirectory(int $offset, int $length, int $globalOffset, int $answerCount): void
    {
        $bytes = $this->readAt($offset, $length);
        $cursor = 0;
        $expectedBucketOffset = $offset + $length;
        $total = 0;
        $previousCellCount = 0;
        while ($cursor < $length) {
            $cellCount = Binary::readU16($bytes, $cursor);
            $reserved = Binary::readU16($bytes, $cursor);
            $recordCount = Binary::readU32($bytes, $cursor);
            $bucketOffset = Binary::readU32($bytes, $cursor);
            $bucketLength = Binary::readU32($bytes, $cursor);
            $checksum = Binary::take($bytes, $cursor, 32);
            if ($reserved !== 0 || $cellCount <= $previousCellCount || $cellCount > $this->limits->maximumCellCount
                || $recordCount < 1 || $recordCount > $this->limits->maximumAnswers
                || $bucketLength < Format::BUCKET_HEADER_SIZE || $bucketLength > $this->limits->maximumBucketBytes
                || $bucketOffset !== $expectedBucketOffset || $bucketOffset > $globalOffset - $bucketLength) {
                throw new InvalidIndex('Bucket directory is duplicated, unsorted, overlapping, out of range, or over limits.');
            }
            $total = Binary::checkedAdd($total, $recordCount, $this->limits->maximumAnswers);
            $this->directory[$cellCount] = new DirectoryEntry($cellCount, $recordCount, $bucketOffset, $bucketLength, $checksum);
            $expectedBucketOffset += $bucketLength;
            $previousCellCount = $cellCount;
        }
        if ($expectedBucketOffset !== $globalOffset || $total !== $answerCount) {
            throw new InvalidIndex('Bucket directory has gaps or disagrees with the global answer count.');
        }
    }

    private function parseGlobal(int $offset, int $length, int $answerCount): IndexMetadata
    {
        $bytes = $this->readAt($offset, $length);
        $cursor = 0;
        if (Binary::take($bytes, $cursor, 4) !== Format::GLOBAL_MAGIC) {
            throw new InvalidIndex('Global mapping magic is invalid.');
        }
        $metadataLength = Binary::readU32($bytes, $cursor);
        $json = Binary::take($bytes, $cursor, $metadataLength);
        try {
            DuplicateJsonKeyGuard::assertNone($json);
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable $exception) {
            throw new InvalidIndex('Global metadata JSON is invalid.', previous: $exception);
        }
        if (!\is_array($data) || array_is_list($data)) {
            throw new InvalidIndex('Global metadata must be a JSON object.');
        }
        $metadataData = [];
        foreach ($data as $key => $value) {
            if (!\is_string($key)) {
                throw new InvalidIndex('Global metadata object keys must be strings.');
            }
            $metadataData[$key] = $value;
        }
        $metadata = IndexMetadata::fromArray($metadataData);
        $canonical = json_encode($metadata->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== $canonical || $metadata->answerCount !== $answerCount || Binary::readU32($bytes, $cursor) !== $answerCount) {
            throw new InvalidIndex('Global metadata is non-canonical or disagrees with the header.');
        }
        $previousKey = null;
        $seenLocations = [];
        for ($globalId = 0; $globalId < $answerCount; ++$globalId) {
            $keyLength = Binary::readU16($bytes, $cursor);
            $key = Binary::take($bytes, $cursor, $keyLength);
            $cellCount = Binary::readU16($bytes, $cursor);
            $ordinal = Binary::readU32($bytes, $cursor);
            $entry = $this->directory[$cellCount] ?? null;
            $location = $cellCount . ':' . $ordinal;
            if ($key === '' || preg_match('//u', $key) !== 1 || ($previousKey !== null && strcmp($previousKey, $key) >= 0)
                || $entry === null || $ordinal >= $entry->recordCount || isset($seenLocations[$location])) {
                throw new InvalidIndex('Global mapping contains invalid keys, ordering, duplicates, or bucket ordinals.');
            }
            $this->globalByKey[$key] = ['id' => $globalId, 'cellCount' => $cellCount, 'ordinal' => $ordinal];
            $this->keysByGlobalId[] = $key;
            $seenLocations[$location] = true;
            $previousKey = $key;
        }
        if ($cursor !== \strlen($bytes) || !hash_equals($metadata->stableKeyDigest, hash('sha256', implode("\n", $this->keysByGlobalId)))) {
            throw new InvalidIndex('Global mapping has trailing data or an invalid stable-key digest.');
        }

        return $metadata;
    }

    private function bucket(DirectoryEntry $entry): LoadedBucket
    {
        if (isset($this->loadedBuckets[$entry->cellCount])) {
            return $this->loadedBuckets[$entry->cellCount];
        }
        $bytes = $this->readAt($entry->offset, $entry->length);
        if (!hash_equals($entry->checksum, hash('sha256', $bytes, true))) {
            throw new InvalidIndex('Length-bucket checksum does not match its directory entry.');
        }
        $bucket = (new BucketDecoder($this->limits))->decode($bytes, $entry, $this->metadata, $this->globalByKey);
        $this->loadedBuckets[$entry->cellCount] = $bucket;

        return $bucket;
    }

    private function cellMask(LoadedBucket $bucket, int $position, PatternCell $cell): BitSet
    {
        $allowed = $cell->eligibility->allowedSymbols();
        if ($cell->symbol !== null) {
            $mask = $bucket->positionMask($position, $cell->symbol->value);
        } elseif ($allowed === null) {
            $mask = $bucket->all();
        } else {
            $mask = BitSet::empty(\count($bucket->records));
            foreach ($allowed as $symbol) {
                $mask = $mask->union($bucket->positionMask($position, $symbol->value));
            }
        }
        foreach ($cell->eligibility->excludedSymbols() as $excluded) {
            $mask = $mask->without($bucket->positionMask($position, $excluded->value));
        }

        return $mask;
    }

    private function constraintMask(LoadedBucket $bucket, CandidateConstraints $constraints): BitSet
    {
        $count = \count($bucket->records);
        $mask = $bucket->all();
        $knownDifficulty = $bucket->commonMasks[0];
        $mask = $mask->intersect(match ($constraints->unknownDifficulty) {
            UnknownValuePolicy::Include => $bucket->all(),
            UnknownValuePolicy::Exclude => $knownDifficulty,
            UnknownValuePolicy::Only => $bucket->all()->without($knownDifficulty),
        });
        if ($constraints->difficulty !== null) {
            $ordinals = [];
            foreach ($bucket->records as $ordinal => $record) {
                if ($record->difficulty !== null && $constraints->difficulty->contains(new Difficulty($record->difficulty))) {
                    $ordinals[] = $ordinal;
                }
            }
            // Unknown values remain eligible when explicitly included, matching the storage-neutral contract.
            $rangeMask = BitSet::fromOrdinals($count, $ordinals);
            if ($constraints->unknownDifficulty !== UnknownValuePolicy::Exclude) {
                $rangeMask = $rangeMask->union($bucket->all()->without($knownDifficulty));
            }
            $mask = $mask->intersect($rangeMask);
        }
        $mask = $mask->intersect($this->setMask(
            $bucket,
            1,
            array_map(static fn(AnswerClass $value): string => $value->value, $constraints->answerClasses()),
            $constraints->emptyAnswerClasses,
        ));
        $mask = $mask->intersect($this->flagMask($bucket, $constraints->properNames, 1));
        $mask = $mask->intersect($this->flagMask($bucket, $constraints->abbreviations, 4));
        $mask = $mask->intersect($this->languageMask($bucket, 2, $constraints->dialects(), $constraints->emptyDialects));
        $mask = $mask->intersect($this->languageMask($bucket, 3, $constraints->clueCoverage(), $constraints->emptyClueCoverage));
        $mask = $mask->intersect($this->setMask(
            $bucket,
            4,
            array_map(static fn(Theme $value): string => $value->value, $constraints->themes()),
            $constraints->emptyThemes,
        ));
        foreach ($constraints->excludedAnswerKeys() as $key) {
            $location = $this->globalByKey[$key->coreKey->value] ?? null;
            if ($location !== null && $location['cellCount'] === $bucket->cellCount) {
                $mask = $mask->without(BitSet::fromOrdinals($count, [$location['ordinal']]));
            }
        }

        return $mask;
    }

    /** @param list<string> $values */
    private function setMask(LoadedBucket $bucket, int $type, array $values, EmptyFilterSemantics $empty): BitSet
    {
        if ($values === []) {
            return $empty === EmptyFilterSemantics::MatchAll ? $bucket->all() : BitSet::empty(\count($bucket->records));
        }
        $mask = BitSet::empty(\count($bucket->records));
        foreach ($values as $value) {
            $mask = $mask->union($bucket->posting($type, $value));
        }

        return $mask;
    }

    /** @param list<LanguageFilter> $filters */
    private function languageMask(LoadedBucket $bucket, int $type, array $filters, EmptyFilterSemantics $empty): BitSet
    {
        if ($filters === []) {
            return $empty === EmptyFilterSemantics::MatchAll ? $bucket->all() : BitSet::empty(\count($bucket->records));
        }
        $mask = BitSet::empty(\count($bucket->records));
        foreach (array_keys($bucket->postings[$type] ?? []) as $availableValue) {
            $available = new LanguageCode($availableValue);
            foreach ($filters as $filter) {
                if ($this->languageMatcher->matches($filter->language, $available, $filter->matchingPolicy)) {
                    $mask = $mask->union($bucket->posting($type, $availableValue));
                    break;
                }
            }
        }

        return $mask;
    }

    private function flagMask(LoadedBucket $bucket, FlagConstraint $constraint, int $start): BitSet
    {
        return match ($constraint) {
            FlagConstraint::Any => $bucket->all(),
            FlagConstraint::RequireYes => $bucket->commonMasks[$start],
            FlagConstraint::RequireNo => $bucket->commonMasks[$start + 1],
            FlagConstraint::RequireKnown => $bucket->commonMasks[$start]->union($bucket->commonMasks[$start + 1]),
            FlagConstraint::RequireUnknown => $bucket->commonMasks[$start + 2],
        };
    }

    private function materialize(BucketRecord $record): AnswerRecord
    {
        $version = new StableKeyAlgorithmVersion($record->algorithmMajor);
        $key = new StableAnswerKey(new AnswerKey($record->key), $version);
        $answer = new Answer(
            $key->coreKey,
            array_map(static fn(string $cell): CellSymbol => new CellSymbol($cell), $record->cells),
            $record->displayText,
            $this->domainLimits,
        );
        $profile = new AnswerProfile(
            $record->difficulty === null ? null : new Difficulty($record->difficulty),
            array_map(static fn(string $value): AnswerClass => new AnswerClass($value), $record->answerClasses),
            $record->properName,
            $record->abbreviation,
            array_map(static fn(string $value): LanguageCode => new LanguageCode($value), $record->dialects),
            array_map(static fn(string $value): LanguageCode => new LanguageCode($value), $record->clueCoverage),
            array_map(static fn(string $value): Theme => new Theme($value), $record->themes),
            $record->rank,
        );

        return new AnswerRecord(
            $key,
            $answer,
            new LexemeKey($record->lexemeKey, $version),
            array_map(static fn(string $sense): StableSenseKey => new StableSenseKey(new SenseKey($sense), $version), $record->senseKeys),
            $profile,
        );
    }

    /**
     * @param list<int> $ordinals
     * @return list<int>
     */
    private function selectTopOrdinals(LoadedBucket $bucket, array $ordinals, CandidateOrdering $ordering, int $limit): array
    {
        $records = $bucket->records;
        $total = \count($ordinals);

        if ($limit >= $total || $limit * 2 >= $total) {
            usort(
                $ordinals,
                static fn(int $left, int $right): int => self::compareBucketRecords($records[$left], $records[$right], $ordering),
            );

            return $limit >= $total ? $ordinals : \array_slice($ordinals, 0, $limit);
        }

        // Maintain a bounded max-heap of size $limit where index 0 is the worst of the top-K.
        /** @var list<int> $heap */
        $heap = \array_slice($ordinals, 0, $limit);
        for ($i = intdiv($limit, 2) - 1; $i >= 0; --$i) {
            self::siftDownWorst($heap, $i, $limit, $records, $ordering);
        }

        for ($i = $limit; $i < $total; ++$i) {
            $candidate = $ordinals[$i];
            if (self::compareBucketRecords($records[$candidate], $records[$heap[0]], $ordering) < 0) {
                $heap[0] = $candidate;
                self::siftDownWorst($heap, 0, $limit, $records, $ordering);
            }
        }

        usort(
            $heap,
            static fn(int $left, int $right): int => self::compareBucketRecords($records[$left], $records[$right], $ordering),
        );

        return $heap;
    }

    /**
     * @param array<int, int> $heap
     * @param list<BucketRecord> $records
     */
    private static function siftDownWorst(array &$heap, int $index, int $size, array $records, CandidateOrdering $ordering): void
    {
        while (true) {
            $left = ($index * 2) + 1;
            $right = $left + 1;
            $worst = $index;

            if ($left < $size && self::compareBucketRecords($records[$heap[$left]], $records[$heap[$worst]], $ordering) > 0) {
                $worst = $left;
            }
            if ($right < $size && self::compareBucketRecords($records[$heap[$right]], $records[$heap[$worst]], $ordering) > 0) {
                $worst = $right;
            }
            if ($worst === $index) {
                return;
            }

            $swap = $heap[$index];
            $heap[$index] = $heap[$worst];
            $heap[$worst] = $swap;
            $index = $worst;
        }
    }

    private static function compareBucketRecords(BucketRecord $left, BucketRecord $right, CandidateOrdering $ordering): int
    {
        if ($ordering === CandidateOrdering::RankDescending) {
            $comparison = $right->rank <=> $left->rank;
            if ($comparison !== 0) {
                return $comparison;
            }
            $comparison = ($left->difficulty ?? 101) <=> ($right->difficulty ?? 101);
            if ($comparison !== 0) {
                return $comparison;
            }
        } elseif ($ordering === CandidateOrdering::DifficultyAscending) {
            $comparison = ($left->difficulty ?? 101) <=> ($right->difficulty ?? 101);
            if ($comparison !== 0) {
                return $comparison;
            }
            $comparison = $right->rank <=> $left->rank;
            if ($comparison !== 0) {
                return $comparison;
            }
        }

        return $left->key <=> $right->key;
    }

    private function readAt(int $offset, int $length): string
    {
        if ($offset < 0 || $length < 0 || fseek($this->handle, $offset) !== 0) {
            throw new InvalidIndex('Index stream contains an invalid seek.');
        }
        $bytes = '';
        while (\strlen($bytes) < $length) {
            $chunk = fread($this->handle, max(1, $length - \strlen($bytes)));
            if ($chunk === false || $chunk === '') {
                throw new InvalidIndex('Index stream is truncated.');
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }
}
