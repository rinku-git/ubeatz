<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\SongDetailResource;
use App\Http\Resources\SongResource;
use App\Models\Song;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SongController extends Controller
{
    /**
     * List songs, optionally filtered by artist, album or title.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(100, max(1, $request->integer('per_page', 20)));

        $songs = Song::query()
            ->with('artist', 'album')
            ->when(
                $request->filled('artist_id'),
                fn ($query) => $query->where('artist_id', $request->integer('artist_id')),
            )
            ->when(
                $request->filled('album_id'),
                fn ($query) => $query->where('album_id', $request->integer('album_id')),
            )
            ->when(
                $request->filled('search'),
                fn ($query) => $query->whereRaw('lower(title) like ?', ['%'.mb_strtolower((string) $request->input('search')).'%']),
            )
            ->when(
                $request->filled('genre'),
                fn ($query) => $query->where('genre', $request->input('genre')),
            )
            ->orderBy('album_id')
            ->orderBy('disc_number')
            ->orderBy('track_number')
            ->paginate($perPage);

        return SongResource::collection($songs);
    }

    /**
     * Show a single song with its signed download and lyrics URLs.
     */
    public function show(Song $song): SongDetailResource
    {
        return new SongDetailResource($song->load('artist', 'album'));
    }
}
