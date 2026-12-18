<?php

declare(strict_types=1);

namespace App\ExchangeRate\FloatRates;

use Symfony\Component\Serializer\Exception\ExceptionInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class FloatRatesParser
{
    public function __construct(
        private DenormalizerInterface $denormalizer,
        private ValidatorInterface $validator,
    ) {
    }

    public function parse(string $sourceCode, string $body): FloatRatesParseResult
    {
        if (1 !== preg_match('/\A[A-Z]{3}\z/', $sourceCode)) {
            return new FloatRatesParseResult([], ['Invalid source currency code.']);
        }

        if (!json_validate($body)) {
            return new FloatRatesParseResult([], ['Invalid JSON.']);
        }

        // Quote bare rate tokens before PHP can round them to floats. Validate first so quoting cannot repair malformed JSON.
        $json = preg_replace('/"(?:rate|inverseRate)"\s*:\s*\K[-+0-9.eE]+/', '"$0"', $body);
        $entries = json_decode($json ?? '', true);
        if (!\is_array($entries) || array_is_list($entries)) {
            return new FloatRatesParseResult([], ['Expected a non-empty object keyed by target currency.']);
        }

        $observations = $errors = [];
        foreach ($entries as $key => $data) {
            $observation = $this->parseEntry($sourceCode, (string) $key, $data);
            if (!$observation instanceof FloatRatesObservation) {
                $errors[] = \sprintf('Invalid observation for %s/%s.', $sourceCode, $key);
            } else {
                $observations[] = $observation;
            }
        }

        return new FloatRatesParseResult($observations, $errors);
    }

    private function parseEntry(string $sourceCode, string $key, mixed $data): ?FloatRatesObservation
    {
        if (!\is_array($data)) {
            return null;
        }

        try {
            $entry = $this->denormalizer->denormalize($data, FloatRatesEntry::class, 'json');
        } catch (ExceptionInterface) {
            return null;
        }

        if (0 !== $this->validator->validate($entry)->count()
            || $sourceCode === $entry->code
            || $key !== strtolower($entry->code)
            || (\array_key_exists('alphaCode', $data) && $data['alphaCode'] !== $entry->code)) {
            return null;
        }

        $publishedAt = \DateTimeImmutable::createFromFormat(FloatRatesEntry::DATE_FORMAT, $entry->date, new \DateTimeZone('UTC'));
        // PHP moves the date forward if the weekday does not match.
        if (false === $publishedAt || $publishedAt->format(FloatRatesEntry::DATE_FORMAT) !== $entry->date) {
            return null;
        }

        return new FloatRatesObservation($sourceCode, $entry->code, $entry->name, $entry->rate, $entry->inverseRate, $publishedAt);
    }
}
