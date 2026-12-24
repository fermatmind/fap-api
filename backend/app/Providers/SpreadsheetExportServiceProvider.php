<?php

namespace App\Providers;

use App\Jobs\CreateSpreadsheetExport;
use Filament\Actions\Exports\Jobs\CreateXlsxFile;
use Illuminate\Support\ServiceProvider;

final class SpreadsheetExportServiceProvider extends ServiceProvider
{
    // Filament 3 resolves this job through the container, including on queue workers.
    public $bindings = [CreateXlsxFile::class => CreateSpreadsheetExport::class];
}
