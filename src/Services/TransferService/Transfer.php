<?php

namespace Min\FileManager\Services\TransferService;

use Illuminate\Support\Facades\Storage;
use Min\FileManager\Traits\PathTrait;

abstract class Transfer
{
    use PathTrait;

    public $disk;
    public $path;
    public $clipboard;
    public $overwrite;

    /**
     * Transfer constructor.
     *
     * @param $disk
     * @param $path
     * @param $clipboard
     * @param bool $overwrite
     */
    public function __construct($disk, $path, $clipboard, bool $overwrite = true)
    {
        $this->disk = $disk;
        $this->path = $path ?? '';
        $this->clipboard = $clipboard;
        $this->overwrite = $overwrite;
    }

    /**
     * Transfer files and folders
     *
     * @return array
     */
    public function filesTransfer(): array
    {
        $op = $this->clipboard['type'] ?? $this->clipboard['operation'] ?? 'copy';
        $files = $this->clipboard['files'] ?? [];
        $directories = $this->clipboard['directories'] ?? [];

        if (!$this->overwrite) {
            $conflict = $this->findFirstExistingTarget($files, $directories);
            if ($conflict !== null) {
                return [
                    'status'      => 'error',
                    'code'        => 'already_exists',
                    'msg'         => 'Target path already exists: '.$conflict,
                    'message'     => 'Target path already exists: '.$conflict,
                    'http_status' => 409,
                ];
            }
        }

        try {
            // determine the type of operation
            if ($op === 'copy') {
                $this->copy();
            } elseif ($op === 'cut') {
                $this->cut();
            }
        } catch (\Exception $exception) {
            return [
                'status'      => 'error',
                'code'        => 'storage_error',
                'msg'         => $exception->getMessage(),
                'message'     => $exception->getMessage(),
                'http_status' => 500,
            ];
        }

        return [
            'status'  => 'success',
            'code'    => 'pasted',
            'msg'     => 'copied',
            'message' => 'copied',
            'data'    => [
                'disk'        => $this->disk,
                'path'        => $this->path,
                'operation'   => $op,
                'files'       => array_values(array_map(fn($f) => $this->renamePath($f, $this->path), $files)),
                'directories' => array_values(array_map(fn($d) => $this->renamePath($d, $this->path), $directories)),
            ],
        ];
    }

    protected function findFirstExistingTarget(array $files, array $directories): ?string
    {
        $disk = Storage::disk($this->disk);
        foreach ($files as $file) {
            $target = $this->renamePath($file, $this->path);
            if ($disk->exists($target) || $disk->directoryExists($target)) {
                return $target;
            }
        }
        foreach ($directories as $directory) {
            $target = $this->renamePath($directory, $this->path);
            if ($disk->directoryExists($target) || $disk->exists($target)) {
                return $target;
            }
        }
        return null;
    }

    abstract protected function copy();

    abstract protected function cut();
}
