<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Compilation;

use Crosseno\Lexicon\Record\AnswerRecord;
use Crosseno\LexiconIndex\Exception\IndexWriteFailed;
use Crosseno\LexiconIndex\IndexMetadata;
use Crosseno\LexiconIndex\Internal\Binary;
use Crosseno\LexiconIndex\Internal\Format;

final readonly class IndexWriter
{
    public function __construct(private BucketEncoder $bucketEncoder = new BucketEncoder()) {}

    /** @param iterable<AnswerRecord> $records */
    public function write(iterable $records, IndexMetadata $metadata, string $path): void
    {
        $records = \is_array($records) ? array_values($records) : iterator_to_array($records, false);
        foreach ($records as $record) {
            if (!$record instanceof AnswerRecord) {
                throw new IndexWriteFailed('Index writer input must contain AnswerRecord values only.');
            }
        }
        usort($records, static fn(AnswerRecord $left, AnswerRecord $right): int => $left->key->coreKey->value <=> $right->key->coreKey->value);
        $globalIds = [];
        foreach ($records as $globalId => $record) {
            $key = $record->key->coreKey->value;
            if (isset($globalIds[$key])) {
                throw new IndexWriteFailed('Index writer input contains duplicate stable answer keys.');
            }
            if ($record->key->algorithmVersion->major !== $metadata->stableKeyAlgorithmMajor) {
                throw new IndexWriteFailed('A record uses a stable-key algorithm incompatible with the index metadata.');
            }
            $globalIds[$key] = $globalId;
        }
        $digest = hash('sha256', implode("\n", array_keys($globalIds)));
        if ($metadata->answerCount !== \count($records) || !hash_equals($metadata->stableKeyDigest, $digest)) {
            throw new IndexWriteFailed('Index metadata answer count or stable-key digest does not match writer input.');
        }

        /** @var array<int, list<AnswerRecord>> $buckets */
        $buckets = [];
        foreach ($records as $record) {
            $buckets[$record->answer->length()][] = $record;
        }
        ksort($buckets, SORT_NUMERIC);
        if (\count($buckets) > 0xffff) {
            throw new IndexWriteFailed('Index contains more than 65,535 length buckets.');
        }

        $directoryLength = \count($buckets) * Format::DIRECTORY_ENTRY_SIZE;
        $nextOffset = Format::HEADER_SIZE + $directoryLength;
        $directory = '';
        $bucketBytes = '';
        $bucketOrdinals = [];
        foreach ($buckets as $cellCount => $bucketRecords) {
            if ($bucketRecords === []) {
                throw new \LogicException('Grouped length buckets cannot be empty.');
            }
            $encoded = $this->bucketEncoder->encode($cellCount, $bucketRecords, $globalIds);
            $directory .= Binary::u16($cellCount) . Binary::u16(0)
                . Binary::u32(\count($bucketRecords))
                . Binary::u32($nextOffset)
                . Binary::u32(\strlen($encoded))
                . hash('sha256', $encoded, true);
            foreach ($bucketRecords as $ordinal => $record) {
                $bucketOrdinals[$record->key->coreKey->value] = [$cellCount, $ordinal];
            }
            $bucketBytes .= $encoded;
            $nextOffset += \strlen($encoded);
        }

        $metadataJson = json_encode($metadata->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $global = Format::GLOBAL_MAGIC . Binary::u32(\strlen($metadataJson)) . $metadataJson . Binary::u32(\count($records));
        foreach ($records as $record) {
            $key = $record->key->coreKey->value;
            [$cellCount, $ordinal] = $bucketOrdinals[$key];
            $global .= Binary::u16(\strlen($key)) . $key . Binary::u16($cellCount) . Binary::u32($ordinal);
        }
        $globalOffset = $nextOffset;
        $payloadEnd = $globalOffset + \strlen($global);
        if ($payloadEnd > 0xffffffff) {
            throw new IndexWriteFailed('V1 index artifacts cannot exceed 4 GiB.');
        }

        $header = Format::MAGIC
            . Binary::u16(Format::MAJOR)
            . Binary::u16(Format::MINOR)
            . Binary::u8(Format::ENDIAN_LITTLE)
            . Binary::u8(Format::CHECKSUM_SHA256)
            . Binary::u8(Format::COMPRESSION_NONE)
            . Binary::u8(0)
            . Binary::u32(Format::HEADER_SIZE)
            . Binary::u32(\count($buckets))
            . Binary::u32(\count($records))
            . Binary::u32(Format::HEADER_SIZE)
            . Binary::u32($directoryLength)
            . Binary::u32($globalOffset)
            . Binary::u32(\strlen($global))
            . Binary::u32($payloadEnd)
            . Binary::u32($buckets === [] ? 0 : max(array_keys($buckets)))
            . Binary::u32(0)
            . Binary::u32(0)
            . Binary::u32(0);
        $payload = $header . $directory . $bucketBytes . $global;
        $this->publish($path, $payload . hash('sha256', $payload, true));
    }

    private function publish(string $path, string $bytes): void
    {
        $directory = \dirname($path);
        if (!is_dir($directory) || is_link($directory)) {
            throw new IndexWriteFailed('Index destination parent must be an existing non-symlink directory.');
        }
        $temporary = tempnam($directory, '.solver-');
        if ($temporary === false) {
            throw new IndexWriteFailed('Could not create a temporary index file.');
        }
        try {
            $written = file_put_contents($temporary, $bytes, LOCK_EX);
            if ($written !== \strlen($bytes) || !rename($temporary, $path)) {
                throw new IndexWriteFailed('Could not atomically publish the index artifact.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
