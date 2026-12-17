<?php

namespace App\Services;

class OcrTextParser
{
    /**
     * @return array{title: string|null, subtitle: string|null, authors: array<int, string>, publisher: string|null, confidence: float, ocr_text: string}
     */
    public function parse(string $ocrText): array
    {
        $lines = collect(preg_split('/\R/', $ocrText) ?: [])
            ->map(fn (string $line): string => trim($line))
            ->filter(fn (string $line): bool => $line !== '' && ! $this->isIsbnLine($line))
            ->values();

        $titleStart = $lines->search(fn (string $line): bool => $this->isTitleLikeLine($line));
        $titleLines = $titleStart === false
            ? collect()
            : $lines->slice($titleStart)->takeWhile(fn (string $line): bool => $this->isTitleLikeLine($line))->values();
        $titleBlockCount = $titleLines->count();

        $prefix = null;
        $publisher = null;

        while ($titleLines->count() >= 2 && mb_strlen($titleLines->first()) <= 4) {
            $publisher = $titleLines->shift();
        }

        if ($titleLines->count() >= 3 && str($titleLines->first())->contains(' ') === false) {
            $prefix = $titleLines->shift();
        }

        $authors = $titleStart === false
            ? []
            : $lines->slice(0, $titleStart)
                ->flatMap(fn (string $line): array => $this->splitAuthors($line))
                ->map(fn (string $author): string => trim($author))
                ->filter()
                ->values()
                ->all();

        $subtitleLines = $titleStart === false
            ? collect()
            : $lines->slice($titleStart + $titleBlockCount)->values();

        return [
            'title' => $titleLines->map(fn (string $line): string => str($line)->title()->toString())->implode(' ') ?: null,
            'subtitle' => collect([$prefix ? str($prefix)->title()->toString() : null])
                ->merge($subtitleLines)
                ->filter()
                ->implode(' ') ?: null,
            'authors' => $authors,
            'publisher' => $publisher,
            'confidence' => 0.95,
            'ocr_text' => $ocrText,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function splitAuthors(string $line): array
    {
        return preg_split('/\s*&\s*|\s*;\s*|\s+dan\s+/iu', $line) ?: [];
    }

    private function isIsbnLine(string $line): bool
    {
        return preg_match('/^(?:ISBN[\s:-]*)?[\d-]{10,17}[Xx]?$/u', $line) === 1;
    }

    private function isTitleLikeLine(string $line): bool
    {
        return $line === mb_strtoupper($line) && preg_match('/\pL/u', $line) === 1;
    }
}
