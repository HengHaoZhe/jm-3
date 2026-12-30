<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class MangaDownloadService
{
  private string $downloaderDirectory;
  private string $downloadDirectory;
  private string $mangaDirectory;

  public function __construct()
  {
    // Directory containing the Python downloader script.
    $this->downloaderDirectory = base_path('scripts/downloader');

    // Temporary download directory.
    $this->downloadDirectory = config('manga.temp_path');

    // Permanent manga storage directory.
    $this->mangaDirectory = config('manga.storage_path');

    // Ensure both directories exist.
    File::ensureDirectoryExists($this->downloadDirectory);

    File::ensureDirectoryExists($this->mangaDirectory);
  }

  /**
   * Download an album and move the resulting
   * files into the permanent manga directory.
   */
  public function download(string $albumId): array
  {
    $workingDirectory = $this->downloadDirectory . DIRECTORY_SEPARATOR . $albumId . '-' . uniqid();
    File::ensureDirectoryExists($workingDirectory);
    $process = new Process(['py', '-X', 'utf8', $this->downloaderDirectory . DIRECTORY_SEPARATOR . 'jm-downloader.py', $albumId], $workingDirectory, [
      'JM_USERNAME' => config('manga.jm_username') ?: '',
      'JM_PASSWORD' => config('manga.jm_password') ?: '',
    ]);
    $process->setTimeout(null);
    $process->run();
    $result = ['status' => $process->isSuccessful() ? 'completed' : 'failed', 'failures' => []];
    foreach (preg_split('/\R/', $process->getOutput()) as $line) {
      if (str_starts_with($line, 'JM_RESULT:')) {
        $result = json_decode(substr($line, 10), true) ?: $result;
      }
    }
    if (!$process->isSuccessful()) {
      $result['failures'][] = ['error' => $process->getErrorOutput() ?: $process->getOutput()];
    }
    foreach ($result['failures'] as $failure) {
      logger()->warning('ALBUM DOWNLOAD: missing content', ['album_id' => $albumId] + $failure);
    }
    if ($result['status'] === 'partial' && empty($result['failures'])) {
      logger()->warning('ALBUM DOWNLOAD: incomplete; missing content was not identified', ['album_id' => $albumId]);
    }
    $destination = $this->mangaDirectory . DIRECTORY_SEPARATOR . $albumId;
    File::ensureDirectoryExists($destination);
    $directories = File::directories($workingDirectory);
    // jmcomic normally creates a single album wrapper directory.
    $source = count($directories) === 1 ? $directories[0] : $workingDirectory;
    if ($result['status'] === 'partial') {
      $result['backup_directory'] = $this->replaceWithPartialDownload($source, $destination, $workingDirectory);
      $result['working_directory'] = $workingDirectory;
      return $result;
    }
    foreach (File::allFiles($source) as $file) {
      if (!@getimagesize($file->getPathname())) {
        continue;
      }
      $relative = substr($file->getPathname(), strlen($source) + 1);
      $target = $destination . DIRECTORY_SEPARATOR . $relative;
      File::ensureDirectoryExists(dirname($target));
      if (is_file($target) && @getimagesize($target)) {
        continue;
      }
      if (!File::copy($file->getPathname(), $target)) {
        throw new RuntimeException("Could not copy downloaded file: {$relative}. Temporary files remain in {$workingDirectory}");
      }
    }
    $result['working_directory'] = $workingDirectory;
    return $result;
  }

  /** Stage and swap a partial download, keeping the previous album for recovery. */
  public function replaceWithPartialDownload(string $source, string $destination, string $workingDirectory): ?string
  {
    $stage = $destination . '-stage-' . uniqid();
    $backup = $destination . '-backup-' . uniqid();
    File::ensureDirectoryExists($stage);
    $count = 0;
    try {
      foreach (File::allFiles($source) as $file) {
        if (!@getimagesize($file->getPathname())) {
          continue;
        }
        $relative = substr($file->getPathname(), strlen($source) + 1);
        $target = $stage . DIRECTORY_SEPARATOR . $relative;
        File::ensureDirectoryExists(dirname($target));
        if (!File::copy($file->getPathname(), $target)) {
          throw new RuntimeException("Could not stage downloaded file: {$relative}");
        }
        $count++;
      }
      if ($count === 0) {
        throw new RuntimeException("No valid images in partial download. Temporary files remain in {$workingDirectory}");
      }
      $hadDestination = File::isDirectory($destination);
      if ($hadDestination && !File::moveDirectory($destination, $backup)) {
        throw new RuntimeException("Could not back up existing album: {$destination}");
      }
      if (!File::moveDirectory($stage, $destination)) {
        if ($hadDestination && !File::moveDirectory($backup, $destination)) {
          throw new RuntimeException("Could not install partial download or restore album. Backup: {$backup}");
        }
        throw new RuntimeException("Could not install partial download. Temporary files remain in {$workingDirectory}");
      }
      logger()->info('ALBUM DOWNLOAD: partial folders replaced', ['images' => $count, 'backup_directory' => $hadDestination ? $backup : null]);
      return $hadDestination ? $backup : null;
    } finally {
      if (File::isDirectory($stage)) {
        File::deleteDirectory($stage);
      }
    }
  }
}
