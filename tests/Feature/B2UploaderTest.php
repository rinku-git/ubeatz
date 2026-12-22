<?php

namespace Tests\Feature;

use App\Services\B2Uploader;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class B2UploaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('b2');

        $this->directory = sys_get_temp_dir().'/ubeatz-uploader-'.uniqid();
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);

        parent::tearDown();
    }

    public function test_uploads_files_and_reports_unreadable_paths(): void
    {
        $source = $this->directory.'/song.mp3';
        file_put_contents($source, 'dummy audio');

        $errors = app(B2Uploader::class)->uploadMany([
            'songs/1.mp3' => $source,
            'songs/2.mp3' => $this->directory.'/missing.mp3',
        ]);

        $this->assertArrayNotHasKey('songs/1.mp3', $errors);
        $this->assertArrayHasKey('songs/2.mp3', $errors);
        $this->assertSame('dummy audio', Storage::disk('b2')->get('songs/1.mp3'));
    }

    public function test_uploading_an_empty_batch_does_nothing(): void
    {
        $this->assertSame([], app(B2Uploader::class)->uploadMany([]));
    }
}
