<?php

namespace App\Filament\Pages;

use App\Enums\BookCopyStatus;
use App\Filament\Resources\Books\BookResource;
use App\Models\Book;
use App\Models\Category;
use App\Services\BookCoverStorage;
use App\Services\DdcClassifier;
use BackedEnum;
use Exception;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use UnitEnum;

class CaptureBook extends Page
{
    use WithFileUploads;

    private const array OCR_TARGET_FIELDS = [
        'bookTitle' => 'Judul',
        'bookSubtitle' => 'Subtitle',
        'bookAuthors' => 'Author',
        'bookPublisher' => 'Penerbit',
    ];

    protected string $view = 'filament.pages.capture-book';

    protected Width|string|null $maxContentWidth = Width::Full;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCamera;

    protected static string|UnitEnum|null $navigationGroup = 'Intake';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Capture Book';

    protected static ?string $title = 'Capture Book';

    public ?string $isbnBarcodeValue = null;

    public ?string $bookTitle = null;

    public ?string $bookSubtitle = null;

    public ?string $bookSynopsis = null;

    public ?string $bookAuthors = null;

    public string $authorNameStyle = 'local';

    public ?int $categoryId = null;

    public ?string $categorySearch = null;

    public ?string $categorySuggestionMessage = null;

    public ?string $bookPublisher = null;

    public ?int $bookPageCount = null;

    public ?int $matchedBookId = null;

    public array $metadataRefreshDraft = [];

    public ?string $metadataRefreshMessage = null;

    public bool $metadataRefreshAvailable = false;

    public mixed $coverDraft = null;

    public ?string $coverDraftPreviewUrl = null;

    public ?string $coverOcrText = null;

    public string $ocrTargetField = 'bookTitle';

    public array $ocrLineTargets = [];

    public ?string $matchedBookCoverUrl = null;

    public bool $coverPanelVisible = false;

    public string $metadataLookupState = 'idle';

    public string $metadataLookupMessage = '';

    public int $quantity = 0;

    public string $fundingSource = 'self';

    public string $purchaseYear = 'Old Collection';

    public function mount(): void {}

    public function getCategoryOptionsProperty(): array
    {
        $search = trim((string) $this->categorySearch);

        return Category::query()
            ->mainClasses()
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($categoryQuery) use ($search): void {
                    $categoryQuery
                        ->where('label', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%")
                        ->orWhere('short_label', 'like', "%{$search}%");
                });
            })
            ->orderBy('sort_order')
            ->orderBy('code')
            ->limit(50)
            ->get(['id', 'code', 'label'])
            ->map(fn (Category $category): array => [
                'id' => $category->id,
                'label' => "{$category->code} — {$category->label}",
            ])
            ->all();
    }

    public function selectCategory(?int $categoryId): void
    {
        if ($categoryId !== null && ! Category::query()->mainClasses()->whereKey($categoryId)->exists()) {
            $categoryId = null;
        }

        $this->categoryId = $categoryId;
        $this->categorySearch = null;
        $this->categorySuggestionMessage = null;
    }

    public function updatedCategorySearch(): void
    {
        $this->categoryId = null;
    }

    public function updatedIsbnBarcodeValue(?string $isbn): void
    {
        if (filled($isbn) && preg_match('/^\d{13}$/', preg_replace('/\D+/', '', $isbn)) === 1) {
            $this->lookupIsbn($isbn);
        }
    }

    #[On('capture-isbn-scanned')]
    public function handleScannedIsbn(string $isbn): void
    {
        $this->lookupIsbn($isbn);
    }

    public function lookupIsbn(?string $isbn = null): void
    {
        $isbn = preg_replace('/\D+/', '', (string) ($isbn ?? $this->isbnBarcodeValue));
        $this->isbnBarcodeValue = $isbn ?: null;
        $this->matchedBookId = null;
        $this->matchedBookCoverUrl = null;
        $this->coverPanelVisible = false;
        $this->coverDraft = null;
        $this->coverDraftPreviewUrl = null;
        $this->coverOcrText = null;
        $this->ocrTargetField = 'bookTitle';
        $this->ocrLineTargets = [];
        $this->dispatch('cover-ocr-cleared');
        $this->bookTitle = null;
        $this->bookSubtitle = null;
        $this->bookSynopsis = null;
        $this->bookAuthors = null;
        $this->authorNameStyle = 'local';
        $this->categoryId = null;
        $this->categorySearch = null;
        $this->categorySuggestionMessage = null;
        $this->bookPublisher = null;
        $this->bookPageCount = null;
        $this->metadataLookupMessage = '';
        $this->metadataRefreshDraft = [];
        $this->metadataRefreshMessage = null;
        $this->metadataRefreshAvailable = false;

        if (preg_match('/^\d{13}$/', $isbn) !== 1) {
            $this->coverPanelVisible = false;
            $this->matchedBookCoverUrl = null;
            $this->coverDraft = null;
            $this->coverDraftPreviewUrl = null;
            $this->dispatch('cover-panel-reset');
            $this->metadataLookupState = 'not_found';
            $this->metadataLookupMessage = 'Enter a valid 13-digit ISBN, or leave it blank to enter the book manually.';

            return;
        }

        $this->coverDraft = null;
        $this->matchedBookCoverUrl = asset('images/book-cover-placeholder.svg');
        $this->coverPanelVisible = true;
        $this->dispatch('cover-panel-ready');
        $this->metadataLookupState = 'looking_up';
        $this->metadataLookupMessage = 'Searching the local catalog…';

        try {
            $book = Book::query()->where('isbn13', $isbn)->first();
        } catch (Exception $exception) {
            Log::error('Local ISBN lookup failed during capture.', ['isbn' => $isbn, 'message' => $exception->getMessage()]);
            $this->matchedBookCoverUrl = asset('images/book-cover-placeholder.svg');
            $this->coverPanelVisible = true;
            $this->dispatch('cover-panel-ready');
            $this->metadataLookupState = 'not_found';
            $this->metadataLookupMessage = 'Local catalog lookup failed. You can still enter the book details manually.';

            return;
        }

        if ($book) {
            $this->matchedBookId = $book->id;
            $coverPath = $book->coverImagePath();
            $this->matchedBookCoverUrl = $coverPath
                ? route('storage.public', ['path' => $coverPath])
                : asset('images/book-cover-placeholder.svg');
            $this->fillBibliographicDraft(array_merge($book->toArray(), ['metadata_source' => 'local']));
            $this->metadataLookupState = 'local_match';
            $this->metadataLookupMessage = 'Book found in the local catalog. Review or edit the details and add copies.';
            $this->metadataRefreshMessage = 'Existing book loaded. Refresh metadata to check for provider details that may be missing.';
            $this->metadataRefreshAvailable = true;

            return;
        }

        $perpusnasMetadata = $this->fetchPerpusnasMetadata($isbn);

        if ($perpusnasMetadata !== null) {
            $perpusnasMetadata['metadata_source'] = 'provider';
            $perpusnasMetadata['title'] = $this->normalizeImportedTitle($perpusnasMetadata['title'] ?? null);
            $perpusnasMetadata['subtitle'] = $this->normalizeImportedTitle($perpusnasMetadata['subtitle'] ?? null);
            $this->fillBibliographicDraft($perpusnasMetadata);
            $this->metadataLookupState = 'external_match';
            $this->metadataLookupMessage = 'Metadata found in Perpusnas ISBN. Review or edit before saving.';

            return;
        }

        $this->metadataLookupMessage = 'No Perpusnas match. Searching the Indonesian dataset…';

        try {
            $indonesianBookResponse = Http::acceptJson()
                ->withUserAgent('KutubioLibrary/1.0')
                ->connectTimeout(config('services.buku_indonesia.connect_timeout', 2))
                ->timeout(config('services.buku_indonesia.timeout', 4))
                ->get(rtrim(config('services.buku_indonesia.base_url'), '/').'/isbn/'.$isbn.'.json');

            if ($indonesianBookResponse->successful()) {
                $indonesianBook = $indonesianBookResponse->json();

                if (is_array($indonesianBook) && filled($indonesianBook['title'] ?? null)) {
                    $this->fillBibliographicDraft([
                        'metadata_source' => 'provider',
                        'title' => $indonesianBook['title'],
                        'subtitle' => $indonesianBook['subtitle'] ?? null,
                        'synopsis' => $indonesianBook['synopsis'] ?? $indonesianBook['description'] ?? null,
                        'authors_display' => implode(', ', $indonesianBook['authors'] ?? []),
                        'publisher' => $indonesianBook['publisher'] ?? null,
                        'page_count' => $indonesianBook['pages'] ?? null,
                        'subjects' => $indonesianBook['subjects'] ?? $indonesianBook['categories'] ?? [],
                        'ddc' => $indonesianBook['ddc'] ?? $indonesianBook['ddc_code'] ?? null,
                    ]);
                    $this->metadataLookupState = 'external_match';
                    $reviewNote = ($indonesianBook['reviewed'] ?? false) ? 'curated record' : 'unverified record';
                    $this->metadataLookupMessage = "Metadata found in Buku Indonesia ({$reviewNote}). Review or edit before saving.";

                    return;
                }
            }
        } catch (Exception $exception) {
            Log::info('Buku Indonesia ISBN lookup unavailable; continuing to Google Books.', [
                'isbn' => $isbn,
                'exception' => $exception::class,
            ]);
        }

        $this->metadataLookupMessage = 'Buku Indonesia had no match. Trying Google Books…';
        $googleLookupNotice = '';
        $googleResponse = null;

        try {
            $googleResponse = Http::acceptJson()
                ->withUserAgent('KutubioLibrary/1.0')
                ->connectTimeout(3)
                ->timeout((int) config('services.google_books.timeout', 5))
                ->retry(1, 200, fn (Exception $exception): bool => $exception instanceof ConnectionException, throw: false)
                ->get(config('services.google_books.url', 'https://www.googleapis.com/books/v1/volumes'), array_filter([
                    'q' => 'isbn:'.$isbn,
                    'key' => config('services.google_books.key'),
                ], fn (mixed $value): bool => filled($value)));

            $googleVolume = $googleResponse->json('items.0.volumeInfo');

            if ($googleResponse->successful() && is_array($googleVolume)) {
                $this->fillBibliographicDraft([
                    'metadata_source' => 'provider',
                    'title' => $googleVolume['title'] ?? null,
                    'subtitle' => $googleVolume['subtitle'] ?? null,
                    'synopsis' => $googleVolume['description'] ?? null,
                    'authors_display' => implode(', ', $googleVolume['authors'] ?? []),
                    'publisher' => $googleVolume['publisher'] ?? null,
                    'page_count' => $googleVolume['pageCount'] ?? null,
                    'subjects' => $googleVolume['categories'] ?? [],
                ]);
                $this->metadataLookupState = 'external_match';
                $this->metadataLookupMessage = 'Metadata found in Google Books. Review or edit before saving.';

                return;
            }
        } catch (Exception $exception) {
            Log::warning('Google Books ISBN lookup failed during capture.', ['isbn' => $isbn, 'message' => $exception->getMessage()]);
            $googleLookupNotice = $exception instanceof ConnectionException
                ? 'Google Books connection failed.'
                : 'Google Books request failed.';
        }

        if ($googleResponse instanceof Response) {
            $this->metadataLookupState = 'not_found';
            $googleLookupNotice = match (true) {
                $googleResponse->status() === 401 || $googleResponse->status() === 403 => 'Google Books API key was rejected or lacks permission. Check GOOGLE_BOOKS_API_KEY and enable Books API in Google Cloud.',
                $googleResponse->status() === 429 => 'Google Books quota is exhausted or rate-limited. Open Library fallback is being checked.',
                $googleResponse->serverError() => 'Google Books is temporarily unavailable. Open Library fallback is being checked.',
                $googleResponse->successful() => 'ISBN was not found by Google Books. Trying Open Library…',
                default => 'Google Books returned HTTP '.$googleResponse->status().'. Open Library fallback is being checked.',
            };
        }

        $this->metadataLookupMessage = trim($googleLookupNotice.' '.$this->metadataLookupMessage.' Open Library fallback: checking…');

        try {
            $response = Http::acceptJson()
                ->withUserAgent('KutubioLibrary/1.0 (school library catalog)')
                ->connectTimeout(config('services.open_library.connect_timeout', 3))
                ->timeout(config('services.open_library.timeout', 8))
                ->retry(
                    config('services.open_library.retries', 2),
                    250,
                    fn (Exception $exception): bool => $exception instanceof ConnectionException,
                    throw: false,
                )
                ->get(rtrim(config('services.open_library.base_url', 'https://openlibrary.org'), '/').'/api/books', [
                    'bibkeys' => 'ISBN:'.$isbn,
                    'format' => 'json',
                    'jscmd' => 'data',
                ]);

            if ($response->status() === 401 || $response->status() === 403) {
                $this->metadataLookupState = 'not_found';
                $this->metadataLookupMessage = 'Open Library rejected the request (HTTP '.$response->status().'). Check server outbound access or provider availability; enter details manually.';

                return;
            }

            $metadata = $response->json('ISBN:'.$isbn);

            if ($response->successful() && is_array($metadata)) {
                $this->fillBibliographicDraft([
                    'metadata_source' => 'provider',
                    'title' => $metadata['title'] ?? null,
                    'subtitle' => $metadata['subtitle'] ?? null,
                    'synopsis' => $metadata['notes'] ?? $metadata['description'] ?? null,
                    'authors_display' => collect($metadata['authors'] ?? [])->pluck('name')->filter()->implode(', '),
                    'publisher' => collect($metadata['publishers'] ?? [])->pluck('name')->filter()->first(),
                    'page_count' => $metadata['number_of_pages'] ?? null,
                    'subjects' => collect($metadata['subjects'] ?? [])->pluck('name')->filter()->values()->all(),
                ]);
                $this->metadataLookupState = 'external_match';
                $this->metadataLookupMessage = 'Metadata found in Open Library after Google Books fallback. Review or edit before saving.';

                return;
            }

            $this->metadataLookupState = 'not_found';
            $this->metadataLookupMessage = trim($this->metadataLookupMessage.' '.match (true) {
                $response->status() === 404 => 'ISBN was not found in Google Books or Open Library. Enter bibliographic details manually.',
                $response->status() === 429 => 'Open Library is rate-limiting requests. Enter details manually or retry shortly.',
                $response->serverError() => 'Open Library is temporarily unavailable. Enter details manually or retry.',
                $response->successful() => 'ISBN was not found in Google Books or Open Library. Enter bibliographic details manually.',
                default => 'Open Library returned HTTP '.$response->status().'. Enter bibliographic details manually.',
            });
        } catch (Exception $exception) {
            Log::warning('Open Library ISBN lookup failed during capture.', [
                'isbn' => $isbn,
                'message' => $exception->getMessage(),
            ]);

            $this->metadataLookupState = 'not_found';
            $this->metadataLookupMessage = 'Open Library ISBN lookup failed ('.$exception::class.'). Check outbound connectivity; enter details manually.';
        }
    }

    public function refreshBookMetadata(): void
    {
        if (! $this->matchedBookId || preg_match('/^\d{13}$/', (string) $this->isbnBarcodeValue) !== 1) {
            $this->metadataRefreshMessage = 'Scan an ISBN already in the catalog before refreshing metadata.';
            $this->metadataRefreshAvailable = false;

            return;
        }

        $this->metadataRefreshDraft = [];
        $this->metadataRefreshMessage = 'Checking metadata providers…';
        $this->metadataRefreshAvailable = false;

        $metadata = $this->fetchPerpusnasMetadata($this->isbnBarcodeValue);

        if ($metadata === null) {
            $metadata = $this->fetchExternalBookMetadata($this->isbnBarcodeValue);
        }

        if ($metadata === null) {
            $this->metadataRefreshMessage = 'No provider metadata was found. Existing book details were not changed.';

            return;
        }

        $this->metadataRefreshDraft = collect([
            'bookTitle' => $metadata['title'] ?? null,
            'bookSubtitle' => $metadata['subtitle'] ?? null,
            'bookSynopsis' => $metadata['synopsis'] ?? $metadata['description'] ?? null,
            'bookAuthors' => $metadata['authors_display'] ?? null,
            'bookPublisher' => $metadata['publisher'] ?? null,
            'bookPageCount' => $metadata['page_count'] ?? null,
        ])->filter(fn (mixed $value): bool => filled($value))->all();

        if ($this->metadataRefreshDraft === []) {
            $this->metadataRefreshMessage = 'The provider returned no useful book details. Existing book details were not changed.';

            return;
        }

        $this->metadataRefreshAvailable = true;
        $this->metadataRefreshMessage = 'Provider metadata is ready for review. Apply only to fields that are currently empty.';
    }

    public function applyMetadataRefresh(): void
    {
        if (! $this->matchedBookId || ! $this->metadataRefreshAvailable) {
            return;
        }

        $book = Book::query()->findOrFail($this->matchedBookId);
        $fields = [
            'bookTitle' => 'title',
            'bookSubtitle' => 'subtitle',
            'bookSynopsis' => 'synopsis',
            'bookAuthors' => 'authors_display',
            'bookPublisher' => 'publisher',
            'bookPageCount' => 'page_count',
        ];

        foreach ($fields as $draftField => $bookField) {
            if (blank($book->{$bookField}) && filled($this->metadataRefreshDraft[$draftField] ?? null)) {
                $this->{$draftField} = $this->metadataRefreshDraft[$draftField];
            }
        }

        $this->metadataRefreshAvailable = false;
        $this->metadataRefreshMessage = 'Provider values were added to empty form fields. Review and save to update the book.';
    }

    private function fetchExternalBookMetadata(string $isbn): ?array
    {
        try {
            $response = Http::acceptJson()
                ->withUserAgent('KutubioLibrary/1.0')
                ->connectTimeout(3)
                ->timeout((int) config('services.google_books.timeout', 5))
                ->get(config('services.google_books.url', 'https://www.googleapis.com/books/v1/volumes'), array_filter([
                    'q' => 'isbn:'.$isbn,
                    'key' => config('services.google_books.key'),
                ], fn (mixed $value): bool => filled($value)));

            $volume = $response->json('items.0.volumeInfo');

            if ($response->successful() && is_array($volume)) {
                return [
                    'title' => $volume['title'] ?? null,
                    'subtitle' => $volume['subtitle'] ?? null,
                    'synopsis' => $volume['description'] ?? null,
                    'authors_display' => implode(', ', $volume['authors'] ?? []),
                    'publisher' => $volume['publisher'] ?? null,
                    'page_count' => $volume['pageCount'] ?? null,
                ];
            }
        } catch (Exception $exception) {
            Log::info('Google Books refresh lookup failed.', ['isbn' => $isbn, 'exception' => $exception::class]);
        }

        try {
            $response = Http::acceptJson()
                ->withUserAgent('KutubioLibrary/1.0 (school library catalog)')
                ->connectTimeout(config('services.open_library.connect_timeout', 3))
                ->timeout(config('services.open_library.timeout', 8))
                ->get(rtrim(config('services.open_library.base_url', 'https://openlibrary.org'), '/').'/api/books', [
                    'bibkeys' => 'ISBN:'.$isbn,
                    'format' => 'json',
                    'jscmd' => 'data',
                ]);
            $record = $response->json('ISBN:'.$isbn);

            if ($response->successful() && is_array($record)) {
                return [
                    'title' => $record['title'] ?? null,
                    'subtitle' => $record['subtitle'] ?? null,
                    'synopsis' => $record['notes'] ?? $record['description'] ?? null,
                    'authors_display' => collect($record['authors'] ?? [])->pluck('name')->filter()->implode(', '),
                    'publisher' => collect($record['publishers'] ?? [])->pluck('name')->filter()->first(),
                    'page_count' => $record['number_of_pages'] ?? null,
                ];
            }
        } catch (Exception $exception) {
            Log::info('Open Library refresh lookup failed.', ['isbn' => $isbn, 'exception' => $exception::class]);
        }

        return null;
    }

    public function updatedCoverDraft(): void
    {
        try {
            $this->validate([
                'coverDraft' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            ]);
        } catch (ValidationException $exception) {
            $this->coverDraft = null;
            $this->coverDraftPreviewUrl = null;

            throw $exception;
        }

        $this->coverDraftPreviewUrl = $this->coverDraft instanceof TemporaryUploadedFile ? $this->coverDraft->temporaryUrl() : null;
        $this->dispatch('cover-draft-updated', url: $this->coverDraftPreviewUrl);
    }

    public function setCoverOcrText(?string $text): void
    {
        $text = trim((string) $text);

        $this->coverOcrText = $text === '' ? null : mb_substr($text, 0, 20000);
        $this->ocrLineTargets = [];
    }

    public function getCoverOcrLinesProperty(): array
    {
        $text = trim((string) $this->coverOcrText);

        if ($text === '') {
            return [];
        }

        $lines = [];

        foreach (preg_split('/\R/', $text) ?: [] as $rawLine) {
            $line = $this->cleanOcrLine($rawLine);

            if ($line === '' || ! $this->isUsableOcrLine($line)) {
                continue;
            }

            $lines[mb_strtolower($line)] = mb_substr($line, 0, 255);

            if (count($lines) >= 60) {
                break;
            }
        }

        return array_values($lines);
    }

    private function cleanOcrLine(string $line): string
    {
        $line = preg_replace('/\s+/u', ' ', $line) ?? '';
        $line = preg_replace('/^[^\pL\pN]+|[^\pL\pN]+$/u', '', $line) ?? '';

        $tokens = [];

        foreach (preg_split('/\s+/u', $line) ?: [] as $token) {
            $alphanumeric = preg_replace('/[^\pL\pN]/u', '', $token) ?? '';

            if ($alphanumeric === '') {
                continue;
            }

            if (mb_strlen($token) > mb_strlen($alphanumeric) && mb_strlen($alphanumeric) <= 1) {
                continue;
            }

            $tokens[] = $token;
        }

        if (count($tokens) >= 2) {
            $first = preg_replace('/[^\pL\pN]/u', '', $tokens[0]) ?? '';
            $second = preg_replace('/[^\pL\pN]/u', '', $tokens[1]) ?? '';

            $firstIsShortLowercase = $first !== ''
                && mb_strlen($first) <= 2
                && $first === mb_strtolower($first)
                && preg_match('/\pL/u', $first) === 1;

            $secondIsUppercase = $second !== ''
                && $second === mb_strtoupper($second)
                && preg_match('/\pL/u', $second) === 1;

            if ($firstIsShortLowercase && $secondIsUppercase) {
                array_shift($tokens);
            }
        }

        return trim(implode(' ', $tokens));
    }

    public function setOcrTargetField(string $field): void
    {
        if (array_key_exists($field, self::OCR_TARGET_FIELDS)) {
            $this->ocrTargetField = $field;
        }
    }

    public function appendOcrLine(int $index): void
    {
        $lines = $this->coverOcrLines;
        $line = $lines[$index] ?? null;

        if ($line === null) {
            Notification::make()->title('Baris OCR tidak ditemukan. Ulangi OCR.')->warning()->send();

            return;
        }

        $field = array_key_exists($this->ocrTargetField, self::OCR_TARGET_FIELDS)
            ? $this->ocrTargetField
            : 'bookTitle';

        $existingField = $this->ocrLineTargets[$index] ?? null;

        if ($existingField === $field) {
            if ($this->removeOcrLineFromField($field, $line)) {
                unset($this->ocrLineTargets[$index]);
                Notification::make()->title('Dibatalkan dari '.self::OCR_TARGET_FIELDS[$field].'.')->success()->send();
            } else {
                unset($this->ocrLineTargets[$index]);
                Notification::make()->title('Teks sudah diubah; hapus manual bila masih ada.')->warning()->send();
            }

            return;
        }

        if ($existingField !== null) {
            $this->removeOcrLineFromField($existingField, $line);
            unset($this->ocrLineTargets[$index]);
        }

        if (! $this->appendLineToField($field, $line)) {
            return;
        }

        $this->ocrLineTargets[$index] = $field;

        Notification::make()->title('Ditambahkan ke '.self::OCR_TARGET_FIELDS[$field].'.')->success()->send();
    }

    private function appendLineToField(string $field, string $line): bool
    {
        $separator = $field === 'bookAuthors' ? ', ' : ' ';
        $maxLength = $field === 'bookAuthors' ? 1000 : 255;
        $current = trim((string) $this->{$field});
        $candidate = $current === '' ? $line : $current.$separator.$line;

        if (mb_strlen($candidate) > $maxLength) {
            Notification::make()->title('Field '.self::OCR_TARGET_FIELDS[$field].' sudah mencapai batas panjang.')->warning()->send();

            return false;
        }

        $this->{$field} = $candidate;

        return true;
    }

    private function removeOcrLineFromField(string $field, string $line): bool
    {
        $current = trim((string) $this->{$field});

        if ($current === '') {
            return false;
        }

        if ($field === 'bookAuthors') {
            $authors = array_map('trim', explode(',', $current));
            $remaining = array_values(array_filter(
                $authors,
                fn (string $author): bool => mb_strtolower($author) !== mb_strtolower($line),
            ));

            if (count($remaining) === count($authors)) {
                return false;
            }

            $this->bookAuthors = $remaining === [] ? null : implode(', ', $remaining);

            return true;
        }

        if (mb_strtolower($current) === mb_strtolower($line)) {
            $this->{$field} = null;

            return true;
        }

        $pattern = '/(?:^|\s)'.preg_quote($line, '/').'(?:\s|$)/iu';
        $updated = preg_replace($pattern, ' ', $current, 1, $replaced);

        if ($replaced === 0) {
            return false;
        }

        $this->{$field} = trim(preg_replace('/\s+/u', ' ', $updated) ?? '');

        return true;
    }

    private function isUsableOcrLine(string $line): bool
    {
        $visible = preg_replace('/\s+/u', '', $line) ?? '';

        if ($visible === '' || preg_match_all('/\pL/u', $visible) < 3) {
            return false;
        }

        $alphanumeric = preg_match_all('/[\pL\pN]/u', $visible);

        if (($alphanumeric / max(1, mb_strlen($visible))) < 0.6) {
            return false;
        }

        $lengths = [];

        foreach (preg_split('/\s+/u', $line) ?: [] as $token) {
            $clean = preg_replace('/[^\pL\pN]/u', '', $token) ?? '';

            if ($clean !== '') {
                $lengths[] = mb_strlen($clean);
            }
        }

        if ($lengths === []) {
            return false;
        }

        $maxLength = max($lengths);
        $averageLength = array_sum($lengths) / count($lengths);

        if ($maxLength < 3) {
            return false;
        }

        return $maxLength >= 5 || $averageLength >= 2.8;
    }

    public function clearCoverOcr(): void
    {
        $this->coverOcrText = null;
        $this->ocrLineTargets = [];
        $this->dispatch('cover-ocr-cleared');
    }

    public function resetCapture(): void
    {
        $this->isbnBarcodeValue = null;
        $this->bookTitle = null;
        $this->bookSubtitle = null;
        $this->bookSynopsis = null;
        $this->bookAuthors = null;
        $this->authorNameStyle = 'local';
        $this->categoryId = null;
        $this->categorySearch = null;
        $this->categorySuggestionMessage = null;
        $this->bookPublisher = null;
        $this->bookPageCount = null;
        $this->matchedBookId = null;
        $this->coverPanelVisible = false;
        $this->matchedBookCoverUrl = null;
        $this->coverDraft = null;
        $this->coverDraftPreviewUrl = null;
        $this->coverOcrText = null;
        $this->ocrTargetField = 'bookTitle';
        $this->ocrLineTargets = [];
        $this->metadataLookupState = 'idle';
        $this->metadataLookupMessage = '';
        $this->metadataRefreshDraft = [];
        $this->metadataRefreshMessage = null;
        $this->metadataRefreshAvailable = false;
        $this->quantity = 0;
        $this->fundingSource = 'self';
        $this->purchaseYear = (string) now()->year;
        $this->resetValidation();
        $this->dispatch('capture-reset');
        $this->dispatch('capture-isbn-reset');
        $this->dispatch('cover-panel-reset');
    }

    public function updatedQuantity(mixed $quantity): void
    {
        if (! is_numeric($quantity) || (int) $quantity < 0) {
            $this->quantity = 0;
        }
    }

    public function submit(): void
    {
        $validated = $this->validate([
            'isbnBarcodeValue' => ['nullable', 'string', 'max:64', 'regex:/^\d{13}$/'],
            'bookTitle' => ['required', 'string', 'max:255'],
            'bookSubtitle' => ['nullable', 'string', 'max:255'],
            'bookSynopsis' => ['nullable', 'string', 'max:10000'],
            'bookAuthors' => ['required', 'string', 'max:1000'],
            'authorNameStyle' => ['required', 'string', 'in:local,foreign'],
            'categoryId' => [
                'nullable',
                'integer',
                Rule::exists('categories', 'id')->whereIn('code', Category::MAIN_CODES),
            ],
            'bookPublisher' => ['nullable', 'string', 'max:255'],
            'bookPageCount' => ['nullable', 'integer', 'min:1'],
            'coverDraft' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'quantity' => ['required', 'integer', 'min:0'],
            'fundingSource' => ['required', 'string', 'in:self,BOSP'],
            'purchaseYear' => ['required', 'string', 'in:Old Collection,2023,2024,2025,2026,2027,2028,2029,2030'],
        ]);

        $matchedBookId = $this->matchedBookId;
        $wasExistingBook = $matchedBookId !== null;
        $coverDraft = $this->coverDraft;
        $newCoverPath = null;
        $oldCoverPath = null;
        $targetBookPublicId = $matchedBookId
            ? Book::query()->findOrFail($matchedBookId)->public_id
            : (string) Str::ulid();

        if ($coverDraft) {
            $bookForCover = new Book;
            $bookForCover->public_id = $targetBookPublicId;
            if ($matchedBookId) {
                $existingBook = Book::query()->findOrFail($matchedBookId);
                $oldCoverPath = $existingBook->cover_image_path;
            }
            $newCoverPath = app(BookCoverStorage::class)->storeDraft($bookForCover, $coverDraft);
        }

        try {
            $book = DB::transaction(function () use ($validated, $matchedBookId, $newCoverPath, $targetBookPublicId): Book {
                $book = $matchedBookId
                    ? Book::query()->lockForUpdate()->findOrFail($matchedBookId)
                    : ($validated['isbnBarcodeValue']
                        ? Book::query()->where('isbn13', $validated['isbnBarcodeValue'])->lockForUpdate()->first()
                        : null);

                $book ??= new Book;
                if (! $book->exists) {
                    $book->public_id = $targetBookPublicId;
                }
                $book->isbn13 = $validated['isbnBarcodeValue'] ?? null;
                $book->title = $validated['bookTitle'];
                $book->subtitle = $validated['bookSubtitle'] ?? null;
                $book->synopsis = $validated['bookSynopsis'] ?? null;
                $book->authors_display = $validated['bookAuthors'];
                $book->author_name_style = $validated['authorNameStyle'];
                $book->category_id = $validated['categoryId'] ?? null;
                $book->publisher = $validated['bookPublisher'] ?? null;
                $book->page_count = $validated['bookPageCount'] ?? null;
                if ($book->getConnection()->getSchemaBuilder()->hasColumn($book->getTable(), 'metadata_lookup_attempted_at')) {
                    $book->metadata_lookup_attempted_at = now();
                }
                if ($newCoverPath) {
                    $book->cover_image_path = $newCoverPath;
                }
                $book->save();

                for ($copyNumber = 0; $copyNumber < (int) $validated['quantity']; $copyNumber++) {
                    $book->copies()->create([
                        'funding_source' => $validated['fundingSource'],
                        'purchase_year' => $validated['purchaseYear'],
                        'status' => BookCopyStatus::Draft,
                        'acquired_at' => now(),
                    ]);
                }

                return $book;
            });
        } catch (\Throwable $exception) {
            if ($newCoverPath) {
                app(BookCoverStorage::class)->remove($newCoverPath);
            }

            throw $exception;
        }

        if ($newCoverPath && filled($oldCoverPath) && str_starts_with($oldCoverPath, 'book-covers/')) {
            app(BookCoverStorage::class)->remove($oldCoverPath);
        }

        Notification::make()
            ->title($wasExistingBook ? 'Book updated' : 'Book saved')
            ->body(match (true) {
                $validated['quantity'] > 0 => "Added {$validated['quantity']} copies.",
                $wasExistingBook => 'Bibliographic information updated. No copies were added.',
                default => 'Book added to the catalog. No copies were created.',
            })
            ->success()
            ->send();

        $this->coverDraft = null;
        $this->coverDraftPreviewUrl = null;
        $this->redirect(BookResource::getUrl('edit', ['record' => $book]));
    }

    private function fetchPerpusnasMetadata(string $isbn): ?array
    {
        try {
            $response = Http::acceptJson()
                ->withUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36')
                ->connectTimeout(3)
                ->timeout(5)
                ->get('https://isbn.perpusnas.go.id/landing_page/serverside_search2', [
                    'search' => $isbn,
                    'filter_by' => 'code',
                    'start' => 0,
                    'length' => 10,
                ]);

            if (! $response->successful()) {
                return null;
            }

            $rows = $response->json('data');
            $data = is_array($rows) ? ($rows[0] ?? null) : null;

            if (! is_array($data) || ! filled(strip_tags((string) ($data['title'] ?? '')))) {
                return null;
            }

            $authorsDisplay = $this->normalizePerpusnasAuthors((string) ($data['kepeng'] ?? ''));
            $publishedYear = trim(strip_tags((string) ($data['tahun_terbit'] ?? '')));

            return [
                'isbn13' => $this->normalizeIsbn($isbn),
                'title' => (string) ($data['title'] ?? ''),
                'subtitle' => null,
                'synopsis' => filled($data['sinopsis'] ?? null) ? trim(strip_tags((string) $data['sinopsis'])) : null,
                'authors_display' => $authorsDisplay,
                'publisher' => filled($data['nama_penerbit'] ?? null) ? trim(strip_tags((string) $data['nama_penerbit'])) : null,
                'page_count' => null,
                'published_year' => $publishedYear !== '' ? $publishedYear : null,
            ];
        } catch (\Throwable $exception) {
            Log::notice('Perpusnas ISBN endpoint unavailable; continuing with other metadata providers.', [
                'isbn' => $isbn,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    private function normalizePerpusnasAuthors(string $authorText): string
    {
        $authorText = html_entity_decode(strip_tags($authorText), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $authorText = preg_replace('/\s+/u', ' ', trim($authorText)) ?? trim($authorText);
        $authorText = preg_replace('/^(?:(?:disusun|ditulis|dikarang|oleh)\s+)+/iu', '', $authorText) ?? $authorText;
        $authorText = preg_replace('/\s*[,;]?\s*(?:editor(?:s)?|edit\.?or|ilustrator|illustrator|ilustrasi|illustration|penerjemah|penerj\.?|translator|penerbit|penyunting(?:\s+buku)?|penyusun|disusun\s+oleh|ditulis\s+oleh|dengan\s+ilustrasi|illustrated\s+by)\b.*$/iu', '', $authorText) ?? $authorText;
        $authors = preg_split('/\s*[,;]\s*/u', $authorText, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(', ', array_values(array_filter(array_map(
            fn (string $author): string => trim($author, ' \\t\\n\\r\\0\\x0B,;:.'),
            $authors,
        ), fn (string $author): bool => $author !== '')));
    }

    private function normalizeImportedTitle(?string $title): ?string
    {
        $title = html_entity_decode(strip_tags((string) $title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = preg_replace('/\s+/u', ' ', trim($title)) ?? trim($title);

        if ($title === '') {
            return null;
        }

        $words = preg_split('/(\s+)/u', mb_strtolower($title, 'UTF-8'), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $lowercaseWords = ['dan', 'atau', 'tetapi', 'yang', 'di', 'ke', 'dari', 'pada', 'dengan', 'untuk', 'dalam', 'oleh', 'sebagai', 'tentang', 'terhadap', 'antara', 'hingga', 'sampai', 'karena', 'agar', 'serta', 'bagi', 'tanpa', 'atas', 'bawah', 'luar'];
        $acronyms = ['ISBN', 'DDC', 'API', 'AI', 'IPB', 'SD', 'SMP', 'SMA', 'SMK', 'TK', 'PAUD'];
        $capitalizeNext = true;

        foreach ($words as $index => $word) {
            if (trim($word) === '') {
                continue;
            }

            if (preg_match('/^\W+$/u', $word) === 1) {
                if (preg_match('/[:.!?]\s*$/u', $word) === 1) {
                    $capitalizeNext = true;
                }

                continue;
            }

            $isConjunction = in_array($word, $lowercaseWords, true);
            $isAcronym = in_array(mb_strtoupper($word, 'UTF-8'), $acronyms, true);
            $words[$index] = $isAcronym
                ? mb_strtoupper($word, 'UTF-8')
                : ($capitalizeNext || ! $isConjunction
                    ? mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8').mb_substr($word, 1, null, 'UTF-8')
                    : $word);
            $capitalizeNext = false;
        }

        return implode('', $words);
    }

    private function normalizeIsbn(string $isbn): string
    {
        return preg_replace('/\D+/', '', $isbn) ?? '';
    }

    private function fillBibliographicDraft(array $metadata, bool $normalizeTitle = true): void
    {
        $this->isbnBarcodeValue = $metadata['isbn13'] ?? $metadata['isbn'] ?? $this->isbnBarcodeValue;
        $this->bookTitle = $normalizeTitle && ($metadata['metadata_source'] ?? null) === 'provider'
            ? $this->normalizeImportedTitle(isset($metadata['title']) ? (string) $metadata['title'] : null)
            : ($metadata['title'] ?? null);
        $this->bookSubtitle = $normalizeTitle && ($metadata['metadata_source'] ?? null) === 'provider'
            ? $this->normalizeImportedTitle(isset($metadata['subtitle']) ? (string) $metadata['subtitle'] : null)
            : ($metadata['subtitle'] ?? null);
        $this->bookSynopsis = $metadata['synopsis'] ?? $metadata['description'] ?? null;
        $this->bookAuthors = is_array($metadata['authors_display'] ?? null)
            ? implode(', ', $metadata['authors_display'])
            : ($metadata['authors_display'] ?? null);
        $this->authorNameStyle = in_array($metadata['author_name_style'] ?? null, ['local', 'foreign'], true)
            ? $metadata['author_name_style']
            : 'local';
        $this->categoryId = isset($metadata['category_id']) ? (int) $metadata['category_id'] : null;
        $this->bookPublisher = $metadata['publisher'] ?? null;
        $this->bookPageCount = isset($metadata['page_count']) ? (int) $metadata['page_count'] : null;

        if (($metadata['metadata_source'] ?? null) !== 'local') {
            $this->applyCategorySuggestion($metadata);
        }
    }

    public function suggestCategory(): void
    {
        $suggestion = app(DdcClassifier::class)->suggest(
            $this->bookTitle,
            $this->bookAuthors,
            $this->bookSynopsis,
        );

        if ($suggestion === null) {
            Notification::make()->title('Belum ada saran kategori yang cukup yakin. Pilih manual.')->warning()->send();

            return;
        }

        $categoryId = Category::query()->mainClasses()->where('code', $suggestion['code'])->value('id');

        if ($categoryId === null) {
            Notification::make()->title('Kategori utama untuk saran tidak ditemukan.')->warning()->send();

            return;
        }

        $this->categoryId = $categoryId;
        $this->categorySuggestionMessage = $this->formatCategorySuggestion($suggestion);

        Notification::make()->title($this->categorySuggestionMessage)->success()->send();
    }

    private function applyCategorySuggestion(array $metadata): void
    {
        if ($this->categoryId !== null) {
            return;
        }

        $authors = $metadata['authors_display'] ?? $this->bookAuthors;
        $authors = is_array($authors) ? implode(', ', $authors) : (string) $authors;

        $suggestion = app(DdcClassifier::class)->suggest(
            (string) ($metadata['title'] ?? $this->bookTitle),
            $authors,
            (string) ($metadata['synopsis'] ?? $this->bookSynopsis),
            array_values(array_filter((array) ($metadata['subjects'] ?? []))),
            filled($metadata['ddc'] ?? null) ? (string) $metadata['ddc'] : null,
        );

        if ($suggestion === null) {
            return;
        }

        $categoryId = Category::query()->mainClasses()->where('code', $suggestion['code'])->value('id');

        if ($categoryId === null) {
            return;
        }

        $this->categoryId = $categoryId;
        $this->categorySuggestionMessage = $this->formatCategorySuggestion($suggestion);
    }

    private function formatCategorySuggestion(array $suggestion): string
    {
        return sprintf(
            'Saran kategori: %s — %s (%d%%).',
            $suggestion['code'],
            $suggestion['label'],
            (int) round($suggestion['confidence'] * 100),
        );
    }
}
