<?php

namespace App\Services;

use App\Models\Album;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use SplFileInfo;

class AlbumImportService
{
  /**
   * Import all image files from an album directory
   * and create the corresponding Page records.
   */
  public function import(Album $album): void
  {
    $albumId = $album->album_id;
    $importStart = microtime(true);
    $albumDirectory = config('manga.storage_path') . DIRECTORY_SEPARATOR . $albumId;

    if (!File::isDirectory($albumDirectory)) {
      $this->clearPages($album, $albumId, $importStart, 'album directory does not exist');
      return;
    }

    $scanStart = microtime(true);
    $files = $this->findImageFiles($albumDirectory);
    $fileScanDuration = microtime(true) - $scanStart;

    if (empty($files)) {
      $this->clearPages($album, $albumId, $importStart, 'no image files found');
      return;
    }

    $sortStart = microtime(true);
    $files = $this->sortFiles($files, $albumDirectory);
    $fileSortDuration = microtime(true) - $sortStart;

    $prepareStart = microtime(true);
    $pageRows = [];
    $sortOrder = 1;
    $timestamp = now();

    foreach ($files as $file) {
      $pageRows[] = [
        'album_id' => $album->album_id,
        'sort_order' => $sortOrder,
        'file_path' => $this->getRelativePath($file, $albumDirectory),
        'created_at' => $timestamp,
        'updated_at' => $timestamp,
      ];
      $sortOrder++;
    }
    $pagePreparationDuration = microtime(true) - $prepareStart;

    $insertStart = microtime(true);
    $chunkCount = 0;

    DB::transaction(function () use ($album, $pageRows, $timestamp, &$chunkCount) {
      $existingPages = $album->pages()->get();
      $existing = $existingPages->keyBy('file_path');
      $retainedIds = [];
      // Move existing sort orders out of the way of the unique constraint.
      $offset = (int) $album->pages()->max('sort_order') + count($pageRows) + 1;
      DB::table('pages')->where('album_id', $album->album_id)->increment('sort_order', $offset);
      $order = 1;
      foreach ($pageRows as $row) {
        $page = $existing->pull($row['file_path']);
        if ($page) {
          DB::table('pages')->where('id', $page->id)->update(['sort_order' => $order, 'updated_at' => $timestamp]);
          $retainedIds[] = $page->id;
        } else {
          $row['sort_order'] = $order;
          DB::table('pages')->insert($row);
        }
        $order++;
      }
      // Remove missing paths and any duplicate records for the same path.
      $removedIds = $existingPages->pluck('id')->diff($retainedIds);
      DB::table('pages')->whereIn('id', $removedIds)->delete();
      $album->update(['page_count' => $order - 1]);
    });
    $pageInsertDuration = microtime(true) - $insertStart;

    logger()->info('ALBUM IMPORT: complete', [
      'album_id' => $albumId,
      'files_processed' => count($files),
      'pages_processed' => count($pageRows),
      'page_preparation_duration' => $pagePreparationDuration,
      'bulk_insert_duration' => $pageInsertDuration,
      'insert_chunks' => $chunkCount,
      'total_page_import_duration' => microtime(true) - $importStart,
    ]);
  }

  private function clearPages(Album $album, string $albumId, float $importStart, string $reason): void
  {
    DB::transaction(function () use ($album) {
      $album->pages()->delete();

      $album->update([
        'page_count' => 0,
      ]);
    });

    logger()->info('ALBUM IMPORT: completed with no pages', [
      'album_id' => $albumId,
      'reason' => $reason,
      'files_processed' => 0,
      'pages_processed' => 0,
      'total_page_import_duration' => microtime(true) - $importStart,
    ]);
  }

  public function countPages(Album $album): int
  {
    $albumDirectory = config('manga.storage_path') . DIRECTORY_SEPARATOR . $album->album_id;

    if (!File::isDirectory($albumDirectory)) {
      throw new RuntimeException("Album directory does not exist: {$albumDirectory}");
    }

    $files = $this->findImageFiles($albumDirectory);

    $pageCount = count($files);

    $album->update([
      'page_count' => $pageCount,
    ]);

    return $pageCount;
  }

  /**
   * Find all supported image files recursively.
   *
   * @return SplFileInfo[]
   */
  private function findImageFiles(string $albumDirectory): array
  {
    $files = File::allFiles($albumDirectory);

    return array_values(array_filter($files, fn(SplFileInfo $file) => $this->isImageFile($file)));
  }

  /**
   * Check whether a file is a supported manga image.
   */
  private function isImageFile(SplFileInfo $file): bool
  {
    return in_array(
      strtolower($file->getExtension()),
      [
        'jpg',
        'jpeg',
        'png',
        'webp',
        'gif',
        'bmp',
      ],
      true
    );
  }

  /**
   * Sort files by their complete relative path.
   *
   * Each directory component is compared naturally.
   * Files inside the same directory are then compared
   * using the same numeric/suffix rules.
   */
  private function sortFiles(array $files, string $albumDirectory): array
  {
    usort(
      $files,
      function (SplFileInfo $a, SplFileInfo $b) use ($albumDirectory) {
        $relativeA = $this->getRelativePath($a, $albumDirectory);

        $relativeB = $this->getRelativePath($b, $albumDirectory);

        $directoryA = dirname($relativeA);
        $directoryB = dirname($relativeB);

        $directoryComparison = $this->comparePaths($directoryA, $directoryB);

        if ($directoryComparison !== 0) {
          return $directoryComparison;
        }

        /*
         * Same directory.
         *
         * Now compare the actual filenames.
         */
        return $this->comparePathComponent(
          pathinfo($a->getFilename(), PATHINFO_FILENAME),
          pathinfo($b->getFilename(), PATHINFO_FILENAME)
        );
      }
    );

    return $files;
  }

  /**
   * Compare two directory paths component by component.
   */
  private function comparePaths(string $pathA, string $pathB): int
  {
    $partsA = $this->splitPath($pathA);
    $partsB = $this->splitPath($pathB);

    $count = min(count($partsA), count($partsB));

    for ($i = 0; $i < $count; $i++) {
      $comparison = $this->comparePathComponent($partsA[$i], $partsB[$i]);

      if ($comparison !== 0) {
        return $comparison;
      }
    }

    /*
     * If one path is a parent of the other,
     * the shorter path comes first.
     */
    return count($partsA) <=> count($partsB);
  }

  /**
   * Split a path into its individual components.
   */
  private function splitPath(string $path): array
  {
    $path = str_replace('\\', '/', $path);

    if ($path === '.' || $path === '') {
      return [];
    }

    return array_values(array_filter(explode('/', $path), fn($part) => $part !== ''));
  }

  /**
   * Compare a single path component.
   *
   * Numeric prefix is compared first.
   *
   * The plain number comes before variants.
   */
  private function comparePathComponent(string $valueA, string $valueB): int
  {
    $infoA = $this->parseNumericComponent($valueA);

    $infoB = $this->parseNumericComponent($valueB);

    if ($infoA !== null && $infoB === null) {
      return -1;
    }

    if ($infoA === null && $infoB !== null) {
      return 1;
    }

    if ($infoA === null && $infoB === null) {
      return strnatcasecmp($valueA, $valueB);
    }

    if ($infoA['number'] !== $infoB['number']) {
      return $infoA['number'] <=> $infoB['number'];
    }

    if ($infoA['suffix'] === '' && $infoB['suffix'] !== '') {
      return -1;
    }

    if ($infoA['suffix'] !== '' && $infoB['suffix'] === '') {
      return 1;
    }

    $suffixComparison = strnatcasecmp($infoA['suffix'], $infoB['suffix']);

    if ($suffixComparison !== 0) {
      return $suffixComparison;
    }

    return strnatcasecmp($infoA['original_suffix'], $infoB['original_suffix']);
  }

  /**
   * Extract numeric prefix and suffix.
   */
  private function parseNumericComponent(string $value): ?array
  {
    if (preg_match('/^(?<number>\d+)(?<suffix>.*)$/u', $value, $matches) !== 1) {
      return null;
    }

    $originalSuffix = $matches['suffix'];

    $normalizedSuffix = preg_replace('/\s+/u', '', $originalSuffix);

    return [
      'number' => (int) $matches['number'],
      // Used to determine the logical ordering.
      'suffix' => $normalizedSuffix,
      // Used to break ties between equivalent variants.
      'original_suffix' => trim($originalSuffix),
    ];
  }

  /**
   * Get the file path relative to the album directory.
   */
  private function getRelativePath(SplFileInfo $file, string $albumDirectory): string
  {
    $relativePath = str_replace($albumDirectory . DIRECTORY_SEPARATOR, '', $file->getPathname());

    // Always use "/" in database paths.
    return str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);
  }
}
