<?php

namespace App\Filament\Pages;

use App\Jobs\ImportCatalogJob;
use App\Services\CatalogImporter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class ImportCatalog extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::FolderArrowDown;

    protected static ?string $navigationLabel = 'Importar catálogo';

    protected static ?string $title = 'Importar catálogo';

    protected static ?int $navigationSort = 90;

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Importar biblioteca local')
                    ->description('Escanea tu carpeta de música (deemix), lee los metadatos de cada pista y sube los archivos a Backblaze B2. El proceso se ejecuta en segundo plano a través de la cola de trabajos.')
                    ->schema([]),
            ]);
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
                ->action(function (array $data, CatalogImporter $importer): void {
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

                    ImportCatalogJob::dispatch($path, (bool) $data['delete']);

                    Notification::make()
                        ->title('Importación encolada')
                        ->body('El proceso comenzará en segundo plano. Mantén el worker de colas en ejecución (`php artisan queue:work`).')
                        ->success()
                        ->send();
                }),
        ];
    }
}
