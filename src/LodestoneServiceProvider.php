<?php

namespace Divoto\Lodestone;

use Closure;
use Divoto\Lodestone\Connection\VectorConnections;
use Divoto\Lodestone\Connection\VectorSqliteConnection;
use Divoto\Lodestone\Connection\VectorSqliteConnector;
use Divoto\Lodestone\Console\BuildCommand;
use Divoto\Lodestone\Console\DoctorCommand;
use Divoto\Lodestone\Console\IngestCommand;
use Divoto\Lodestone\Console\InstallCommand;
use Divoto\Lodestone\Console\QuantizeCommand;
use Divoto\Lodestone\Console\StatusCommand;
use Divoto\Lodestone\Console\SwapCommand;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Embedders\LaravelAiEmbedder;
use Divoto\Lodestone\Ingest\Embedders\TransformersEmbedder;
use Divoto\Lodestone\View\Chat;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class LodestoneServiceProvider extends ServiceProvider
{
    private static ?Closure $resolver = null;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/lodestone.php', 'lodestone');

        // An application may set only some of these.
        config(['lodestone.chat' => config('lodestone.chat', []) + (require __DIR__.'/../config/lodestone.php')['chat']]);

        $this->app->bind('db.connector.sqlite', VectorSqliteConnector::class);
        $this->registerConnectionResolver();

        // An older published config file has no driver.
        $this->app->bind(Embedder::class, fn () => match ($driver = config('lodestone.embedder.driver') ?? 'laravel-ai') {
            'laravel-ai' => LaravelAiEmbedder::make(
                config('lodestone.embedder.provider'),
                config('lodestone.embedder.model'),
                config('lodestone.embedder.dimensions'),
            ),
            'transformers' => TransformersEmbedder::make(
                config('lodestone.embedder.model') ?? TransformersEmbedder::DEFAULT_MODEL,
                config('lodestone.embedder.dimensions'),
            ),
            default => throw new InvalidArgumentException("The embedder driver [{$driver}] does not exist. Use 'laravel-ai' or 'transformers'."),
        });
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'lodestone');
        Blade::componentNamespace('Divoto\\Lodestone\\View', 'lodestone');
        Blade::directive('lodestoneChat', fn (string $options) => '<?php echo \\'.Chat::class."::show({$options}); ?>");

        if (config('lodestone.chat.indexes') !== []) {
            $this->loadRoutesFrom(__DIR__.'/../routes/chat.php');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/lodestone.php' => config_path('lodestone.php'),
            ], 'lodestone-config');
            $this->publishes([
                __DIR__.'/../resources/views' => resource_path('views/vendor/lodestone'),
            ], 'lodestone-views');

            $this->commands([
                BuildCommand::class,
                DoctorCommand::class,
                IngestCommand::class,
                InstallCommand::class,
                QuantizeCommand::class,
                StatusCommand::class,
                SwapCommand::class,
            ]);
        }
    }

    /** Resolvers are static, so keep any other package's and never wrap our own twice. */
    private function registerConnectionResolver(): void
    {
        $previous = Connection::getResolver('sqlite');

        if ($previous !== null && $previous === self::$resolver) {
            return;
        }

        Connection::resolverFor('sqlite', self::$resolver = static function ($pdo, $database, $prefix, $config) use ($previous) {
            if (app(VectorConnections::class)->includes($config)) {
                return new VectorSqliteConnection($pdo, $database, $prefix, $config);
            }

            return $previous
                ? $previous($pdo, $database, $prefix, $config)
                : new SQLiteConnection($pdo, $database, $prefix, $config);
        });
    }
}
