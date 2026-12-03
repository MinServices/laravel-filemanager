<?php

namespace Min\FileManager\Services;

use Min\FileManager\Events\UnzipCreated;
use Min\FileManager\Events\UnzipFailed;
use Min\FileManager\Events\ZipCreated;
use Min\FileManager\Events\ZipFailed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use ZipArchive;

class Zip
{
    protected $zip;
    protected $request;
    //protected $pathPrefix;

    /**
     * Zip constructor.
     *
     * @param  ZipArchive  $zip
     * @param  Request  $request
     */
    public function __construct(ZipArchive $zip, Request $request)
    {
        $this->zip = $zip;
        $this->request = $request;
        //$this->pathPrefix = Storage::disk($request->input('disk'))->path();
            //->getDriver()
            //->getAdapter()
            //->getPathPrefix();
    }

    /**
     * Create new zip archive
     *
     * @return array
     */
    public function create(): array
    {
        $disk = (string) $this->request->input('disk');
        $basePath = trim((string) ($this->request->input('path') ?? ''), '/');
        $archiveName = $this->resolvedArchiveName();
        $archivePath = $basePath !== '' ? $basePath.'/'.$archiveName : $archiveName;

        if ($this->createArchive()) {
            return [
                'status'  => 'success',
                'code'    => 'zip_created',
                'msg'     => 'zipped',
                'message' => null,
                'data'    => [
                    'disk'         => $disk,
                    'path'         => $basePath,
                    'name'         => $archiveName,
                    'archive_path' => $archivePath,
                ],
                'result'  => [
                    'status'  => 'success',
                    'message' => null,
                ],
            ];
        }

        return [
            'status'  => 'warning',
            'code'    => 'zip_error',
            'msg'     => 'zipError',
            'message' => 'zipError',
            'result'  => [
                'status'  => 'warning',
                'message' => 'zipError',
            ],
        ];
    }

    /**
     * Extract
     *
     * @return array
     */
    public function extract(): array
    {
        $extractedCount = $this->extractArchive();
        if ($extractedCount !== false) {
            $disk = (string) $this->request->input('disk');
            $archivePath = trim((string) $this->request->input('path'), '/');

            return [
                'status'  => 'success',
                'code'    => 'unzipped',
                'msg'     => 'unzipped',
                'message' => null,
                'data'    => [
                    'disk'            => $disk,
                    'path'            => $archivePath,
                    'folder'          => $this->resolvedExtractRelativeFolder($archivePath),
                    'extracted_files' => $extractedCount,
                ],
                'result'  => [
                    'status'  => 'success',
                    'message' => null,
                ],
            ];
        }

        return [
            'status'  => 'warning',
            'code'    => 'zip_error',
            'msg'     => 'zipError',
            'message' => 'zipError',
            'result'  => [
                'status'  => 'warning',
                'message' => 'zipError',
            ],
        ];
    }

    protected function prefixer($path): string
    {
        return Storage::disk($this->request->input('disk'))->path($path);
    }

    protected function resolvedArchiveName(): string
    {
        $rawName = basename(trim((string) $this->request->input('name')));
        if ($rawName === '') {
            return 'archive.zip';
        }
        return str_ends_with(strtolower($rawName), '.zip') ? $rawName : $rawName.'.zip';
    }

    protected function resolvedExtractRelativeFolder(string $archivePath): string
    {
        $parent = dirname($archivePath);
        $parentPrefix = ($parent === '.' || $parent === '') ? '' : $parent.'/';
        $folder = trim((string) ($this->request->input('folder') ?? ''), '/\\');
        if ($folder !== '') {
            return str_contains($folder, '/') ? $folder : $parentPrefix.$folder;
        }
        $stem = pathinfo($archivePath, PATHINFO_FILENAME);
        return $stem !== '' ? $parentPrefix.$stem : trim($parentPrefix, '/');
    }

    /**
     * Create zip archive
     *
     * @return bool
     */
    protected function createArchive(): bool
    {
        // elements list
        $elements = $this->request->input('elements') ?? [];

        // create or overwrite archive
        if ($this->zip->open(
                $this->createName(),
                ZIPARCHIVE::OVERWRITE | ZIPARCHIVE::CREATE
            ) === true
        ) {
            // files processing
            if (!empty($elements['files'])) {
                foreach ($elements['files'] as $file) {
                    $this->zip->addFile(
                        $this->prefixer($file),
                        basename($file)
                    );
                }
            }

            // directories processing
            if (!empty($elements['directories'])) {
                $this->addDirs($elements['directories']);
            }

            $this->zip->close();

            event(new ZipCreated($this->request));

            return true;
        }

        event(new ZipFailed($this->request));

        return false;
    }

    /**
     * Archive extract
     *
     * @return int|false
     */
    protected function extractArchive(): int|false
    {
        $relArchive = trim((string) $this->request->input('path'), '/');
        $zipPath = $this->prefixer($relArchive);
        $targetRelFolder = $this->resolvedExtractRelativeFolder($relArchive);
        $targetDir = $targetRelFolder !== '' ? $this->prefixer($targetRelFolder) : dirname($zipPath);

        if ($this->zip->open($zipPath) === true) {
            $numFiles = $this->zip->numFiles;
            for ($i = 0; $i < $numFiles; $i++) {
                $entryName = str_replace('\\', '/', (string) $this->zip->getNameIndex($i));
                if (
                    $entryName === '' ||
                    str_starts_with($entryName, '/') ||
                    preg_match('/^[a-zA-Z]:/', $entryName) ||
                    in_array('..', explode('/', $entryName), true)
                ) {
                    $this->zip->close();
                    event(new UnzipFailed($this->request));
                    return false;
                }
            }

            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0755, true);
            }

            $this->zip->extractTo($targetDir);
            $this->zip->close();

            event(new UnzipCreated($this->request));

            return $numFiles;
        }

        event(new UnzipFailed($this->request));

        return false;
    }

    /**
     * Add directories - recursive
     *
     * @param  array  $directories
     */
    protected function addDirs(array $directories)
    {
        $basePrefix = str_replace('\\', '/', rtrim($this->fullPath($this->request->input('path')), '/\\')).'/';

        foreach ($directories as $directory) {
            $dirFullPath = $this->prefixer($directory);
            if (!is_dir($dirFullPath)) {
                continue;
            }

            // Create recursive directory iterator
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dirFullPath),
                RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($files as $file) {
                $filePath = str_replace('\\', '/', (string) $file->getRealPath());
                $relativePath = str_starts_with($filePath, $basePrefix)
                    ? substr($filePath, strlen($basePrefix))
                    : ltrim(str_replace('\\', '/', $directory).'/'.$file->getFilename(), '/');

                if (!$file->isDir()) {
                    // Add current file to archive
                    $this->zip->addFile($file->getRealPath(), $relativePath);
                } else {
                    // add empty folders
                    if (!glob($filePath.'/*')) {
                        $this->zip->addEmptyDir($relativePath);
                    }
                }
            }
        }
    }

    /**
     * Create archive name with full path
     *
     * @return string
     */
    protected function createName(): string
    {
        return $this->fullPath($this->request->input('path'))
            .$this->resolvedArchiveName();
    }

    /**
     * Generate full path
     *
     * @param $path
     *
     * @return string
     */
    protected function fullPath($path): string
    {
        return $path ? rtrim($this->prefixer($path), '/\\').'/' : rtrim($this->prefixer(''), '/\\').'/';
    }
}
