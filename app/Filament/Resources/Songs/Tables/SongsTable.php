<?php

namespace App\Filament\Resources\Songs\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SongsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label('Título')
                    ->searchable(),
                TextColumn::make('artist.name')
                    ->label('Artista')
                    ->searchable(),
                TextColumn::make('album.title')
                    ->label('Álbum')
                    ->searchable(),
                TextColumn::make('disc_number')
                    ->label('Disco')
                    ->sortable(),
                TextColumn::make('track_number')
                    ->label('Pista')
                    ->sortable(),
                TextColumn::make('duration')
                    ->label('Duración')
                    ->formatStateUsing(fn (?int $state): string => $state === null ? '—' : gmdate('i:s', $state)),
                TextColumn::make('genre')
                    ->label('Género')
                    ->searchable()
                    ->toggleable(),
                IconColumn::make('file_path')
                    ->label('Archivo')
                    ->boolean(),
                IconColumn::make('lyrics_path')
                    ->label('Letra')
                    ->boolean(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
