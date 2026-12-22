<?php

namespace Tests\Feature;

use App\Services\B2Uploader;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Throwable;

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

    public function test_reports_each_settled_file_to_the_callback(): void
    {
        $source = $this->directory.'/song.mp3';
        file_put_contents($source, 'dummy audio');

        $settled = [];

        $errors = app(B2Uploader::class)->uploadMany([
            'songs/1.mp3' => $source,
            'songs/2.mp3' => $this->directory.'/missing.mp3',
        ], function (string $key, ?Throwable $error) use (&$settled): void {
            $settled[$key] = $error === null;
        });

        $this->assertArrayNotHasKey('songs/1.mp3', $errors);
        $this->assertArrayHasKey('songs/2.mp3', $errors);
        $this->assertSame(['songs/1.mp3' => true, 'songs/2.mp3' => false], $settled);
    }

    public function test_uploading_an_empty_batch_does_nothing(): void
    {
        $this->assertSame([], app(B2Uploader::class)->uploadMany([]));
    }
}
