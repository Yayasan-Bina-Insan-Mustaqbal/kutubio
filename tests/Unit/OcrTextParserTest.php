<?php

namespace Tests\Unit;

use App\Services\OcrTextParser;
use Tests\TestCase;

class OcrTextParserTest extends TestCase
{
    public function test_it_parses_book_cover_text_into_bibliographic_fields(): void
    {
        $metadata = (new OcrTextParser)->parse(
            "Abdul Kholiq & Bayu Issetyadi\nHUD\nMENUMBUHKAN\nKESADARAN\nBERAMAL\nTelaah dan Panduan Penumbuhan\nKesadaran Beramal Merujuk Pola\nPendidikan Nabawiyyah",
        );

        $this->assertSame('Kesadaran Beramal', $metadata['title']);
        $this->assertStringStartsWith('Menumbuhkan', $metadata['subtitle']);
        $this->assertSame(['Abdul Kholiq', 'Bayu Issetyadi'], $metadata['authors']);
        $this->assertSame('HUD', $metadata['publisher']);
    }

    public function test_it_ignores_isbn_lines_and_splits_author_separators(): void
    {
        $metadata = (new OcrTextParser)->parse(
            "Budi Santoso dan Siti Aminah\nISBN 978-602-1234-56-7\nPANDUAN BELAJAR LARAVEL\nEdisi Kedua",
        );

        $this->assertSame('Panduan Belajar Laravel', $metadata['title']);
        $this->assertSame(['Budi Santoso', 'Siti Aminah'], $metadata['authors']);
        $this->assertSame('Edisi Kedua', $metadata['subtitle']);
        $this->assertStringNotContainsString('978', (string) $metadata['title']);
    }
}
