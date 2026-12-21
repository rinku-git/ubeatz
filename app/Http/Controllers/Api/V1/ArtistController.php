<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ArtistResource;
use App\Models\Artist;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ArtistController extends Controller
{
    /**
     * List artists, optionally filtered by name.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(100, max(1, $request->integer('per_page', 20)));

        $artists = Artist::query()
            ->when(
                $request->filled('search'),
                fn ($query) => $query->whereRaw('lower(name) like ?', ['%'.mb_strtolower((string) $request->input('search')).'%']),
            )
            ->withCount('albums')
            ->orderBy('name')
            ->paginate($perPage);

        return ArtistResource::collection($artists);
    }

    /**
     * Show a single artist with their albums.
     */
    public function show(Artist $artist): ArtistResource
    {
        return new ArtistResource($artist->loadCount('albums')->load('albums'));
    }
}
