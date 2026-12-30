<?php

namespace Tests\Feature;

use App\Models\Album;
use App\Services\MangaDownloadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class AlbumImportTest extends TestCase
{
  use RefreshDatabase;

  private string $storagePath;

  protected function setUp(): void
  {
    parent::setUp();
    $this->storagePath = storage_path('framework/testing/album-import-' . uniqid());
    config(['manga.storage_path' => $this->storagePath]);
    File::ensureDirectoryExists($this->storagePath . DIRECTORY_SEPARATOR . '123');
  }

  protected function tearDown(): void
  {
    File::deleteDirectory($this->storagePath);
    parent::tearDown();
  }

  public function test_import_synchronizes_page_records_with_files(): void
  {
    $album = Album::create(['album_id' => '123', 'title' => '', 'status' => Album::STATUS_COMPLETED]);
    $kept = $album->pages()->create(['file_path' => '2.jpg', 'sort_order' => 1]);
    $album->pages()->create(['file_path' => 'old.jpg', 'sort_order' => 2]);
    File::put($this->storagePath . '/123/2.jpg', 'image');
    File::put($this->storagePath . '/123/1.jpg', 'image');

    $this->postJson('/api/albums/123/import-pages')->assertOk();

    $pages = $album->fresh()->pages;
    $this->assertSame(['1.jpg', '2.jpg'], $pages->pluck('file_path')->all());
    $this->assertSame($kept->id, $pages[1]->id);
    $this->assertSame(2, $album->fresh()->page_count);

    File::move($this->storagePath . '/123/2.jpg', $this->storagePath . '/123/3.jpg');
    $this->postJson('/api/albums/123/import-pages')->assertOk();
    $this->assertSame(['1.jpg', '3.jpg'], $album->fresh()->pages->pluck('file_path')->all());
    $this->assertDatabaseMissing('pages', ['id' => $kept->id]);
  }

  public function test_import_clears_pages_when_the_album_folder_is_empty_or_missing(): void
  {
    $album = Album::create(['album_id' => '123', 'title' => '', 'status' => Album::STATUS_COMPLETED]);
    $album->pages()->create(['file_path' => 'missing.jpg', 'sort_order' => 1]);
    $album->update(['page_count' => 1]);

    $this->postJson('/api/albums/123/import-pages')->assertOk();
    $this->assertSame(0, $album->fresh()->page_count);
    $this->assertCount(0, $album->fresh()->pages);

    $album->pages()->create(['file_path' => 'missing.jpg', 'sort_order' => 1]);
    File::deleteDirectory($this->storagePath . '/123');
    $this->postJson('/api/albums/123/import-pages')->assertOk();
    $this->assertCount(0, $album->fresh()->pages);
  }

  public function test_partial_download_replaces_album_and_keeps_a_backup_until_import(): void
  {
    config(['manga.temp_path' => $this->storagePath . '/temporary']);
    $source = $this->storagePath . '/download';
    File::ensureDirectoryExists($source . '/chapter');
    File::put($this->storagePath . '/123/old.jpg', 'old');
    File::put($source . '/chapter/1.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/a9kAAAAASUVORK5CYII='));

    $backup = app(MangaDownloadService::class)->replaceWithPartialDownload($source, $this->storagePath . '/123', $source);

    $this->assertFileDoesNotExist($this->storagePath . '/123/old.jpg');
    $this->assertFileExists($this->storagePath . '/123/chapter/1.png');
    $this->assertFileExists($backup . '/old.jpg');
  }

  public function test_empty_partial_download_does_not_replace_existing_album(): void
  {
    config(['manga.temp_path' => $this->storagePath . '/temporary']);
    $source = $this->storagePath . '/download';
    File::ensureDirectoryExists($source);
    File::put($this->storagePath . '/123/old.jpg', 'old');

    try {
      app(MangaDownloadService::class)->replaceWithPartialDownload($source, $this->storagePath . '/123', $source);
      $this->fail('An empty partial download should fail.');
    } catch (\RuntimeException $e) {
      $this->assertStringContainsString('No valid images', $e->getMessage());
    }
    $this->assertFileExists($this->storagePath . '/123/old.jpg');
  }
}
