<?php

namespace App\Filament\Pages;

use App\Models\ImportRun;
use App\Services\CatalogImporter;
use App\Services\ImportRunner;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use RuntimeException;

class ImportCatalog extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::FolderArrowDown;

    protected static ?string $navigationLabel = 'Importar catálogo';

    protected static ?string $title = 'Importar catálogo';

    protected static ?int $navigationSort = 90;

    protected string $view = 'filament.pages.import-catalog';

    public function activeRun(): ?ImportRun
    {
        return ImportRun::query()->active()->latest()->first();
    }

    /**
     * @return Collection<int, ImportRun>
     */
    public function runs(): Collection
    {
        return ImportRun::query()->with('user')->latest()->limit(10)->get();
    }

    public function libraryPath(): ?string
    {
        return config('ubeatz.library.path');
    }

    public function libraryAvailable(): bool
    {
        $path = $this->libraryPath();

        return $path !== null && is_dir($path);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('import')
                ->label('Importar')
                ->icon(Heroicon::ArrowUpTray)
                ->form([
                    TextInput::make('path')
                        ->label('Ruta de la biblioteca')
                        ->required()
                        ->default(config('ubeatz.library.path')),
                    Toggle::make('delete')
                        ->label('Borrar archivos locales tras subir')
                        ->helperText('Libera espacio en disco después de confirmar la subida a B2.')
                        ->default(false),
                    Toggle::make('dry_run')
                        ->label('Solo simular (dry-run)')
                        ->helperText('Muestra cuántos artistas, álbumes y canciones se importarían, sin subir nada.')
                        ->default(false),
                ])
                ->action(function (array $data, CatalogImporter $importer, ImportRunner $runner): void {
                    $path = rtrim($data['path'], '/\\');

                    if (! is_dir($path)) {
                        Notification::make()
                            ->title('Ruta no encontrada')
                            ->body("No existe la carpeta: {$path}")
                            ->danger()
                            ->send();

                        return;
                    }

                    if ($data['dry_run']) {
                        $stats = $importer->preview($path);

                        Notification::make()
                            ->title('Resultado de la simulación')
                            ->body("{$stats['artists']} artistas, {$stats['albums']} álbumes, {$stats['songs']} canciones ({$stats['lyrics']} con letra).")
                            ->success()
                            ->send();

                        return;
                    }

                    try {
                        $runner->start($path, (bool) $data['delete'], user: auth()->user());
                    } catch (RuntimeException $e) {
                        Notification::make()
                            ->title('Importación no iniciada')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Importación encolada')
                        ->body('El proceso comenzará en segundo plano. Mantén el worker de colas en ejecución (`php artisan queue:work`).')
                        ->success()
                        ->send();
                }),
            Action::make('retry-failed')
                ->label('Reintentar fallidas')
                ->icon(Heroicon::ArrowPath)
                ->color('warning')
                ->visible(fn (ImportRunner $runner): bool => ImportRun::query()->whereNotNull('failed_song_ids')->exists())
                ->requiresConfirmation()
                ->modalDescription('Se reencolarán las canciones que fallaron en la última importación con errores. Requiere el worker de colas activo.')
                ->action(function (ImportRunner $runner): void {
                    try {
                        $run = $runner->retryFailed(auth()->user());
                    } catch (RuntimeException $e) {
                        Notification::make()
                            ->title('No se pudo reintentar')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    if ($run === null || $run->total_songs === 0) {
                        Notification::make()
                            ->title('Nada que reintentar')
                            ->body('No hay canciones fallidas pendientes.')
                            ->info()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Reintento encolado')
                        ->body("Se reencolaron {$run->total_songs} canciones.")
                        ->success()
                        ->send();
                }),
        ];
    }
}
