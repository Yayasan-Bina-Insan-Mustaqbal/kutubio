<?php

namespace Tests\Unit;

use App\Services\DdcClassifier;
use Tests\TestCase;

class DdcClassifierTest extends TestCase
{
    public function test_it_classifies_computer_titles_into_000(): void
    {
        $suggestion = (new DdcClassifier)->suggest('Belajar Pemrograman Python', 'Budi Santoso');

        $this->assertNotNull($suggestion);
        $this->assertSame('000', $suggestion['code']);
        $this->assertSame('keyword', $suggestion['source']);
        $this->assertGreaterThan(0.5, $suggestion['confidence']);
    }

    public function test_it_classifies_history_titles_into_900(): void
    {
        $suggestion = (new DdcClassifier)->suggest('Sejarah Indonesia Modern', 'Anonim');

        $this->assertNotNull($suggestion);
        $this->assertSame('900', $suggestion['code']);
    }

    public function test_it_classifies_cooking_titles_into_600(): void
    {
        $suggestion = (new DdcClassifier)->suggest('Resep Masakan Nusantara', 'Ibu Siti');

        $this->assertNotNull($suggestion);
        $this->assertSame('600', $suggestion['code']);
    }

    public function test_it_prefers_provider_ddc_when_available(): void
    {
        $suggestion = (new DdcClassifier)->suggest('Buku Tanpa Kata Kunci', null, null, [], '297.1');

        $this->assertNotNull($suggestion);
        $this->assertSame('200', $suggestion['code']);
        $this->assertSame('provider_ddc', $suggestion['source']);
        $this->assertSame(0.95, $suggestion['confidence']);
    }

    public function test_it_uses_provider_subjects(): void
    {
        $suggestion = (new DdcClassifier)->suggest('Judul Netral', null, null, ['Cooking']);

        $this->assertNotNull($suggestion);
        $this->assertSame('600', $suggestion['code']);
    }

    public function test_it_returns_null_for_ambiguous_ties(): void
    {
        $suggestion = (new DdcClassifier)->suggest('Sejarah Politik Indonesia', null);

        $this->assertNull($suggestion);
    }
}
