<?php

namespace Tests\Fixtures;

use League\Flysystem\Adapter\Local;

/**
 * Local adapter which throws an exception when checking if a file exists,
 * the way a remote storage provider can fail when it can not be reached.
 */
class FailingExistsLocalAdapter extends Local
{
    public function has($path)
    {
        throw new \RuntimeException('Storage is not reachable');
    }
}
