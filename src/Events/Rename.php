<?php

namespace Min\FileManager\Events;

use Illuminate\Http\Request;

class Rename
{
    /**
     * @var string
     */
    private $disk;

    /**
     * @var string
     */
    private $newName;

    /**
     * @var string
     */
    private $oldName;

    /**
     * @var string
     */
    private $type;

    /**
     * Rename constructor.
     *
     * @param  Request  $request
     */
    public function __construct(Request $request)
    {
        $this->disk = $request->input('disk');
        $this->oldName = $request->input('old_path') ?? $request->input('oldName');
        $this->newName = $request->input('new_name') ?? $request->input('new_path') ?? $request->input('newName');
        $this->type = $request->input('type') ?? $request->input('entry_type');
    }

    /**
     * @return string
     */
    public function disk()
    {
        return $this->disk;
    }

    /**
     * @return string
     */
    public function newName()
    {
        return $this->newName;
    }

    /**
     * @return string
     */
    public function oldName()
    {
        return $this->oldName;
    }

    /**
     * @return string
     */
    public function type()
    {
        /*
         *   $info = Storage::disk($this->disk)->getMetadata($this->oldName);
         *   return $info['type'];
         */

        return $this->type;
    }
}
