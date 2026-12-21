<?php

namespace App\Filament\Resources\Albums\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class AlbumForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('artist_id')
                    ->label('Artista')
                    ->relationship('artist', 'name')
                    ->required()
                    ->searchable()
                    ->preload(),
                TextInput::make('title')
                    ->label('Título')
                    ->required()
                    ->maxLength(255),
                TextInput::make('year')
                    ->label('Año')
                    ->numeric()
                    ->minValue(1900)
                    ->maxValue(2100),
            ]);
    }
}
