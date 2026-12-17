<?php

namespace App\Filament\Resources\Books\Pages;

use App\Filament\Pages\CaptureBook;
use App\Filament\Resources\Books\BookResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListBooks extends ListRecords
{
    protected static string $resource = BookResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('captureBook')
                ->label('Capture Book')
                ->icon('heroicon-m-camera')
                ->url(fn (): string => CaptureBook::getUrl()),
        ];
    }
}
