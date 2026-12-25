<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class ImporterProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $this->registerPermissions((string) trans('ext-importer::settings.rights'), ['import' => (string) trans('ext-importer::settings.right_import')]);
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), Rules::form()));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        $this->registerCommands([UnpackCommand::class]);
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->call(Work::tend(...))->everyMinute()->name('importer:tend')->withoutOverlapping(5);
            $schedule->call(Work::tidy(...))->hourly()->name('importer:tidy')->withoutOverlapping(5);
            // A command starts the whole panel anew, so it is only for an archive that waits. Each archive is taken by one command only,
            // and a lock over all of them would keep the next one waiting after a restart.
            $schedule->command('importer:unpack')->everyMinute()->when(UnpackCommand::waits(...))->runInBackground();
        });
    }
}
