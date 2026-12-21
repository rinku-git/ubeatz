<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AlbumResource;
use App\Models\Album;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AlbumController extends Controller
{
    /**
     * List albums, optionally filtered by artist and title.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(100, max(1, $request->integer('per_page', 20)));

        $albums = Album::query()
            ->with('artist')
            ->withCount('songs')
            ->when(
                $request->filled('artist_id'),
                fn ($query) => $query->where('artist_id', $request->integer('artist_id')),
            )
            ->when(
                $request->filled('search'),
                fn ($query) => $query->whereRaw('lower(title) like ?', ['%'.mb_strtolower((string) $request->input('search')).'%']),
            )
            ->when(
                $request->filled('genre'),
                fn ($query) => $query->whereHas('songs', fn ($q) => $q->where('genre', $request->input('genre'))),
            )
            ->orderBy('title')
            ->paginate($perPage);

        return AlbumResource::collection($albums);
    }

    /**
     * Show a single album with its songs.
     */
    public function show(Album $album): AlbumResource
    {
        return new AlbumResource($album->loadCount('songs')->load('artist', 'songs'));
    }
}
