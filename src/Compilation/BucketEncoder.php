<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Compilation;

use Crosseno\Lexicon\Candidate\TriStateFlag;
use Crosseno\Lexicon\Record\AnswerRecord;
use Crosseno\LexiconIndex\Exception\IndexWriteFailed;
use Crosseno\LexiconIndex\Internal\Binary;
use Crosseno\LexiconIndex\Internal\BitSet;
use Crosseno\LexiconIndex\Internal\Format;
use Crosseno\LexiconIndex\Internal\StringPoolBuilder;

/** @internal */
final class BucketEncoder
{
    /**
     * @param non-empty-list<AnswerRecord> $records Stable-key sorted records.
     * @param array<string, int> $globalIds
     */
    public function encode(int $cellCount, array $records, array $globalIds): string
    {
        $pool = new StringPoolBuilder();
        $symbols = [];
        $postings = [];
        foreach ($records as $ordinal => $record) {
            foreach ([$record->key->coreKey->value, $record->answer->displayText, $record->lexemeKey->value] as $value) {
                $pool->add($value);
            }
            foreach ($record->senseKeys() as $sense) {
                $pool->add($sense->coreKey->value);
            }
            foreach ($record->answer->cells() as $cell) {
                $pool->add($cell->value);
                $symbols[$cell->value] = true;
            }
            foreach ($record->profile->answerClasses() as $value) {
                $pool->add($value->value);
                $postings[Format::POSTING_ANSWER_CLASS][$value->value][] = $ordinal;
            }
            foreach ($record->profile->dialects() as $value) {
                $pool->add($value->value);
                $postings[Format::POSTING_DIALECT][$value->value][] = $ordinal;
            }
            foreach ($record->profile->clueCoverage() as $value) {
                $pool->add($value->value);
                $postings[Format::POSTING_CLUE_COVERAGE][$value->value][] = $ordinal;
            }
            foreach ($record->profile->themes() as $value) {
                $pool->add($value->value);
                $postings[Format::POSTING_THEME][$value->value][] = $ordinal;
            }
        }
        $textPool = $pool->build();
        $symbolValues = array_keys($symbols);
        sort($symbolValues, SORT_STRING);
        if (\count($symbolValues) > 0xffff) {
            throw new IndexWriteFailed('A length bucket contains more than 65,535 symbols.');
        }
        $symbolIds = array_flip($symbolValues);
        $symbolSection = '';
        foreach ($symbolValues as $symbol) {
            $symbolSection .= Binary::u32($pool->offset($symbol));
        }

        $recordSection = '';
        foreach ($records as $record) {
            $difficulty = $record->profile->difficulty === null ? 255 : $record->profile->difficulty->value;
            $recordSection .= Binary::u32($globalIds[$record->key->coreKey->value])
                . Binary::u32($pool->offset($record->key->coreKey->value))
                . Binary::u32($pool->offset($record->answer->displayText))
                . Binary::u32($pool->offset($record->lexemeKey->value))
                . Binary::u8($difficulty)
                . Binary::u8(self::flag($record->profile->properName))
                . Binary::u8(self::flag($record->profile->abbreviation))
                . Binary::u8($record->key->algorithmVersion->major)
                . Binary::i32($record->profile->rank)
                . Binary::u16(\count($record->senseKeys()))
                . Binary::u16(0);
            foreach ($record->answer->cells() as $cell) {
                /** @var int $symbolId */
                $symbolId = $symbolIds[$cell->value];
                $recordSection .= Binary::u16($symbolId);
            }
            foreach ($record->senseKeys() as $sense) {
                $recordSection .= Binary::u32($pool->offset($sense->coreKey->value));
            }
        }

        $recordCount = \count($records);
        $positionMasks = '';
        foreach (range(0, $cellCount - 1) as $position) {
            foreach ($symbolValues as $symbol) {
                $ordinals = [];
                foreach ($records as $ordinal => $record) {
                    if ($record->answer->cells()[$position]->value === $symbol) {
                        $ordinals[] = $ordinal;
                    }
                }
                $positionMasks .= BitSet::fromOrdinals($recordCount, $ordinals)->bytes();
            }
        }

        $commonOrdinals = [[], [], [], [], [], [], []];
        foreach ($records as $ordinal => $record) {
            if ($record->profile->difficulty !== null) {
                $commonOrdinals[0][] = $ordinal;
            }
            $commonOrdinals[1 + self::flag($record->profile->properName)][] = $ordinal;
            $commonOrdinals[4 + self::flag($record->profile->abbreviation)][] = $ordinal;
        }
        $commonMasks = '';
        foreach ($commonOrdinals as $ordinals) {
            $commonMasks .= BitSet::fromOrdinals($recordCount, $ordinals)->bytes();
        }

        $postingEntries = [];
        ksort($postings, SORT_NUMERIC);
        foreach ($postings as $type => $values) {
            ksort($values, SORT_STRING);
            foreach ($values as $value => $ordinals) {
                $postingEntries[] = Binary::u8($type) . "\0\0\0"
                    . Binary::u32($pool->offset($value))
                    . BitSet::fromOrdinals($recordCount, $ordinals)->bytes();
            }
        }
        $postingSection = Binary::u32(\count($postingEntries)) . implode('', $postingEntries);

        return $this->assemble($cellCount, $recordCount, \count($symbolValues), [
            Format::SECTION_TEXT_POOL => $textPool,
            Format::SECTION_SYMBOLS => $symbolSection,
            Format::SECTION_RECORDS => $recordSection,
            Format::SECTION_POSITION_MASKS => $positionMasks,
            Format::SECTION_COMMON_MASKS => $commonMasks,
            Format::SECTION_POSTINGS => $postingSection,
        ]);
    }

    /** @param array<int, string> $sections */
    private function assemble(int $cellCount, int $recordCount, int $symbolCount, array $sections): string
    {
        $offset = Format::BUCKET_HEADER_SIZE;
        $directory = '';
        $body = '';
        foreach ($sections as $id => $section) {
            $padding = (4 - ($offset % 4)) % 4;
            $body .= str_repeat("\0", $padding);
            $offset += $padding;
            $directory .= Binary::u16($id) . Binary::u16(0) . Binary::u32($offset) . Binary::u32(\strlen($section));
            $body .= $section;
            $offset += \strlen($section);
        }

        return Format::BUCKET_MAGIC
            . Binary::u16($cellCount)
            . Binary::u16(Format::BUCKET_SECTION_COUNT)
            . Binary::u32($recordCount)
            . Binary::u32($symbolCount)
            . $directory
            . $body;
    }

    private static function flag(TriStateFlag $flag): int
    {
        return match ($flag) {
            TriStateFlag::Yes => 0,
            TriStateFlag::No => 1,
            TriStateFlag::Unknown => 2,
        };
    }
}
