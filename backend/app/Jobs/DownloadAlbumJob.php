<?php

namespace App\Jobs;

use App\Models\Album;
use App\Services\MangaDownloadService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;
use App\Services\AlbumImportService;

class DownloadAlbumJob implements ShouldQueue
{
  use Queueable, InteractsWithQueue, SerializesModels;

  /**
   * Number of attempts.
   */
  public int $tries = 3;

  /**
   * Timeout in seconds.
   */
  public int $timeout = 36000;

  /**
   * Create a new job instance.
   */
  public function __construct(
    public Album $album
  ) {}

  public function middleware(): array
  {
    return [(new \Illuminate\Queue\Middleware\WithoutOverlapping('album:' . $this->album->album_id))->expireAfter($this->timeout + 60)];
  }

  /**
   * Execute the job.
   */
  public function handle(MangaDownloadService $downloadService, AlbumImportService $importService): void
  {
    $albumId = $this->album->album_id;
    $jobStart = microtime(true);

    logger()->info('ALBUM JOB: started', [
      'album_id' => $albumId,
    ]);

    try {
      $statusUpdateStart = microtime(true);
      $this->album->update([
        'status' => Album::STATUS_DOWNLOADING,
      ]);
      logger()->info('ALBUM JOB: status set to downloading', [
        'album_id' => $albumId,
        'status_update_time' => microtime(true) - $statusUpdateStart,
      ]);

      $downloadStart = microtime(true);
      $result = $downloadService->download($albumId);
      $downloadDuration = microtime(true) - $downloadStart;

      $importStart = microtime(true);
      $importService->import($this->album);
      if (!$this->album->pages()->exists()) {
        throw new \RuntimeException("No image files found for album {$albumId}.");
      }
      $importDuration = microtime(true) - $importStart;

      $completeStart = microtime(true);
      $this->album->update([
        'status' => $result['status'] === 'completed' ? Album::STATUS_COMPLETED : Album::STATUS_PARTIAL,
        'download_errors' => $result['failures'],
      ]);
      if (!empty($result['backup_directory'])) {
        \Illuminate\Support\Facades\File::deleteDirectory($result['backup_directory']);
      }
      if ($result['status'] !== 'failed') {
        \Illuminate\Support\Facades\File::deleteDirectory($result['working_directory']);
      }
      $completeUpdateTime = microtime(true) - $completeStart;

      logger()->info('ALBUM JOB: completed', [
        'album_id' => $albumId,
        'status' => $result['status'],
        'missing_count' => count($result['failures']),
        'download_duration' => $downloadDuration,
        'page_import_duration' => $importDuration,
        'completed_status_update_time' => $completeUpdateTime,
        'total_job_duration' => microtime(true) - $jobStart,
      ]);
    } catch (Throwable $e) {
      $failureStart = microtime(true);
      $this->album->update([
        'status' => $this->album->pages()->exists() ? Album::STATUS_PARTIAL : Album::STATUS_FAILED,
      ]);
      logger()->error('ALBUM JOB: failed', [
        'album_id' => $albumId,
        'failure_status_update_time' => microtime(true) - $failureStart,
        'total_job_duration' => microtime(true) - $jobStart,
        'exception' => $e->getMessage(),
      ]);
      throw $e;
    }
  }
}
