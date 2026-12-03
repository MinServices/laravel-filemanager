<?php

namespace Min\FileManager\Middleware;

use Min\FileManager\Services\ACLService\ACL;
use Min\FileManager\Services\ConfigService\ConfigRepository;
use Min\FileManager\Traits\PathTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Closure;

class FileManagerACL
{
    use PathTrait;

    /**
     * Check method names
     */
    const CHECKERS = [
        'fm.tree'                 => 'checkContent',
        'fm.content'              => 'checkContent',
        'fm.preview'              => 'checkContent',
        'fm.thumbnails'           => 'checkContent',
        'fm.url'                  => 'checkContent',
        'fm.presigned-url'        => 'checkContent',
        'fm.info'                 => 'checkContent',
        'fm.directory-exists'     => 'checkContent',
        'fm.directoryExists'      => 'checkContent',
        'fm.stream-file'          => 'checkContent',
        'fm.download'             => 'checkDownload',
        'fm.create-file'          => 'checkCreate',
        'fm.create-directory'     => 'checkCreate',
        'fm.presigned-upload-url' => 'checkCreate',
        'fm.update-file'          => 'checkUpdate',
        'fm.upload'               => 'checkUpload',
        'fm.delete'               => 'checkDelete',
        'fm.paste'                => 'checkPaste',
        'fm.rename'               => 'checkRename',
        'fm.zip'                  => 'checkZip',
        'fm.unzip'                => 'checkUnzip',
    ];

    /**
     * @var string|null
     */
    protected $disk;

    /**
     * @var string|null
     */
    protected $path;

    /**
     * @var ACL|mixed
     */
    protected $acl;

    /**
     * @var Request
     */
    protected $request;

    /**
     * FileManagerACL constructor.
     *
     * @param  Request  $request
     * @param  ACL  $acl
     */
    public function __construct(Request $request, ACL $acl)
    {
        $this->disk = $request->has('disk') ? $request->input('disk') : null;
        if ($request->has('path')) {
            $this->path = $request->input('path');
        } elseif ($request->has('key')) {
            $this->path = $request->input('key');
        } else {
            $this->path = '/';
        }

        $this->acl = $acl;

        $this->request = $request;
    }

    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     *
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $routeName = $request->route()->getName();

        // if ACL is OFF or route name wasn't found
        if ( ! resolve(ConfigRepository::class)->getAcl()
            || ! array_key_exists($routeName, self::CHECKERS)
        ) {
            return $next($request);
        }

        if ( ! call_user_func([$this, self::CHECKERS[$routeName]])) {
            return $this->errorMessage();
        }

        // return request
        return $next($request);
    }

    /**
     * ACL Error message
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function errorMessage()
    {
        return response()->json([
            'status'  => 'error',
            'code'    => 'forbidden',
            'message' => 'This action is unauthorized.',
            'msg'     => 'aclError',
            'result'  => [
                'status'  => 'error',
                'message' => 'aclError',
            ],
        ], 403);
    }

    /**
     * Check content actions
     *
     * @return bool
     */
    protected function checkContent()
    {
        // Multi-path info check
        if ($this->request->route()?->getName() === 'fm.info' && is_array($this->request->input('paths'))) {
            $paths = $this->request->input('paths') ?? [];
            foreach ($paths as $itemPath) {
                if ($this->acl->getAccessLevel($this->disk, (string) $itemPath) === 0) {
                    return false;
                }
            }
            if (!empty($paths)) {
                return true;
            }
        }

        // need r access
        return ! ($this->acl->getAccessLevel($this->disk, $this->path) === 0);
    }

    /**
     * Check download actions
     */
    protected function checkDownload()
    {
        // need r access
        abort_if(
            $this->acl->getAccessLevel($this->disk, $this->path) === 0,
            403
        );

        return true;
    }

    /**
     * Check create actions
     *
     * @return bool
     */
    protected function checkCreate()
    {
        $name = (string) ($this->request->input('name') ?? '');
        $pathToWrite = $this->request->input('path')
            ? trim((string) $this->request->input('path'), '/').'/' : '';

        // need r/w access
        return $this->acl->getAccessLevel($this->disk, $pathToWrite.ltrim($name, '/')) === 2;
    }

    /**
     * Check update actions
     *
     * @return bool
     */
    protected function checkUpdate()
    {
        $pathToWrite = $this->request->input('path')
            ? trim((string) $this->request->input('path'), '/').'/' : '';

        $file = $this->request->file('file');
        $name = $this->request->input('name') ?? ($file ? $file->getClientOriginalName() : '');
        if ($name === '') {
            return false;
        }

        // need r/w access
        return $this->acl->getAccessLevel($this->disk, $pathToWrite.ltrim((string) $name, '/')) === 2;
    }

    /**
     * Check upload actions
     *
     * @return bool
     */
    protected function checkUpload()
    {
        $pathToWrite = $this->request->input('path')
            ? trim((string) $this->request->input('path'), '/').'/' : '';

        $files = $this->request->file('files') ?? $this->request->file('file') ?? [];
        $files = is_array($files) ? $files : [$files];

        if (empty($files)) {
            return $this->acl->getAccessLevel($this->disk, $pathToWrite ?: '/') === 2;
        }

        // filter
        $firstFall = Arr::first($files,
            function ($value) use ($pathToWrite) {
                // need r/w access
                return $this->acl->getAccessLevel(
                        $this->disk,
                        $pathToWrite.$value->getClientOriginalName()
                    ) !== 2;
            }, null);

        // if founded one access error
        if ($firstFall) {
            return false;
        }

        return true;
    }

    /**
     * Check delete actions
     *
     * @return bool
     */
    protected function checkDelete()
    {
        $items = $this->request->input('items') ?? [];
        if (!is_array($items) || empty($items)) {
            return false;
        }

        $firstFall = Arr::first($items,
            function ($value) {
                // need r/w access
                return $this->acl->getAccessLevel($this->disk, $value['path'] ?? '') !== 2;
            }, null);

        if ($firstFall) {
            return false;
        }

        return true;
    }

    /**
     * Check paste action
     *
     * @return bool
     */
    protected function checkPaste()
    {
        // get clipboard data
        $clipboard = $this->request->input('clipboard') ?? [];
        if (!is_array($clipboard) || empty($clipboard['disk'])) {
            return false;
        }

        // copy - r, cut - rw
        $op = $clipboard['type'] ?? $clipboard['operation'] ?? 'copy';
        $getLevel = $op === 'copy' ? 1 : 2;

        // can user copy or cut selected files and folders
        $checkDirs = Arr::first($clipboard['directories'] ?? [],
            function ($value) use ($clipboard, $getLevel) {
                return $this->acl->getAccessLevel($clipboard['disk'], $value) < $getLevel;
            }, null);

        $checkFiles = Arr::first($clipboard['files'] ?? [],
            function ($value) use ($clipboard, $getLevel) {
                return $this->acl->getAccessLevel($clipboard['disk'], $value) < $getLevel;
            }, null);

        // can user write to selected folder?
        $writeToFolder = $this->acl->getAccessLevel($this->disk, $this->path);

        return ! ($checkDirs || $checkFiles || $writeToFolder !== 2);
    }

    /**
     * Check rename actions
     *
     * @return bool
     */
    protected function checkRename()
    {
        $oldPath = (string) ($this->request->input('old_path')
            ?? $this->request->input('oldName')
            ?? '');

        $rawNew = (string) ($this->request->input('new_name')
            ?? $this->request->input('new_path')
            ?? $this->request->input('newName')
            ?? '');

        if ($oldPath === '' || $rawNew === '') {
            return false;
        }

        if (str_contains($rawNew, '/')) {
            $newPath = $rawNew;
        } else {
            $dir = dirname($oldPath);
            $newPath = ($dir === '.' || $dir === '') ? $rawNew : $dir.'/'.$rawNew;
        }

        // need r/w access
        return ! ($this->acl->getAccessLevel($this->disk, $oldPath) !== 2
            || $this->acl->getAccessLevel($this->disk, $newPath) !== 2);
    }

    /**
     * Check zip actions
     *
     * @return bool
     */
    protected function checkZip()
    {
        // can user write to selected folder?
        $writeToFolder = $this->acl->getAccessLevel(
            $this->disk,
            $this->newPath(
                $this->request->input('path'),
                $this->request->input('name')
            )
        );

        // need r/w access
        if ($writeToFolder !== 2) {
            return false;
        }

        // data to zip
        $elements = $this->request->input('elements') ?? [];

        // can user read selected files and folders?
        $checkDirs = Arr::first($elements['directories'] ?? [],
            function ($value) {
                // need r access
                return $this->acl->getAccessLevel($this->disk, $value) === 0;
            }, null);


        $checkFiles = Arr::first($elements['files'] ?? [],
            function ($value) {
                // need r access
                return $this->acl->getAccessLevel($this->disk, $value) === 0;
            }, null);

        return ! ($checkDirs || $checkFiles);
    }

    /**
     * Check unzip actions
     *
     * @return bool
     */
    protected function checkUnzip()
    {
        $dirname = dirname((string) $this->path) === '.' ? '' : dirname((string) $this->path).'/';
        $folder = trim((string) ($this->request->input('folder') ?? ''), '/');

        if ($folder !== '') {
            $pathToWrite = str_contains($folder, '/') ? $folder : $dirname.$folder;
        } else {
            $stem = pathinfo((string) $this->path, PATHINFO_FILENAME);
            $pathToWrite = $stem !== '' ? $dirname.$stem : ($dirname ?: '/');
        }

        return ! ($this->acl->getAccessLevel($this->disk, $pathToWrite) !== 2
            || $this->acl->getAccessLevel($this->disk, $this->path) === 0);
    }
}
