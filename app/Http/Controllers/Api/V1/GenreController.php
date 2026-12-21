<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\SignedUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class GenreController extends Controller
{
    /**
     * List distinct song genres with song counts and a representative cover.
     */
    public function index(): JsonResponse
    {
        $rows = DB::select(<<<'SQL'
            SELECT s.genre,
                   COUNT(*) AS songs_count,
                   (
                       SELECT a.cover_path
                       FROM songs s2
                       JOIN albums a ON a.id = s2.album_id
                       WHERE s2.genre = s.genre
                         AND a.cover_path IS NOT NULL
                       ORDER BY s2.id
                       LIMIT 1
                   ) AS cover_path
            FROM songs s
            WHERE s.genre IS NOT NULL
              AND s.genre <> ''
            GROUP BY s.genre
            ORDER BY songs_count DESC, s.genre ASC
        SQL);

        $data = array_map(
            static fn (object $row): array => [
                'name' => $row->genre,
                'songs_count' => (int) $row->songs_count,
                'cover_url' => SignedUrl::make($row->cover_path),
            ],
            $rows,
        );

        return response()->json(['data' => $data]);
    }
}
