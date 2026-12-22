<?php

namespace EduLazaro\Laranon;

use EduLazaro\Laranon\Console\InstallModelCommand;
use EduLazaro\Laranon\Console\ScanCommand;
use EduLazaro\Laranon\Contracts\LanguageScoped;
use EduLazaro\Laranon\Contracts\NameReader;
use EduLazaro\Laranon\Contracts\VaultStore;
use EduLazaro\Laranon\Integrations\HttpMacro;
use EduLazaro\Laranon\NameModel\ModelFiles;
use EduLazaro\Laranon\NameModel\ModelReader;
use EduLazaro\Laranon\NameModel\NameFilter;
use EduLazaro\Laranon\Strategies\FakerStrategy;
use EduLazaro\Laranon\Strategies\RedactStrategy;
use EduLazaro\Laranon\Strategies\TokenStrategy;
use EduLazaro\Laranon\Vault\ArrayVaultStore;
use EduLazaro\Laranon\Vault\CacheVaultStore;
use EduLazaro\Laranon\Vault\DatabaseVaultStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\ServiceProvider;

class LaranonServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/laranon.php', 'laranon');

        $this->app->singleton(VaultStore::class, function ($app) {
            $config = $app['config']['laranon.vault'] ?? [];

            return match ($config['store'] ?? 'cache') {
                'array' => new ArrayVaultStore(),
                'database' => new DatabaseVaultStore(
                    $app['db']->connection(),
                    $config['table'] ?? 'laranon_vaults',
                    $config['ttl'] ?? null,
                ),
                default => new CacheVaultStore(
                    $app['cache']->store(),
                    $config['cache_prefix'] ?? 'laranon:',
                    $config['ttl'] ?? null,
                ),
            };
        });

        $this->app->bind(ModelFiles::class, fn () => new ModelFiles(storage_path('app/laranon')));

        $this->app->singleton(NameReader::class, ModelReader::class);

        $this->app->singleton(Anonymizer::class, function ($app) {
            $config = $app['config']['laranon'] ?? [];
            $locks = $app['cache']->store()->getStore();

            [$recognizers, $languageRecognizers] = $this->buildRecognizers($config);

            return new Anonymizer(
                recognizers: $recognizers,
                strategies: $this->buildStrategies($config),
                defaultStrategy: $config['strategy'] ?? 'token',
                vault: $app->make(VaultStore::class),
                ttl: $config['vault']['ttl'] ?? null,
                locks: $locks instanceof LockProvider ? $locks : null,
                lockWait: $config['vault']['lock_wait'] ?? 10,
                languageRecognizers: $languageRecognizers,
                nameFilter: new NameFilter($app->make(NameReader::class), $config['data_path'] ?? null),
            );
        });

        $this->app->alias(Anonymizer::class, 'laranon');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/laranon.php' => config_path('laranon.php'),
        ], 'laranon-config');

        $this->publishes([
            __DIR__ . '/../database/migrations/create_laranon_vaults_table.php.stub' => database_path(
                'migrations/' . date('Y_m_d_His') . '_create_laranon_vaults_table.php',
            ),
        ], 'laranon-migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([ScanCommand::class, InstallModelCommand::class]);
        }

        HttpMacro::register();
    }

    /**
     * The recognizers that run on every text, and by language code the ones
     * that depend on the text's language (see LanguageScoped).
     *
     * @return array{0: array<int, \EduLazaro\Laranon\Contracts\Recognizer>, 1: array<string, array<int, \EduLazaro\Laranon\Contracts\Recognizer>>}
     */
    protected function buildRecognizers(array $config): array
    {
        $recognizers = [];
        $languageRecognizers = [];

        foreach ($config['universal'] ?? [] as $class) {
            $recognizers[] = $this->app->make($class);
        }

        foreach ($config['locales'] ?? [] as $locale) {
            $packClass = $config['packs'][$locale] ?? null;

            if (! $packClass) {
                continue;
            }

            $pack = new $packClass($config['data_path'] ?? null);

            foreach ($pack->recognizers() as $recognizer) {
                if ($recognizer instanceof LanguageScoped) {
                    $languageRecognizers[$pack->locale()][] = $recognizer;
                } else {
                    $recognizers[] = $recognizer;
                }
            }
        }

        return [$recognizers, $languageRecognizers];
    }

    protected function buildStrategies(array $config): array
    {
        $format = $config['token_format'] ?? '«%s_%d»';
        $labels = $config['labels'] ?? [];

        $strategies = [];

        foreach ($config['strategies'] ?? [] as $name => $class) {
            $strategies[$name] = match (true) {
                is_a($class, TokenStrategy::class, true) => new $class($format, $labels, (bool) ($config['gender'] ?? true)),
                is_a($class, FakerStrategy::class, true) => new $class($format, $labels, (bool) ($config['gender'] ?? true)),
                is_a($class, RedactStrategy::class, true) => new $class($labels),
                default => $this->app->make($class),
            };
        }

        return $strategies;
    }
}
