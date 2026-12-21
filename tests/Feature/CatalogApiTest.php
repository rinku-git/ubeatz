<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Models\Artist;
use App\Models\Song;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CatalogApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('b2');
    }

    public function test_catalog_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/artists')->assertUnauthorized();
        $this->getJson('/api/v1/albums')->assertUnauthorized();
        $this->getJson('/api/v1/songs')->assertUnauthorized();
    }

    public function test_artists_can_be_listed_and_searched(): void
    {
        Artist::factory()->create(['name' => 'Anuel AA']);
        Artist::factory()->create(['name' => 'Bad Bunny']);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/artists')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/artists?search=anuel')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Anuel AA');
    }

    public function test_an_artist_can_be_shown_with_its_albums(): void
    {
        $artist = Artist::factory()->create();
        $album = Album::factory()->create(['artist_id' => $artist->id]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/artists/'.$artist->id)
            ->assertOk()
            ->assertJsonPath('data.id', $artist->id)
            ->assertJsonPath('data.albums_count', 1)
            ->assertJsonPath('data.albums.0.id', $album->id);
    }

    public function test_albums_can_be_filtered_by_artist(): void
    {
        $artist = Artist::factory()->create();
        $other = Artist::factory()->create();

        Album::factory()->create(['artist_id' => $artist->id]);
        Album::factory()->create(['artist_id' => $other->id]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/albums?artist_id='.$artist->id)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_songs_can_be_searched_by_title(): void
    {
        $artist = Artist::factory()->create();
        $album = Album::factory()->create(['artist_id' => $artist->id]);

        Song::factory()->create(['title' => 'China', 'artist_id' => $artist->id, 'album_id' => $album->id]);
        Song::factory()->create(['title' => 'Little Demon', 'artist_id' => $artist->id, 'album_id' => $album->id]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/songs?search=china')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'China');
    }

    public function test_a_song_detail_includes_signed_download_urls(): void
    {
        $song = Song::factory()->create([
            'file_path' => 'songs/1.mp3',
            'lyrics_path' => 'songs/1.lrc',
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/songs/'.$song->id)
            ->assertOk()
            ->assertJsonPath('data.download_url', fn ($url) => str_contains((string) $url, 'songs/1.mp3'))
            ->assertJsonPath('data.lyrics_url', fn ($url) => str_contains((string) $url, 'songs/1.lrc'));
    }

    public function test_a_song_without_files_returns_null_urls(): void
    {
        $song = Song::factory()->create();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/songs/'.$song->id)
            ->assertOk()
            ->assertJsonPath('data.download_url', null)
            ->assertJsonPath('data.lyrics_url', null);
    }
}
