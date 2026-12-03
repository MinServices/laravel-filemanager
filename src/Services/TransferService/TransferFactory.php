<?php

namespace Min\FileManager\Services\TransferService;

class TransferFactory
{
    /**
     * @param $disk
     * @param $path
     * @param $clipboard
     *
     * @return ExternalTransfer|LocalTransfer
     */
    public static function build($disk, $path, $clipboard, bool $overwrite = true)
    {
        if ($disk !== $clipboard['disk']) {
            return new ExternalTransfer($disk, $path, $clipboard, $overwrite);
        }

        return new LocalTransfer($disk, $path, $clipboard, $overwrite);
    }
}
