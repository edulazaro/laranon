<?php

namespace EduLazaro\Laranon\Tests\Feature;

use EduLazaro\Laranon\Anonymizer;
use EduLazaro\Laranon\Console\InstallModelCommand;
use EduLazaro\Laranon\Contracts\NameReader;
use EduLazaro\Laranon\NameModel\ModelFiles;
use EduLazaro\Laranon\Tests\Fakes\FakeNameReader;
use EduLazaro\Laranon\Tests\TestCase;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use PharData;
use RuntimeException;

class InstallModelTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/' . uniqid('laranon-model-');
        $this->app->bind(ModelFiles::class, fn () => new ModelFiles($this->directory, 'linux-x64'));
        $this->app->instance(NameReader::class, new FakeNameReader());
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_a_file_that_is_not_the_expected_one_is_not_installed(): void
    {
        Http::fake(['*' => Http::response('something else')]);

        $this->artisan('laranon:install-model')->expectsOutputToContain('is not the expected one')->assertFailed();

        $this->assertSame([], (new Filesystem())->allFiles($this->directory));
    }

    public function test_a_failed_download_is_reported(): void
    {
        Http::fake(['*' => Http::response('', 503)]);

        $this->artisan('laranon:install-model')->expectsOutputToContain('503')->assertFailed();

        $this->assertSame([], (new Filesystem())->allFiles($this->directory));
    }

    public function test_what_is_installed_is_not_downloaded_again(): void
    {
        Http::fake();

        $files = $this->app->make(ModelFiles::class);
        $this->assertCount(3, $files->pending());

        foreach (array_keys($files->pending()) as $path) {
            (new Filesystem())->ensureDirectoryExists(dirname($path));
            touch($path);
        }

        $this->assertTrue($files->installed());
        $this->artisan('laranon:install-model')->expectsOutputToContain('ready')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(['Juan', 'García'], $this->app->make(NameReader::class)->texts[0]);
    }

    public function test_a_checked_file_is_installed_from_its_archive_or_as_it_comes(): void
    {
        $disk = new Filesystem();
        $disk->ensureDirectoryExists($this->directory . '/source');
        $archive = new PharData($this->directory . '/source/library.tar');
        $archive->addFromString('library-1.0/lib/library.so', 'the library');
        $archive->compress(\Phar::GZ, 'tgz');
        $bytes = file_get_contents($this->directory . '/source/library.tgz');
        $disk->deleteDirectory($this->directory . '/source');

        Http::fake(['*/library.tgz' => Http::response($bytes), '*/vocab.txt' => Http::response("one\ntwo")]);

        $command = new class () extends InstallModelCommand {
            public function fetch(string $path, array $file): void
            {
                $this->download($path, $file, new Filesystem());
            }
        };

        $command->fetch($this->directory . '/runtime/library.so', [
            'url' => 'https://example.com/library.tgz',
            'sha256' => hash('sha256', $bytes),
            'inside' => 'library-1.0/lib/library.so',
        ]);
        $command->fetch($this->directory . '/model/vocab.txt', [
            'url' => 'https://example.com/vocab.txt',
            'sha256' => hash('sha256', "one\ntwo"),
            'inside' => null,
        ]);

        $this->assertSame('the library', file_get_contents($this->directory . '/runtime/library.so'));
        $this->assertSame("one\ntwo", file_get_contents($this->directory . '/model/vocab.txt'));
        $this->assertCount(2, $disk->allFiles($this->directory));
    }

    public function test_a_platform_without_a_runtime_says_which_ones_have_it(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('linux-arm64');

        (new ModelFiles($this->directory, 'solaris-sparc'))->pending();
    }

    /**
     * With the real model. Run "php artisan laranon:install-model" in an
     * application and give its storage/app/laranon here to run it.
     */
    public function test_the_model_tells_names_from_words(): void
    {
        $path = getenv('LARANON_MODEL_PATH');

        if ($path === false || ! extension_loaded('ffi')) {
            $this->markTestSkipped('Needs LARANON_MODEL_PATH, with the model installed, and the FFI extension.');
        }

        $this->app->forgetInstance(NameReader::class);
        $this->app->forgetInstance(Anonymizer::class);
        $this->app->bind(ModelFiles::class, fn () => new ModelFiles($path));

        foreach ([
            'El Consejo de Ministros aprobó el Real Decreto y Félix Bolaños García lo firmó.' => 'El Consejo de Ministros aprobó el Real Decreto y «PER_M_1» «AP_1» «AP_2» lo firmó.',
            'Juan Campo compró la finca. El Campo de Gibraltar no le interesa.' => '«PER_M_1» «AP_1» compró la finca. El Campo de Gibraltar no le interesa.',
            'DOÑA MARÍA PÉREZ-REVERTE GIL, PROCURADORA DE LOS TRIBUNALES' => 'DOÑA «PER_F_1» «AP_1» «AP_2», PROCURADORA DE LOS TRIBUNALES',
            'La senyora Meritxell Cerqueda Naudi va signar el conveni amb el Consell General.' => 'La senyora «PER_F_1» «AP_1» «AP_2» va signar el conveni amb el Consell General.',
        ] as $text => $expected) {
            $result = $this->app->make('laranon')->nameModel()->anonymize($text);

            $this->assertSame($expected, $result->text);
            $this->assertSame($text, $result->restore($result->text));
        }
    }
}
