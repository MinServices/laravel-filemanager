<?php

namespace Min\FileManager;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Laravel\Facades\Image;
use League\Flysystem\FilesystemException;
use Min\FileManager\Events\Deleted;
use Min\FileManager\Models\FileSystem;
use Min\FileManager\Services\ConfigService\ConfigRepository;
use Min\FileManager\Services\TransferService\TransferFactory;
use Min\FileManager\Traits\CheckTrait;
use Min\FileManager\Traits\ContentTrait;
use Min\FileManager\Traits\PathTrait;
use Min\FileManager\Traits\SystemDataTrait;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FileManager
{
    use PathTrait, ContentTrait, CheckTrait, SystemDataTrait;

    /**
     * @var ConfigRepository
     */
    public ConfigRepository $configRepository;

    /**
     * FileManager constructor.
     *
     * @param ConfigRepository $configRepository
     */
    public function __construct(ConfigRepository $configRepository)
    {
        $this->configRepository = $configRepository;
    }

    /**
     * Initialize App
     *
     * @return array
     */
    public function initialize(): array
    {
        if (!config()->has('file-manager')) {
            return [
                'status' => 'danger',
                'msg'    => 'noConfig',
            ];
        }

        $acl = $this->configRepository->getAcl();
        $aclHideFromFm = $this->configRepository->getAclHideFromFM();
        $hiddenFiles = $this->configRepository->getHiddenFiles();
        $windowsConfig = $this->configRepository->getWindowsConfig();
        $leftDisk = $this->configRepository->getLeftDisk();
        $rightDisk = $this->configRepository->getRightDisk();
        $leftPath = $this->configRepository->getLeftPath();
        $rightPath = $this->configRepository->getRightPath();
        $allowFileTypes = $this->configRepository->getAllowFileTypes() ?? [];
        $maxUploadKb = $this->configRepository->getMaxUploadFileSize();
        $lang = app()->getLocale();

        $disksMap = [];
        $disksList = [];
        $configuredDisks = config('filesystems.disks', []);
        foreach ($this->configRepository->getDiskList() as $disk) {
            if (array_key_exists($disk, $configuredDisks)) {
                $driver = $configuredDisks[$disk]['driver'] ?? 'local';
                $disksMap[$disk] = ['driver' => $driver];
                $disksList[] = ['name' => $disk, 'driver' => $driver];
            }
        }

        $baseConfig = [
            'acl'                     => $acl,
            'acl_hide_from_fm'        => $aclHideFromFm,
            'hiddenFiles'             => $hiddenFiles,
            'hidden_files'            => $hiddenFiles,
            'windowsConfig'           => $windowsConfig,
            'windows_config'          => $windowsConfig,
            'leftDisk'                => $leftDisk,
            'left_disk'               => $leftDisk,
            'rightDisk'               => $rightDisk,
            'right_disk'              => $rightDisk,
            'leftPath'                => $leftPath,
            'left_path'               => $leftPath,
            'rightPath'               => $rightPath,
            'right_path'              => $rightPath,
            'allow_file_types'        => $allowFileTypes,
            'max_upload_file_size_kb' => $maxUploadKb,
            'lang'                    => $lang,
        ];

        return [
            'status'  => 'success',
            'msg'     => null,
            'data'    => array_merge($baseConfig, ['disks' => $disksList]),
            'results' => [
                'config' => array_merge($baseConfig, ['disks' => $disksMap]),
            ],
        ];
    }

    /**
     * Get files and directories for the selected path and disk
     *
     * @param $disk
     * @param $path
     *
     * @return array
     * @throws FilesystemException
     */
    public function content($disk, $path): array
    {
        $cleanPath = trim((string) ($path ?? ''), '/');
        $content = $this->getContent($disk, $path);
        foreach ($content['files'] as $file) {
            $file['disk'] = $disk;
            $this->SaveToDB($file);
        }
        return [
            'status'  => 'success',
            'msg'     => null,
            'data'    => [
                'disk'        => $disk,
                'path'        => $cleanPath,
                'directories' => $content['directories'],
                'files'       => $content['files'],
            ],
            'results' => [
                'directories' => $content['directories'],
                'files'       => $content['files'],
            ],
        ];
    }

    /**
     * Get part of the directory tree
     *
     * @param $disk
     * @param $path
     *
     * @return array
     * @throws FilesystemException
     */
    public function tree($disk, $path): array
    {
        $cleanPath = trim((string) ($path ?? ''), '/');
        $directories = $this->getDirectoriesTree($disk, $path);

        return [
            'status'  => 'success',
            'msg'     => null,
            'data'    => [
                'disk'        => $disk,
                'path'        => $cleanPath,
                'directories' => $directories,
            ],
            'results' => [
                'directories' => $directories,
            ],
        ];
    }

    /**
     * Upload files
     *
     * @param string|null $disk
     * @param string|null $path
     * @param array|mixed $files
     * @param bool        $overwrite
     *
     * @return array
     */
    public function upload($disk, $path, $files, $overwrite): array
    {
        $fileNotUploaded = false;
        $skippedCount = 0;
        $fileInfo = [];
        $uploadedResults = [];
        $path = trim((string) ($path ?? ''), '/');
        $files = is_array($files) ? $files : ($files ? [$files] : []);

        foreach ($files as $file) {
            $originalName = $file->getClientOriginalName();
            $ext = $file->getClientOriginalExtension();
            $name = $originalName;

            if ($this->configRepository->getSlugifyNames()) {
                $stem = pathinfo($originalName, PATHINFO_FILENAME);
                $slug = Str::slug($stem) ?: 'file';
                $name = $ext !== '' ? $slug.'.'.$ext : $slug;
            }

            $targetCheckPath = $this->newPath($path, $name);

            // skip or overwrite files
            if (!$overwrite && Storage::disk($disk)->exists($targetCheckPath)) {
                $skippedCount++;
                $uploadedResults[] = [
                    'name'      => $name,
                    'path'      => $targetCheckPath,
                    'size'      => 0,
                    'extension' => $ext !== '' ? strtolower($ext) : null,
                    'skipped'   => true,
                    'reason'    => 'already_exists',
                ];
                continue;
            }
            // check file size
            if (
                $this->configRepository->getMaxUploadFileSize()
                && $file->getSize() / 1024 > $this->configRepository->getMaxUploadFileSize()
            ) {
                $fileNotUploaded = true;
                continue;
            }

            // check file type
            if (
                $this->configRepository->getAllowFileTypes()
                && !in_array(
                    strtolower($ext),
                    array_map('strtolower', $this->configRepository->getAllowFileTypes()),
                    true
                )
            ) {
                $fileNotUploaded = true;
                continue;
            }

            // overwrite or save file
            $pathUpload = Storage::disk($disk)->putFileAs(
                $path,
                $file,
                $name
            );
            $properties = $this->fileProperties($disk, $pathUpload);
            $properties['disk'] = $disk;
            $this->SaveToDB($properties);
            $fileInfo[] = $properties;
            $uploadedResults[] = [
                'name'      => $properties['basename'] ?? $name,
                'path'      => $properties['path'] ?? $pathUpload,
                'size'      => $properties['size'] ?? 0,
                'extension' => !empty($properties['extension']) ? $properties['extension'] : null,
                'skipped'   => false,
                'reason'    => null,
            ];
        }

        $isPartial = $fileNotUploaded || $skippedCount > 0;

        return [
            'status'  => $isPartial ? 'warning' : 'success',
            'code'    => $isPartial ? 'partial_upload_skipped' : 'files_uploaded',
            'msg'     => $isPartial ? 'notAllUploaded' : 'uploaded',
            'data'    => [
                'disk'          => $disk,
                'path'          => $path,
                'uploaded'      => $uploadedResults,
                'files'         => $fileInfo,
                'skipped_count' => $skippedCount,
            ],
            'results' => [
                'files' => $fileInfo,
            ],
        ];
    }

    /**
     * Delete files and folders
     *
     * @param $disk
     * @param $items
     *
     * @return array
     */
    public function delete($disk, $items): array
    {
        $deletedItems = [];
        $items = is_array($items) ? $items : [];

        foreach ($items as $item) {
            $itemPath = $item['path'] ?? '';
            $itemType = strtolower((string) ($item['type'] ?? $item['entry_type'] ?? 'file'));
            if ($itemPath === '') {
                continue;
            }

            $storage = Storage::disk($disk);
            if ($itemType === 'dir') {
                if (!$storage->directoryExists($itemPath) && !$storage->exists($itemPath)) {
                    continue;
                }
                $storage->deleteDirectory($itemPath);
                try {
                    FileSystem::where('disk', $disk)
                        ->where(function ($q) use ($itemPath) {
                            $q->where('path', $itemPath)
                                ->orWhere('path', 'like', $itemPath.'/%');
                        })
                        ->delete();
                } catch (\Throwable $e) {
                    // ignore DB cleanup error
                }
            } else {
                if (!$storage->exists($itemPath)) {
                    continue;
                }
                $storage->delete($itemPath);
                try {
                    FileSystem::where('disk', $disk)
                        ->where('path', $itemPath)
                        ->delete();
                } catch (\Throwable $e) {
                    // ignore DB cleanup error
                }
            }

            $deletedItems[] = [
                'path'       => $itemPath,
                'type'       => $itemType,
                'entry_type' => $itemType,
            ];
        }

        event(new Deleted($disk, $deletedItems));

        return [
            'status' => 'success',
            'code'   => 'deleted',
            'msg'    => 'deleted',
            'data'   => [
                'disk'    => $disk,
                'deleted' => $deletedItems,
            ],
        ];
    }

    /**
     * Copy / Cut - Files and Directories
     *
     * @param $disk
     * @param $path
     * @param $clipboard
     * @param bool $overwrite
     *
     * @return array
     */
    public function paste($disk, $path, $clipboard, bool $overwrite = true): array
    {
        // compare disk names
        if ($disk !== ($clipboard['disk'] ?? null)) {
            if (!$this->checkDisk($clipboard['disk'] ?? '')) {
                return array_merge($this->notFoundMessage(), [
                    'status'      => 'error',
                    'code'        => 'disk_not_found',
                    'message'     => 'Source disk not found.',
                    'http_status' => 404,
                ]);
            }
        }

        $transferService = TransferFactory::build($disk, $path, $clipboard, $overwrite);

        return $transferService->filesTransfer();
    }

    /**
     * Rename file or folder
     *
     * @param $disk
     * @param $newName
     * @param $oldName
     * @param string|null $entryType
     *
     * @return array
     */
    public function rename($disk, $newName, $oldName, ?string $entryType = null): array
    {
        try {
            $cleanOld = trim((string) $oldName, '/');
            $rawNew = trim((string) $newName, '/');
            if ($cleanOld === '' || $rawNew === '') {
                return [
                    'status'  => 'error',
                    'code'    => 422,
                    'msg'     => 'invalidPath',
                    'message' => 'Old path and new name are required.',
                ];
            }

            if (str_contains($rawNew, '/')) {
                $resolvedNew = $rawNew;
            } else {
                $oldDir = dirname($cleanOld);
                $resolvedNew = ($oldDir === '.' || $oldDir === '') ? $rawNew : $oldDir.'/'.$rawNew;
            }

            $storage = Storage::disk($disk);
            $isDir = strtolower((string) ($entryType ?? '')) === 'dir' || $storage->directoryExists($cleanOld);

            $rename = $storage->move($cleanOld, $resolvedNew);
            if ($rename) {
                try {
                    $pathInfo = pathinfo($resolvedNew);
                    FileSystem::where('disk', $disk)
                        ->where('path', $cleanOld)
                        ->update([
                            'path'      => $resolvedNew,
                            'basename'  => $pathInfo['basename'] ?? basename($resolvedNew),
                            'dirname'   => ($pathInfo['dirname'] ?? '.') === '.' ? '' : $pathInfo['dirname'],
                            'extension' => $isDir ? '' : ($pathInfo['extension'] ?? ''),
                            'filename'  => $pathInfo['filename'] ?? '',
                        ]);

                    if ($isDir) {
                        $oldPrefix = $cleanOld.'/';
                        $children = FileSystem::where('disk', $disk)
                            ->where('path', 'like', $oldPrefix.'%')
                            ->get();
                        foreach ($children as $child) {
                            $suffix = substr($child->path, strlen($oldPrefix));
                            $childNewPath = $resolvedNew.'/'.$suffix;
                            $childInfo = pathinfo($childNewPath);
                            $child->update([
                                'path'    => $childNewPath,
                                'dirname' => ($childInfo['dirname'] ?? '.') === '.' ? '' : $childInfo['dirname'],
                            ]);
                        }
                    }
                } catch (\Throwable $e) {
                    // ignore DB update error
                }
                return [
                    'status'  => 'success',
                    'code'    => 200,
                    'msg'     => 'renamed',
                    'message' => 'renamed',
                    'data'    => [
                        'disk'       => $disk,
                        'entry_type' => $isDir ? 'dir' : 'file',
                        'old_path'   => $cleanOld,
                        'new_path'   => $resolvedNew,
                    ],
                ];
            }

            return [
                'status'  => 'error',
                'msg'     => 'not Renamed',
                'message' => 'not Renamed',
                'code'    => 500,
            ];
        } catch (\Exception $e) {
            Log::error('Message :' . $e->getMessage() . '--line: ' . $e->getLine());
            return [
                'status'  => 'error',
                'msg'     => 'not Renamed',
                'message' => $e->getMessage(),
                'code'    => 500,
            ];
        }
    }

    /**
     * Download selected file
     *
     * @param $disk
     * @param $path
     *
     * @return StreamedResponse
     */
    public function download($disk, $path): StreamedResponse
    {
        // if file name not in ASCII format
        if (!preg_match('/^[\x20-\x7e]*$/', basename($path))) {
            $filename = Str::ascii(basename($path));
        } else {
            $filename = basename($path);
        }

        return Storage::disk($disk)->download($path, $filename);
    }

    /**
     * Create thumbnails
     *
     * @param $disk
     * @param $path
     *
     * @return Response|mixed
     * @throws BindingResolutionException
     */
    public function thumbnails($disk, $path): mixed
    {
        $mimeType = Storage::disk($disk)->mimeType($path) ?: 'application/octet-stream';
        $rawContent = Storage::disk($disk)->get($path);

        try {
            return response()->make(
                Image::read($rawContent)
                    ->coverDown(80, 80)
                    ->encode(),
                200,
                ['Content-Type' => $mimeType]
            );
        } catch (\Throwable $e) {
            return response()->make(
                $rawContent,
                200,
                ['Content-Type' => $mimeType]
            );
        }
    }

    /**
     * Image preview
     *
     * @param $disk
     * @param $path
     *
     * @return mixed
     */
    public function preview($disk, $path): mixed
    {
        $mimeType = Storage::disk($disk)->mimeType($path) ?: 'application/octet-stream';
        $rawContent = Storage::disk($disk)->get($path);

        try {
            return response()->make(
                Image::read($rawContent)->encode(),
                200,
                ['Content-Type' => $mimeType]
            );
        } catch (\Throwable $e) {
            return response()->make(
                $rawContent,
                200,
                ['Content-Type' => $mimeType]
            );
        }
    }

    /**
     * Get file URL
     *
     * @param $disk
     * @param $path
     *
     * @return array
     */
    public function url($disk, $path): array
    {
        $url = $this->resolveFileUrl($disk, $path);

        return [
            'status'  => 'success',
            'msg'     => null,
            'data'    => [
                'disk' => $disk,
                'path' => trim((string) $path, '/'),
                'url'  => $url,
            ],
            'results' => [
                'url' => $url,
            ],
        ];
    }

    /**
     * Generate temporary signed download URL for an existing file
     *
     * @param string      $disk
     * @param string      $path
     * @param int|null    $expiresInSeconds
     *
     * @return array
     */
    public function presignedUrl(string $disk, string $path, ?int $expiresInSeconds = null): array
    {
        $cleanPath = trim($path, '/');
        if ($cleanPath === '' || !Storage::disk($disk)->exists($cleanPath)) {
            return [
                'status'      => 'error',
                'code'        => 'not_found',
                'message'     => "File `{$cleanPath}` not found.",
                'http_status' => 404,
            ];
        }

        $ttl = max(1, min(604800, $expiresInSeconds ?? 900));
        $expiresAt = now()->addSeconds($ttl);
        $url = null;
        try {
            $url = Storage::disk($disk)->temporaryUrl($cleanPath, $expiresAt);
        } catch (\Throwable $e) {
            $url = $this->resolveFileUrl($disk, $cleanPath);
        }

        if ($url === null) {
            return [
                'status'      => 'error',
                'code'        => 'storage_error',
                'message'     => 'Disk does not support presigned or public URL generation.',
                'http_status' => 422,
            ];
        }

        return [
            'status' => 'success',
            'msg'    => null,
            'data'   => [
                'disk'               => $disk,
                'path'               => $cleanPath,
                'url'                => $url,
                'method'             => 'GET',
                'expires_in_seconds' => $ttl,
                'expires_at'         => $expiresAt->timestamp,
            ],
        ];
    }

    /**
     * Generate temporary signed upload URL (PUT) and headers
     *
     * @param string      $disk
     * @param string|null $path
     * @param string      $name
     * @param bool        $overwrite
     * @param int|null    $expiresInSeconds
     *
     * @return array
     */
    public function presignedUploadUrl(
        string $disk,
        ?string $path,
        string $name,
        bool $overwrite = false,
        ?int $expiresInSeconds = null
    ): array {
        $cleanParent = trim((string) ($path ?? ''), '/');
        $cleanName = basename(trim($name));
        if ($cleanName === '' || $cleanName === '.' || $cleanName === '..') {
            return [
                'status'      => 'error',
                'code'        => 'invalid_path',
                'message'     => 'Invalid upload filename.',
                'http_status' => 422,
            ];
        }

        if ($this->configRepository->getSlugifyNames()) {
            $ext = pathinfo($cleanName, PATHINFO_EXTENSION);
            $stem = pathinfo($cleanName, PATHINFO_FILENAME);
            $slug = Str::slug($stem) ?: 'file';
            $cleanName = $ext !== '' ? $slug.'.'.$ext : $slug;
        }

        if ($this->configRepository->getAllowFileTypes()) {
            $ext = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION));
            if (!in_array($ext, array_map('strtolower', $this->configRepository->getAllowFileTypes()), true)) {
                return [
                    'status'      => 'error',
                    'code'        => 'unsupported_media_type',
                    'message'     => 'File extension is not allowed.',
                    'http_status' => 415,
                ];
            }
        }

        $targetPath = $this->newPath($cleanParent, $cleanName);
        if (!$overwrite && Storage::disk($disk)->exists($targetPath)) {
            return [
                'status'      => 'error',
                'code'        => 'already_exists',
                'message'     => "File `{$targetPath}` already exists.",
                'http_status' => 409,
            ];
        }

        $ttl = max(1, min(604800, $expiresInSeconds ?? 900));
        $expiresAt = now()->addSeconds($ttl);

        try {
            $upload = Storage::disk($disk)->temporaryUploadUrl($targetPath, $expiresAt);
            return [
                'status' => 'success',
                'msg'    => null,
                'data'   => [
                    'disk'               => $disk,
                    'path'               => $targetPath,
                    'url'                => $upload['url'],
                    'method'             => 'PUT',
                    'headers'            => $upload['headers'] ?? [],
                    'expires_in_seconds' => $ttl,
                    'expires_at'         => $expiresAt->timestamp,
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'status'      => 'error',
                'code'        => 'storage_error',
                'message'     => 'Storage disk does not support temporary upload URLs.',
                'http_status' => 422,
            ];
        }
    }

    /**
     * get information
     * @param $disk
     * @param $path
     * @param $paths
     * @return array
     */
    public function info($disk, $path = null, $paths = null): array
    {
        if (!$disk || !$this->checkDisk($disk)) {
            return [
                'status'      => 'error',
                'code'        => 'invalid_disk',
                'message'     => 'Disk is not configured.',
                'http_status' => 422,
            ];
        }

        $targetPaths = [];
        if (is_array($paths)) {
            $targetPaths = $paths;
        } elseif (is_array($path)) {
            $targetPaths = $path;
        } elseif ($path !== null && $path !== '') {
            $targetPaths = [$path];
        }

        $filesList = [];
        $storage = Storage::disk($disk);
        foreach ($targetPaths as $itemPath) {
            $itemPath = trim((string) $itemPath, '/');
            if ($itemPath === '') {
                continue;
            }
            $info = $this->GetInfo($disk, $itemPath);
            if (!$info) {
                try {
                    if ($storage->exists($itemPath)) {
                        $props = $this->fileProperties($disk, $itemPath);
                        $props['disk'] = $disk;
                        $saved = $this->SaveToDB($props);
                        $info = $saved ?: $props;
                    } elseif ($storage->directoryExists($itemPath)) {
                        $props = $this->directoryProperties($disk, $itemPath);
                        $props['disk'] = $disk;
                        $info = $props;
                    }
                } catch (\Throwable $e) {
                    $info = null;
                }
            }
            if ($info) {
                $itemData = is_array($info) ? $info : $info->toArray();
                $entryType = $itemData['entry_type'] ?? $itemData['type'] ?? 'file';
                $itemData['disk'] = $itemData['disk'] ?? $disk;
                $itemData['type'] = $entryType;
                $itemData['entry_type'] = $entryType;
                $itemData['basename'] = $itemData['basename'] ?? basename($itemPath);
                $itemData['name'] = $itemData['name'] ?? $itemData['basename'];
                $itemData['url'] = $itemData['url'] ?? ($entryType === 'file' ? $this->resolveFileUrl($disk, $itemPath) : null);
                $filesList[] = $itemData;
            }
        }

        $firstInfo = $filesList[0] ?? false;

        return [
            'status'  => 'success',
            'msg'     => null,
            'data'    => is_array($paths) ? ['files' => $filesList] : ($firstInfo ?: null),
            'result'  => [
                'status' => 'success',
                'info'   => $firstInfo,
            ],
            'results' => [
                'files' => $filesList,
            ],
        ];
    }

    /**
     * Create new directory
     *
     * @param $disk
     * @param $path
     * @param $name
     *
     * @return array
     */
    public function createDirectory($disk, $path, $name)
    {
        $cleanParent = trim((string) ($path ?? ''), '/');
        $directoryName = $this->newPath($cleanParent, $name);

        if (Storage::disk($disk)->directoryExists($directoryName) || Storage::disk($disk)->exists($directoryName)) {
            return [
                'status' => 'warning',
                'code'   => 'already_exists',
                'msg'    => 'dirExist',
            ];
        }

        Storage::disk($disk)->makeDirectory($directoryName);
        $directoryProperties = $this->directoryProperties(
            $disk,
            $directoryName
        );

        // add directory properties for the tree module
        $tree = $directoryProperties;
        $tree['props'] = [
            'hasSubdirectories'  => false,
            'has_subdirectories' => false,
        ];

        $payload = [
            'disk'      => $disk,
            'path'      => $cleanParent,
            'directory' => $directoryProperties,
            'tree'      => [$tree],
        ];

        return [
            'status'  => 'success',
            'code'    => 'directory_created',
            'msg'     => 'dirCreated',
            'data'    => $payload,
            'results' => $payload,
        ];
    }
    public function directoryExists($disk, $directoryName)
    {
        $cleanDir = trim((string) ($directoryName ?? ''), '/');
        $exists = $cleanDir === ''
            ? true
            : (Storage::disk($disk)->directoryExists($cleanDir) || Storage::disk($disk)->exists($cleanDir));

        return [
            'status'  => 'success',
            'msg'     => null,
            'exists'  => $exists,
            'data'    => [
                'disk'   => $disk,
                'path'   => $cleanDir,
                'exists' => $exists,
            ],
            'results' => [
                'exists' => $exists,
            ],
        ];
    }
    /**
     * Create new file
     *
     * @param $disk
     * @param $path
     * @param $name
     * @param string|null $content
     *
     * @return array
     */
    public function createFile($disk, $path, $name, ?string $content = ''): array
    {
        $cleanParent = trim((string) ($path ?? ''), '/');
        $filePath = $this->newPath($cleanParent, $name);

        if (Storage::disk($disk)->exists($filePath)) {
            return [
                'status' => 'warning',
                'code'   => 'already_exists',
                'msg'    => 'fileExist',
            ];
        }

        Storage::disk($disk)->put($filePath, (string) ($content ?? ''));
        $fileProperties = $this->fileProperties($disk, $filePath);
        $fileProperties['disk'] = $disk;
        $this->SaveToDB($fileProperties);

        $payload = [
            'disk' => $disk,
            'path' => $filePath,
            'file' => $fileProperties,
        ];

        return [
            'status'  => 'success',
            'code'    => 'file_created',
            'msg'     => 'fileCreated',
            'data'    => $payload,
            'results' => [
                'file' => $fileProperties,
            ],
        ];
    }

    /**
     * Update file
     *
     * @param $disk
     * @param $path
     * @param $file
     * @param string|null $overrideName
     *
     * @return array
     */
    public function updateFile($disk, $path, $file, ?string $overrideName = null): array
    {
        $cleanParent = trim((string) ($path ?? ''), '/');
        $filename = ($overrideName !== null && trim($overrideName) !== '')
            ? basename(trim($overrideName))
            : $file->getClientOriginalName();

        Storage::disk($disk)->putFileAs(
            $cleanParent,
            $file,
            $filename
        );

        $filePath = $this->newPath($cleanParent, $filename);
        $fileProperties = $this->fileProperties($disk, $filePath);
        $fileProperties['disk'] = $disk;
        $this->SaveToDB($fileProperties);

        return [
            'status'  => 'success',
            'code'    => 'file_updated',
            'msg'     => 'fileUpdated',
            'data'    => [
                'disk' => $disk,
                'path' => $filePath,
                'file' => $fileProperties,
            ],
            'results' => [
                'file' => $fileProperties,
            ],
        ];
    }

    /**
     * Stream file - for audio and video
     *
     * @param $disk
     * @param $path
     *
     * @return StreamedResponse
     */
    public function streamFile($disk, $path): StreamedResponse
    {
        // if file name not in ASCII format
        if (!preg_match('/^[\x20-\x7e]*$/', basename($path))) {
            $filename = Str::ascii(basename($path));
        } else {
            $filename = basename($path);
        }

        return Storage::disk($disk)->response($path, $filename, ['Accept-Ranges' => 'bytes']);
    }
}
