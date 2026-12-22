<?php

namespace EduLazaro\Laranon\Console;

use EduLazaro\Laranon\Contracts\NameReader;
use EduLazaro\Laranon\NameModel\ModelFiles;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Downloads the name model and the library that runs it, checks that they
 * are the expected files and reads a sentence with them.
 */
class InstallModelCommand extends Command
{
    protected $signature = 'laranon:install-model';

    protected $description = 'Download the model that tells names from ordinary words';

    public function handle(ModelFiles $files, NameReader $reader, Filesystem $disk): int
    {
        try {
            foreach ($files->pending() as $path => $file) {
                $this->line('Downloading ' . basename($path) . '...');
                $this->download($path, $file, $disk);
            }

            $reader->read(['Juan', 'García'], []);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('The name model is ready. Use it with Laranon::nameModel().');

        return self::SUCCESS;
    }

    /**
     * The file gets its name only once it is whole and checked, so a download
     * cut in half is never taken as installed.
     *
     * @param array{url: string, sha256: string, inside: ?string} $file
     */
    protected function download(string $path, array $file, Filesystem $disk): void
    {
        $disk->ensureDirectoryExists(dirname($path));

        // The extension tells PHP how to open the archive.
        $download = dirname($path) . '/' . uniqid('download-') . '-' . basename($file['url']);
        $extracted = $download . '.extracted';

        try {
            Http::timeout(1800)->sink($download)->get($file['url'])->throw();

            if (hash_file('sha256', $download) !== $file['sha256']) {
                throw new RuntimeException("The file downloaded from {$file['url']} is not the expected one. Nothing was installed from it.");
            }

            if ($file['inside'] !== null && ! copy("phar://{$download}/{$file['inside']}", $extracted)) {
                throw new RuntimeException("The archive {$file['url']} could not be opened.");
            }

            $disk->move($file['inside'] === null ? $download : $extracted, $path);
        } finally {
            $disk->delete([$download, $extracted]);
        }
    }
}
