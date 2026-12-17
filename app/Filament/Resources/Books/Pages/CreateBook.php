<?php

namespace App\Filament\Resources\Books\Pages;

use App\Filament\Pages\CaptureBook;
use App\Filament\Resources\Books\BookResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBook extends CreateRecord
{
    protected static string $resource = BookResource::class;

    public function mount(): void
    {
        $this->redirect(CaptureBook::getUrl());
    }
}
