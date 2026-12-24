<?php

namespace Tests\Feature\Filament;

use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Jobs\CreateXlsxFile;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

final class SpreadsheetExportTest extends TestCase
{
    private function fixture(): Export
    {
        $disk = Storage::fake('exports');
        $export = new Export(['id' => 87, 'file_disk' => 'exports', 'file_name' => 'sample', 'exporter' => SpreadsheetFixture::class]);
        $dir = $export->getFileDirectory();
        $disk->put("$dir/headers.csv", "Name;Code\n");
        $disk->put("$dir/0001.csv", "\"中文;測試\";001\n");
        $disk->put("$dir/0002.csv", "English;ABC\n");
        $disk->put("$dir/ignore.txt", 'skip');

        return $export;
    }

    private function read(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        try {
            $rows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
            }

            return $rows;
        } finally {
            $reader->close();
        }
    }

    public function test_queue_job_writes_private_readable_workbook_with_header_and_chunks(): void
    {
        $export = $this->fixture();
        $disk = $export->getFileDisk();
        $dir = $export->getFileDirectory();
        $disk->put("$dir/0003.csv", "=1+1;ABC\n");
        app(CreateXlsxFile::class, ['export' => $export, 'columnMap' => [], 'options' => []])->handle();
        $path = "$dir/sample.xlsx";
        $this->assertSame('private', $disk->getVisibility($path));
        $this->assertSame([['Name', 'Code'], ['中文;測試', '001'], ['English', 'ABC'], ['=1+1', 'ABC']], $this->read($disk->path($path)));
        $this->assertSame($disk->get($path), $this->stream($export));
    }

    private function stream(Export $export): string
    {
        $response = (ExportFormat::Xlsx->getDownloader())($export);
        ob_start();
        try {
            $response->sendContent();

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    #[RunInSeparateProcess]
    public function test_direct_download_without_prebuilt_workbook(): void
    {
        $export = $this->fixture();
        $disk = $export->getFileDisk();
        $disk->put('download.xlsx', $this->stream($export));
        $this->assertSame([['Name', 'Code'], ['中文;測試', '001'], ['English', 'ABC']], $this->read($disk->path('download.xlsx')));
    }

    public function test_missing_header_cannot_publish_a_partial_file(): void
    {
        $export = $this->fixture();
        $disk = $export->getFileDisk();
        $dir = $export->getFileDirectory();
        $disk->delete("$dir/headers.csv");
        try {
            app(CreateXlsxFile::class, ['export' => $export, 'columnMap' => []])->handle();
            $this->fail('Missing header was accepted');
        } catch (\RuntimeException $e) {
            $this->assertFalse($disk->exists("$dir/sample.xlsx"));
        }
    }
}

final class SpreadsheetFixture extends Exporter
{
    public static function getColumns(): array
    {
        return [];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return '';
    }

    public static function getCsvDelimiter(): string
    {
        return ';';
    }

    public function getXlsxHeaderCellStyle(): ?Style
    {
        return new Style(fontBold: true);
    }
}
