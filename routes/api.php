<?php

use App\Http\Controllers\Api\V1\AlbumController;
use App\Http\Controllers\Api\V1\ArtistController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\GenreController;
use App\Http\Controllers\Api\V1\SongController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware(['auth:sanctum', 'user.active'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);

        Route::get('genres', [GenreController::class, 'index']);

        Route::get('artists', [ArtistController::class, 'index']);
        Route::get('artists/{artist}', [ArtistController::class, 'show']);

        Route::get('albums', [AlbumController::class, 'index']);
        Route::get('albums/{album}', [AlbumController::class, 'show']);

        Route::get('songs', [SongController::class, 'index']);
        Route::get('songs/{song}', [SongController::class, 'show']);
    });
});
