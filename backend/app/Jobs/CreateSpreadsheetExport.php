<?php

namespace App\Jobs;

use Filament\Actions\Exports\Jobs\CreateXlsxFile;
use Illuminate\Http\File;
use League\Csv\Reader;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

// Remove the root Composer alias and this adapter together once Filament supports OpenSpout 5.
final class CreateSpreadsheetExport extends CreateXlsxFile
{
    public function handle(): void
    {
        $disk = $this->export->getFileDisk();
        $directory = $this->export->getFileDirectory();
        $temporary = tempnam(sys_get_temp_dir(), 'fm-xlsx-');
        if ($temporary === false) {
            throw new RuntimeException('Unable to create spreadsheet temporary file.');
        }

        try {
            $writer = app(Writer::class);
            $writer->openToFile($temporary);
            try {
                $style = $this->exporter->getXlsxCellStyle();
                $this->appendCsv($writer, $directory.'/headers.csv', $this->exporter->getXlsxHeaderCellStyle() ?? $style);
                foreach ($disk->files($directory) as $file) {
                    if (str_ends_with($file, '.csv') && basename($file) !== 'headers.csv') {
                        $this->appendCsv($writer, $file, $style);
                    }
                }
            } finally {
                $writer->close();
            }

            if (! $disk->putFileAs($directory, new File($temporary), $this->export->file_name.'.xlsx', 'private')) {
                throw new RuntimeException('Unable to store spreadsheet.');
            }
        } finally {
            unlink($temporary);
        }
    }

    private function appendCsv(Writer $writer, string $path, ?Style $style): void
    {
        $stream = $this->export->getFileDisk()->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to read export CSV.');
        }

        try {
            $csv = Reader::createFromStream($stream);
            $csv->setDelimiter($this->exporter::getCsvDelimiter());
            foreach ($csv->getRecords() as $values) {
                // In v5 the second argument of fromValues is height, not style.
                $styles = $style ? array_fill(0, count($values), $style) : [];
                $writer->addRow(Row::fromValuesWithStyles($values, $styles, detectFormulas: false));
            }
        } finally {
            fclose($stream);
        }
    }
}
