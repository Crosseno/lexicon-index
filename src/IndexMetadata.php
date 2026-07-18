<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex;

use Crosseno\LexiconIndex\Exception\InvalidIndex;

final readonly class IndexMetadata
{
    public function __construct(
        public string $packId,
        public string $dataVersion,
        public string $tokenizationProfileId,
        public int $stableKeyAlgorithmMajor,
        public int $answerCount,
        public string $stableKeyDigest,
        public string $ordinalSpaceId,
    ) {
        foreach ([$packId, $dataVersion, $tokenizationProfileId, $ordinalSpaceId] as $value) {
            if ($value === '' || \strlen($value) > 255 || preg_match('//u', $value) !== 1) {
                throw new InvalidIndex('Index metadata strings must be non-empty UTF-8 values of at most 255 bytes.');
            }
        }
        if ($stableKeyAlgorithmMajor < 1 || $stableKeyAlgorithmMajor > 255 || $answerCount < 0) {
            throw new InvalidIndex('Index metadata contains an invalid version or answer count.');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $stableKeyDigest) !== 1) {
            throw new InvalidIndex('Stable-key digest must be a lowercase SHA-256 digest.');
        }
    }

    /** @return array{answerCount: int, dataVersion: string, ordinalSpaceId: string, packId: string, stableKeyAlgorithmMajor: int, stableKeyDigest: string, tokenizationProfileId: string} */
    public function toArray(): array
    {
        return [
            'answerCount' => $this->answerCount,
            'dataVersion' => $this->dataVersion,
            'ordinalSpaceId' => $this->ordinalSpaceId,
            'packId' => $this->packId,
            'stableKeyAlgorithmMajor' => $this->stableKeyAlgorithmMajor,
            'stableKeyDigest' => $this->stableKeyDigest,
            'tokenizationProfileId' => $this->tokenizationProfileId,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $keys = array_keys($data);
        sort($keys);
        $expected = ['answerCount', 'dataVersion', 'ordinalSpaceId', 'packId', 'stableKeyAlgorithmMajor', 'stableKeyDigest', 'tokenizationProfileId'];
        sort($expected);
        if ($keys !== $expected) {
            throw new InvalidIndex('Index metadata contains missing or unknown fields.');
        }
        foreach (['dataVersion', 'ordinalSpaceId', 'packId', 'stableKeyDigest', 'tokenizationProfileId'] as $key) {
            if (!\is_string($data[$key])) {
                throw new InvalidIndex('Index metadata field types are invalid.');
            }
        }
        if (!\is_int($data['answerCount']) || !\is_int($data['stableKeyAlgorithmMajor'])) {
            throw new InvalidIndex('Index metadata numeric field types are invalid.');
        }

        return new self(
            $data['packId'],
            $data['dataVersion'],
            $data['tokenizationProfileId'],
            $data['stableKeyAlgorithmMajor'],
            $data['answerCount'],
            $data['stableKeyDigest'],
            $data['ordinalSpaceId'],
        );
    }
}
