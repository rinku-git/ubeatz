<?php

namespace App\Filament\Resources\Songs\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class SongForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('album_id')
                    ->label('Álbum')
                    ->relationship('album', 'title')
                    ->required()
                    ->searchable()
                    ->preload(),
                TextInput::make('title')
                    ->label('Título')
                    ->required()
                    ->maxLength(255),
                TextInput::make('track_number')
                    ->label('Nº de pista')
                    ->numeric()
                    ->minValue(1),
                TextInput::make('disc_number')
                    ->label('Nº de disco')
                    ->numeric()
                    ->minValue(1)
                    ->default(1),
                TextInput::make('duration')
                    ->label('Duración (segundos)')
                    ->numeric()
                    ->minValue(0),
                TextInput::make('genre')
                    ->label('Género')
                    ->maxLength(255),
            ]);
    }
}
