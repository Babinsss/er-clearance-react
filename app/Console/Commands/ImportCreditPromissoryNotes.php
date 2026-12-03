<?php

namespace App\Console\Commands;

use App\Services\CreditPromissoryImporter;
use Illuminate\Console\Command;

class ImportCreditPromissoryNotes extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'credit:import-excel {path? : Path to Excel file}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import Credit and Collection Excel daily transactions and promissory notes';

    /**
     * Execute the console command.
     */
    public function handle(CreditPromissoryImporter $importer)
    {
        $path = $this->argument('path') ?: 'E:\\SAMPLE DTR\\DIALY TRANSACTION 2024-2026 CLYNT MARK N-compressed.xlsx';

        if (!file_exists($path)) {
            $this->error("File not found at: {$path}");

            return 1;
        }

        $this->info("Starting import from: {$path}");
        $total = $importer->import($path, function (int $count, string $sheetName) {
            $this->line("  Inserted {$count} records ({$sheetName})...");
        });

        $this->info("Import completed successfully! Total inserted records: {$total}");

        return 0;
    }
}
