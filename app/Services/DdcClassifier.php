<?php

namespace App\Services;

class DdcClassifier
{
    private const array LABELS = [
        '000' => 'Ilmu Komputer, Pengetahuan, Sistem',
        '100' => 'Filsafat',
        '200' => 'Mitologi Keagamaan, Teologi Sosial',
        '300' => 'Sosiologi dan Antropologi',
        '400' => 'Bahasa',
        '500' => 'Sains',
        '600' => 'Teknologi, Ilmu Terapan',
        '700' => 'Kesenian',
        '800' => 'Kesusastraan dan Retorika',
        '900' => 'Sejarah Umum',
    ];

    private const array KEYWORDS = [
        '000' => [
            'komputer', 'computer', 'pemrograman', 'programming', 'software', 'perangkat lunak',
            'data', 'database', 'informasi', 'information', 'internet', 'jaringan', 'network',
            'perpustakaan', 'library', 'ensiklopedia', 'encyclopedia', 'jurnalisme', 'journalism',
            'media', 'sistem informasi', 'kecerdasan buatan', 'artificial intelligence', 'coding',
            'web', 'keamanan siber', 'cyber security', 'algoritma', 'algorithm',
        ],
        '100' => [
            'filsafat', 'philosophy', 'psikologi', 'psychology', 'etika', 'ethics', 'logika', 'logic',
            'metafisika', 'metaphysics', 'epistemologi', 'epistemology', 'parapsikologi', 'okultisme',
            'occult', 'pengembangan diri', 'self help', 'motivasi', 'motivation', 'karakter', 'character',
            'mindfulness', 'kebijaksanaan', 'wisdom', 'berpikir', 'thinking',
        ],
        '200' => [
            'agama', 'religion', 'islam', 'muslim', 'kristen', 'christian', 'katolik', 'catholic',
            'protestan', 'protestant', 'hindu', 'buddha', 'buddhism', 'teologi', 'theology', 'ibadah',
            'worship', 'doa', 'prayer', 'hadis', 'hadith', 'quran', 'alquran', 'injil', 'bible',
            'tafsir', 'syariah', 'sharia', 'fiqih', 'fikih', 'spiritual', 'spiritualitas', 'mitologi',
            'mythology', 'kepercayaan', 'iman', 'faith',
        ],
        '300' => [
            'sosiologi', 'sociology', 'antropologi', 'anthropology', 'ekonomi', 'economics', 'bisnis',
            'business', 'manajemen', 'management', 'hukum', 'law', 'pendidikan', 'education', 'politik',
            'politics', 'pemerintahan', 'government', 'sosial', 'social', 'masyarakat', 'community',
            'budaya', 'culture', 'kebijakan', 'policy', 'administrasi', 'keuangan', 'finance', 'akuntansi',
            'accounting', 'pemasaran', 'marketing', 'kewirausahaan', 'entrepreneurship', 'gender',
            'hubungan internasional', 'international relations',
        ],
        '400' => [
            'bahasa', 'language', 'linguistik', 'linguistics', 'kamus', 'dictionary', 'tata bahasa',
            'grammar', 'kosakata', 'vocabulary', 'penerjemahan', 'translation', 'ejaan', 'spelling',
            'semantik', 'pragmatik', 'fonetik', 'bahasa indonesia', 'bahasa inggris', 'english',
            'komunikasi', 'communication',
        ],
        '500' => [
            'sains', 'science', 'matematika', 'mathematics', 'matematik', 'fisika', 'physics', 'kimia',
            'chemistry', 'biologi', 'biology', 'astronomi', 'astronomy', 'geologi', 'geology', 'ekologi',
            'ecology', 'lingkungan', 'environment', 'alam', 'nature', 'tumbuhan', 'botani', 'botany',
            'hewan', 'zoologi', 'zoology', 'genetika', 'genetics', 'statistik', 'statistics', 'kalkulus',
            'calculus', 'aljabar', 'algebra', 'geometri', 'geometry',
        ],
        '600' => [
            'teknologi', 'technology', 'teknik', 'engineering', 'kedokteran', 'medicine', 'medis',
            'medical', 'kesehatan', 'health', 'keperawatan', 'nursing', 'farmasi', 'pharmacy', 'pertanian',
            'agriculture', 'peternakan', 'farming', 'memasak', 'masakan', 'cooking', 'cookbook', 'resep', 'recipe',
            'kuliner', 'culinary', 'mesin', 'machine', 'elektronika', 'electronics', 'listrik',
            'electrical', 'otomotif', 'automotive', 'manufaktur', 'manufacturing', 'industri', 'industry',
            'konstruksi', 'construction', 'gizi', 'nutrition', 'kebidanan', 'midwifery',
        ],
        '700' => [
            'seni', 'art', 'seni rupa', 'fine art', 'musik', 'music', 'tari', 'dance', 'teater', 'theater',
            'film', 'movie', 'sinema', 'cinema', 'fotografi', 'photography', 'olahraga', 'sports', 'sport',
            'sepak bola', 'football', 'soccer', 'basket', 'basketball', 'voli', 'badminton', 'bulu tangkis',
            'atletik', 'athletics', 'hobi', 'hobby', 'kerajinan', 'craft', 'desain', 'design', 'grafis',
            'graphic design', 'lukisan', 'painting', 'patung', 'sculpture', 'kaligrafi', 'calligraphy',
            'permainan', 'game', 'rekreasi', 'recreation',
        ],
        '800' => [
            'sastra', 'literature', 'novel', 'roman', 'fiksi', 'fiction', 'cerpen', 'short story', 'puisi',
            'poetry', 'pantun', 'drama', 'prosa', 'kritik sastra', 'literary criticism', 'retorika',
            'rhetoric', 'esai', 'essay', 'komik', 'comic', 'manga', 'dongeng', 'fairy tale', 'legenda',
            'legend', 'cerita rakyat', 'folklore', 'antologi', 'anthology', 'kumpulan cerita',
        ],
        '900' => [
            'sejarah', 'history', 'geografi', 'geography', 'biografi', 'biography', 'autobiografi',
            'autobiography', 'arkeologi', 'archaeology', 'perjalanan', 'travel', 'wisata', 'tourism',
            'peta', 'map', 'atlas', 'kronologi', 'chronology', 'peradaban', 'civilization', 'kerajaan',
            'kingdom', 'peperangan', 'war', 'tokoh', 'sejarah indonesia', 'sejarah dunia', 'world history',
        ],
    ];

    /**
     * @param  array<int, string>  $subjects
     * @return array{code: string, label: string, confidence: float, source: string, matches: array<int, string>}|null
     */
    public function suggest(
        ?string $title = null,
        ?string $authors = null,
        ?string $synopsis = null,
        array $subjects = [],
        ?string $providerDdc = null,
    ): ?array {
        $providerCode = $this->normalizeDdcCode($providerDdc);

        if ($providerCode !== null) {
            return [
                'code' => $providerCode,
                'label' => self::LABELS[$providerCode],
                'confidence' => 0.95,
                'source' => 'provider_ddc',
                'matches' => [],
            ];
        }

        $sources = [
            ['text' => $this->normalize(implode(' ', $subjects)), 'weight' => 6.0],
            ['text' => $this->normalize((string) $title), 'weight' => 5.0],
            ['text' => $this->normalize((string) $synopsis), 'weight' => 2.0],
            ['text' => $this->normalize((string) $authors), 'weight' => 1.0],
        ];

        $scores = [];
        $matches = [];

        foreach (self::KEYWORDS as $code => $keywords) {
            foreach ($keywords as $keyword) {
                foreach ($sources as $source) {
                    if ($source['text'] === '' || ! str_contains($source['text'], $keyword)) {
                        continue;
                    }

                    $scores[$code] = ($scores[$code] ?? 0) + $source['weight'];
                    $matches[$code][] = $keyword;
                }
            }
        }

        if ($scores === []) {
            return null;
        }

        arsort($scores);

        $code = (string) array_key_first($scores);
        $topScore = $scores[$code];
        $secondScore = array_values($scores)[1] ?? 0;

        if ($topScore < 2 || $topScore === $secondScore) {
            return null;
        }

        $margin = $topScore - $secondScore;
        $confidence = min(0.9, 0.35 + ($topScore * 0.06) + ($margin * 0.05));

        return [
            'code' => $code,
            'label' => self::LABELS[$code],
            'confidence' => round($confidence, 2),
            'source' => 'keyword',
            'matches' => array_values(array_unique($matches[$code] ?? [])),
        ];
    }

    private function normalizeDdcCode(?string $ddc): ?string
    {
        if ($ddc === null || preg_match('/(\d{3})/', $ddc, $matches) !== 1) {
            return null;
        }

        $code = $matches[1][0].'00';

        return array_key_exists($code, self::LABELS) ? $code : null;
    }

    private function normalize(string $text): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\pL\pN]+/u', ' ', $text) ?? '';
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';

        return trim($text);
    }
}
